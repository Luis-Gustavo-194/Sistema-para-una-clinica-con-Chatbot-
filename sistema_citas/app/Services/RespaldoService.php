<?php

namespace App\Services;

use App\Exceptions\RespaldoFallido;
use Closure;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

// HU19: respaldo de la base de datos con mysqldump y prueba de restauración en una base temporal.
// Cada respaldo (.sql) tiene un manifiesto (.json) con su huella SHA-256 y las filas de cada tabla,
// que la verificación compara contra lo restaurado. Usuario y contraseña viajan en un archivo de
// opciones temporal (--defaults-extra-file), nunca en la línea de comandos.
class RespaldoService
{
    const PATRON_ARCHIVO = '/^respaldo_(\d{4}-\d{2}-\d{2}_\d{6})\.sql$/';

    const FORMATO_FECHA = 'Y-m-d_His';

    const PATRON_IDENTIFICADOR = '/^\w+$/';

    /**
     * Genera el respaldo, comprueba que esté completo, escribe su manifiesto y aplica la retención.
     *
     * @return array{archivo: string, ruta: string, bytes: int, sha256: string, tablas: array<string, int>, eliminados: list<string>}
     *
     * @throws RespaldoFallido
     */
    public static function generar(): array
    {
        $disco = self::disco();
        $base = self::conexion()['database'];
        $archivo = 'respaldo_'.now()->format(self::FORMATO_FECHA).'.sql';
        $disco->makeDirectory(config('respaldos.carpeta'));
        $ruta = $disco->path(self::rutaRelativa($archivo));

        try {
            self::conCredenciales(function (string $credenciales) use ($ruta, $base): void {
                $resultado = Process::timeout(config('respaldos.timeout_segundos'))->run([
                    self::binario('mysqldump'),
                    "--defaults-extra-file={$credenciales}", // mysqldump exige que sea la primera opción
                    '--single-transaction',
                    '--quick',
                    '--routines',
                    '--triggers',
                    '--no-tablespaces',
                    '--hex-blob',
                    '--default-character-set=utf8mb4',
                    "--result-file={$ruta}",
                    $base, // sin --databases: el volcado no trae USE y se puede restaurar en otra base
                ]);

                if ($resultado->failed()) {
                    throw new RespaldoFallido('mysqldump terminó con error: '.self::error($resultado));
                }
            });

            self::comprobarVolcado($ruta);
        } catch (RespaldoFallido $e) {
            $disco->delete(self::rutaRelativa($archivo));

            throw $e;
        }

        $manifiesto = [
            'archivo' => $archivo,
            'base' => $base,
            'generado' => now()->toIso8601String(),
            'bytes' => filesize($ruta),
            'sha256' => hash_file('sha256', $ruta),
            'tablas' => self::filasPorTabla(),
        ];
        $disco->put(self::rutaRelativa(self::nombreManifiesto($archivo)), json_encode($manifiesto, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return ['ruta' => $ruta] + $manifiesto + ['eliminados' => self::aplicarRetencion()];
    }

    /**
     * Restaura el respaldo (por defecto, el más reciente) en la base de verificación y compara las filas
     * de cada tabla con las del manifiesto. La base temporal se borra siempre al terminar.
     *
     * @return array{archivo: string, tablas: list<array{tabla: string, respaldo: int, restaurada: int|null, coincide: bool}>}
     *
     * @throws RespaldoFallido
     */
    public static function verificar(?string $archivo = null): array
    {
        $respaldos = self::respaldos();
        $archivo = $archivo === null ? array_key_first($respaldos) : basename($archivo);

        if ($archivo === null) {
            throw new RespaldoFallido('No hay respaldos que verificar. Genera uno con: php artisan respaldo:generar');
        }

        if (! isset($respaldos[$archivo])) {
            throw new RespaldoFallido("No existe el respaldo {$archivo} en storage/app/private/".config('respaldos.carpeta').'.');
        }

        $ruta = self::disco()->path(self::rutaRelativa($archivo));
        $esperadas = self::leerManifiesto($archivo, $ruta);
        $base = self::baseDeVerificacion();
        $mysql = self::binario('mysql');

        return self::conCredenciales(function (string $credenciales) use ($archivo, $ruta, $esperadas, $base, $mysql): array {
            try {
                self::exigirExito(
                    self::mysql($mysql, $credenciales, "DROP DATABASE IF EXISTS `{$base}`; CREATE DATABASE `{$base}` CHARACTER SET utf8mb4;"),
                    'No se pudo crear la base de verificación'
                );

                $volcado = fopen($ruta, 'rb');

                try {
                    self::exigirExito(
                        Process::timeout(config('respaldos.timeout_segundos'))->input($volcado)->run([
                            $mysql, "--defaults-extra-file={$credenciales}", '--default-character-set=utf8mb4', $base,
                        ]),
                        'No se pudo restaurar el respaldo'
                    );
                } finally {
                    fclose($volcado);
                }

                $conteo = collect(array_keys($esperadas))
                    ->map(fn (string $tabla) => "SELECT '{$tabla}', COUNT(*) FROM `{$base}`.`{$tabla}`")
                    ->implode(' UNION ALL ');
                $restauradas = self::leerConteo(self::exigirExito(self::mysql($mysql, $credenciales, $conteo), 'No se pudieron contar las filas restauradas'));
            } finally {
                // Si falla el borrado no se oculta el error original: la siguiente verificación la vuelve a borrar
                self::mysql($mysql, $credenciales, "DROP DATABASE IF EXISTS `{$base}`;");
            }

            $tablas = [];
            foreach ($esperadas as $tabla => $filas) {
                $tablas[] = ['tabla' => $tabla, 'respaldo' => $filas, 'restaurada' => $restauradas[$tabla] ?? null, 'coincide' => ($restauradas[$tabla] ?? null) === $filas];
            }

            return ['archivo' => $archivo, 'tablas' => $tablas];
        });
    }

    /**
     * Respaldos guardados, del más reciente al más antiguo.
     *
     * @return array<string, Carbon> nombre del archivo => fecha en que se generó
     */
    public static function respaldos(): array
    {
        return collect(self::disco()->files(config('respaldos.carpeta')))
            ->map(fn (string $ruta) => basename($ruta))
            ->filter(fn (string $nombre) => preg_match(self::PATRON_ARCHIVO, $nombre) === 1)
            ->mapWithKeys(fn (string $nombre) => [$nombre => Carbon::createFromFormat(self::FORMATO_FECHA, Str::between($nombre, 'respaldo_', '.sql'))])
            ->sortDesc()
            ->all();
    }

    /** Un volcado de mysqldump empieza con su cabecera y termina con «-- Dump completed»; si no, quedó cortado. */
    private static function comprobarVolcado(string $ruta): void
    {
        $bytes = is_file($ruta) ? filesize($ruta) : 0;

        if ($bytes === 0) {
            throw new RespaldoFallido('El respaldo quedó vacío.');
        }

        $archivo = fopen($ruta, 'rb');
        $inicio = fread($archivo, 200);
        fseek($archivo, max(0, $bytes - 200));
        $final = fread($archivo, 200);
        fclose($archivo);

        if (preg_match('/^-- (MySQL|MariaDB) dump/', $inicio) !== 1) {
            throw new RespaldoFallido('El archivo generado no es un volcado de mysqldump.');
        }

        if (! str_contains($final, '-- Dump completed')) {
            throw new RespaldoFallido('El respaldo está incompleto: falta la marca final de mysqldump.');
        }
    }

    /**
     * @return array<string, int>
     */
    private static function filasPorTabla(): array
    {
        return collect(Schema::getTableListing(Schema::getCurrentSchemaName(), schemaQualified: false))
            ->mapWithKeys(fn (string $tabla) => [$tabla => DB::table($tabla)->count()])
            ->all();
    }

    /**
     * @return list<string>
     */
    private static function aplicarRetencion(): array
    {
        $limite = now()->subDays(config('respaldos.retencion_dias'));
        $antiguos = array_keys(array_filter(self::respaldos(), fn (Carbon $fecha) => $fecha->lt($limite)));

        foreach ($antiguos as $archivo) {
            self::disco()->delete([self::rutaRelativa($archivo), self::rutaRelativa(self::nombreManifiesto($archivo))]);
        }

        return $antiguos;
    }

    /**
     * Comprueba la huella del respaldo y devuelve las filas esperadas por tabla.
     *
     * @return array<string, int>
     */
    private static function leerManifiesto(string $archivo, string $ruta): array
    {
        $manifiesto = json_decode((string) self::disco()->get(self::rutaRelativa(self::nombreManifiesto($archivo))), true);

        if (! is_array($manifiesto) || ! is_string($manifiesto['sha256'] ?? null) || empty($manifiesto['tablas']) || ! is_array($manifiesto['tablas'])) {
            throw new RespaldoFallido("Falta el manifiesto de {$archivo} o está dañado.");
        }

        if (! hash_equals($manifiesto['sha256'], hash_file('sha256', $ruta))) {
            throw new RespaldoFallido("{$archivo} no coincide con su huella SHA-256: el archivo fue modificado o está dañado.");
        }

        foreach ($manifiesto['tablas'] as $tabla => $filas) {
            if (preg_match(self::PATRON_IDENTIFICADOR, (string) $tabla) !== 1 || ! is_int($filas)) {
                throw new RespaldoFallido("El manifiesto de {$archivo} tiene una tabla no válida.");
            }
        }

        return $manifiesto['tablas'];
    }

    /** La verificación borra la base temporal: nunca puede ser la base principal. */
    private static function baseDeVerificacion(): string
    {
        $base = (string) config('respaldos.base_verificacion');

        if (preg_match(self::PATRON_IDENTIFICADOR, $base) !== 1 || $base === self::conexion()['database']) {
            throw new RespaldoFallido('RESPALDO_BASE_VERIFICACION debe ser un nombre de base distinto de la base principal (solo letras, números y guiones bajos).');
        }

        return $base;
    }

    /**
     * Ejecuta la acción con un archivo de opciones temporal que guarda las credenciales de la conexión.
     *
     * @template T
     *
     * @param  Closure(string): T  $accion
     * @return T
     */
    private static function conCredenciales(Closure $accion): mixed
    {
        $conexion = self::conexion();
        $archivo = tempnam(sys_get_temp_dir(), 'respaldo_');
        file_put_contents($archivo, implode(PHP_EOL, [
            '[client]',
            'user='.self::valorDeOpcion($conexion['username'] ?? ''),
            'password='.self::valorDeOpcion($conexion['password'] ?? ''),
            'host='.self::valorDeOpcion($conexion['host'] ?? '127.0.0.1'),
            'port='.self::valorDeOpcion($conexion['port'] ?? '3306'),
        ]).PHP_EOL);

        try {
            return $accion($archivo);
        } finally {
            unlink($archivo);
        }
    }

    /** Entre comillas dobles, con \ y " escapados como lo exigen los archivos de opciones de MySQL. */
    private static function valorDeOpcion(mixed $valor): string
    {
        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $valor).'"';
    }

    private static function mysql(string $mysql, string $credenciales, string $sql): ProcessResult
    {
        return Process::timeout(config('respaldos.timeout_segundos'))->run([
            $mysql, "--defaults-extra-file={$credenciales}", '--default-character-set=utf8mb4', '--batch', '--skip-column-names', "--execute={$sql}",
        ]);
    }

    private static function exigirExito(ProcessResult $resultado, string $mensaje): ProcessResult
    {
        if ($resultado->failed()) {
            throw new RespaldoFallido("{$mensaje}: ".self::error($resultado));
        }

        return $resultado;
    }

    /**
     * @return array<string, int>
     */
    private static function leerConteo(ProcessResult $resultado): array
    {
        return collect(preg_split('/\R/', trim($resultado->output())))
            ->map(fn (string $linea) => explode("\t", $linea))
            ->filter(fn (array $columnas) => count($columnas) === 2)
            ->mapWithKeys(fn (array $columnas) => [$columnas[0] => (int) $columnas[1]])
            ->all();
    }

    private static function error(ProcessResult $resultado): string
    {
        return trim($resultado->errorOutput()) ?: "código de salida {$resultado->exitCode()}";
    }

    private static function binario(string $nombre): string
    {
        $ruta = (string) config("respaldos.{$nombre}");

        if (Str::contains($ruta, ['/', '\\']) && ! is_file($ruta)) {
            throw new RespaldoFallido("No se encontró {$nombre} en {$ruta}. Revisa RESPALDO_".strtoupper($nombre).' en el archivo .env.');
        }

        return $ruta;
    }

    /**
     * @return array{database: string, username?: string, password?: string, host?: string, port?: string|int}
     */
    private static function conexion(): array
    {
        return config('database.connections.'.config('database.default'));
    }

    private static function disco(): FilesystemAdapter
    {
        return Storage::disk('local');
    }

    private static function rutaRelativa(string $archivo): string
    {
        return config('respaldos.carpeta').'/'.$archivo;
    }

    private static function nombreManifiesto(string $archivo): string
    {
        return Str::replaceLast('.sql', '.json', $archivo);
    }
}
