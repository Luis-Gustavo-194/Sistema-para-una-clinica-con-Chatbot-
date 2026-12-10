<?php

namespace Tests\Feature;

use App\Models\Rol;
use Closure;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\EsquemaClinica;
use Tests\TestCase;

// HU19: `php artisan respaldo:generar` y `php artisan respaldo:verificar` (mysqldump y mysql simulados)
class RespaldosTest extends TestCase
{
    use EsquemaClinica;

    const VOLCADO = "-- MySQL dump 10.13  Distrib 9.7.0, for Win64 (x86_64)\n--\n-- Host: 127.0.0.1    Database: sistema_citas_medicas\nCREATE TABLE `citas` (`id` int);\n-- Dump completed on 2026-12-09  2:00:01\n";

    const BASE_TEMPORAL = 'sistema_citas_verificacion';

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEsquemaClinica();
        $this->crearUsuario(Rol::ADMINISTRADOR, 'admin@x.com');
        Storage::fake('local');
        Log::spy();
        $this->travelTo(Carbon::parse('2026-12-09 02:00:00'));
        config([
            'respaldos.mysqldump' => 'mysqldump', // independiente de las rutas del .env local
            'respaldos.mysql' => 'mysql',
            'database.connections.sqlite.username' => 'root',
            'database.connections.sqlite.password' => 'cl"ave\\secreta',
        ]);
    }

    public function test_genera_el_respaldo_con_las_credenciales_en_un_archivo_temporal(): void
    {
        $credenciales = null;
        $contenidoCredenciales = null;
        Process::fake(function (PendingProcess $proceso) use (&$credenciales, &$contenidoCredenciales) {
            $credenciales = $this->opcion($proceso, '--defaults-extra-file');
            $contenidoCredenciales = file_get_contents($credenciales);
            file_put_contents($this->opcion($proceso, '--result-file'), self::VOLCADO);

            return Process::result();
        });

        $this->artisan('respaldo:generar')
            ->expectsOutputToContain('Respaldo respaldo_2026-12-09_020000.sql generado y comprobado')
            ->assertSuccessful();

        Process::assertRan(fn (PendingProcess $proceso) => $proceso->command[0] === 'mysqldump'
            && str_starts_with($proceso->command[1], '--defaults-extra-file=')
            && in_array('--single-transaction', $proceso->command, true)
            && end($proceso->command) === config('database.connections.sqlite.database')
            && ! str_contains(implode(' ', $proceso->command), 'secreta'));
        $this->assertStringContainsString('password="cl\"ave\\\\secreta"', $contenidoCredenciales);
        $this->assertFileDoesNotExist($credenciales);
        Storage::disk('local')->assertExists('respaldos/respaldo_2026-12-09_020000.sql');
    }

    public function test_el_manifiesto_guarda_la_huella_y_las_filas_de_cada_tabla(): void
    {
        $this->fingirMysqldump(self::VOLCADO);

        $this->artisan('respaldo:generar')->assertSuccessful();

        $manifiesto = Storage::disk('local')->json('respaldos/respaldo_2026-12-09_020000.json');
        $this->assertSame(hash('sha256', self::VOLCADO), $manifiesto['sha256']);
        $this->assertSame([4, 1, 0], [$manifiesto['tablas']['roles'], $manifiesto['tablas']['usuarios'], $manifiesto['tablas']['citas']]);
    }

    /** @return array<string, array{string, int, string}> */
    public static function volcadosInvalidos(): array
    {
        return [
            'mysqldump termina con error' => ['', 2, 'mysqldump terminó con error: mysqldump: Got error: 1045: Access denied'],
            'archivo vacío' => ['', 0, 'El respaldo quedó vacío.'],
            'no es un volcado' => ['<html>Error</html>', 0, 'no es un volcado de mysqldump'],
            'volcado cortado' => ["-- MySQL dump 10.13\nCREATE TABLE `citas` (", 0, 'falta la marca final de mysqldump'],
        ];
    }

    #[DataProvider('volcadosInvalidos')]
    public function test_falla_y_no_deja_archivos_si_el_volcado_no_esta_completo(string $volcado, int $codigoSalida, string $mensaje): void
    {
        $this->fingirMysqldump($volcado, $codigoSalida);

        $this->artisan('respaldo:generar')->expectsOutputToContain($mensaje)->assertFailed();

        $this->assertSame([], Storage::disk('local')->files('respaldos'));
    }

    public function test_borra_los_respaldos_de_mas_de_siete_dias(): void
    {
        $this->guardarRespaldo('respaldo_2026-12-01_020000.sql');
        $this->guardarRespaldo('respaldo_2026-12-02_020000.sql');
        $this->fingirMysqldump(self::VOLCADO);

        $this->artisan('respaldo:generar')->expectsOutputToContain('respaldo_2026-12-01_020000.sql')->assertSuccessful();

        $this->assertSame([
            'respaldos/respaldo_2026-12-02_020000.json',
            'respaldos/respaldo_2026-12-02_020000.sql',
            'respaldos/respaldo_2026-12-09_020000.json',
            'respaldos/respaldo_2026-12-09_020000.sql',
        ], collect(Storage::disk('local')->files('respaldos'))->sort()->values()->all());
    }

    public function test_falla_si_no_encuentra_mysqldump(): void
    {
        config(['respaldos.mysqldump' => 'C:/no/existe/mysqldump.exe']);
        Process::fake();

        $this->artisan('respaldo:generar')
            ->expectsOutputToContain('No se encontró mysqldump en C:/no/existe/mysqldump.exe')
            ->assertFailed();

        Process::assertNothingRan();
    }

    public function test_verifica_el_ultimo_respaldo_en_una_base_temporal_que_luego_borra(): void
    {
        $this->guardarRespaldo('respaldo_2026-12-01_020000.sql');
        $this->guardarRespaldo('respaldo_2026-12-08_020000.sql');
        $this->fingirMysql("citas\t3\nusuarios\t1");

        $this->artisan('respaldo:verificar')
            ->expectsOutputToContain('Restauración verificada: 2 tablas coinciden (respaldo_2026-12-08_020000.sql)')
            ->assertSuccessful();

        Process::assertRan(fn (PendingProcess $proceso) => $this->opcion($proceso, '--execute') === null && end($proceso->command) === self::BASE_TEMPORAL);
        $this->assertBaseTemporalBorrada();
    }

    /** @return array<string, array{string, int, string}> */
    public static function restauracionesFallidas(): array
    {
        return [
            'una tabla con menos filas' => ["citas\t2\nusuarios\t1", 0, 'no coincide en: citas'],
            'una tabla que no se restauró' => ["usuarios\t1", 0, 'no coincide en: citas'],
            'mysql no pudo restaurar' => ["citas\t3\nusuarios\t1", 1, 'No se pudo restaurar el respaldo: ERROR 1064'],
        ];
    }

    #[DataProvider('restauracionesFallidas')]
    public function test_la_verificacion_falla_si_lo_restaurado_no_coincide(string $conteo, int $codigoRestauracion, string $mensaje): void
    {
        $this->guardarRespaldo('respaldo_2026-12-08_020000.sql');
        $this->fingirMysql($conteo, $codigoRestauracion);

        $this->artisan('respaldo:verificar')->expectsOutputToContain($mensaje)->assertFailed();

        $this->assertBaseTemporalBorrada();
    }

    /** @return array<string, array{string|null, string}> */
    public static function respaldosInexistentes(): array
    {
        return [
            'sin respaldos' => [null, 'No hay respaldos que verificar'],
            'nombre que no existe' => ['respaldo_2020-01-01_000000.sql', 'No existe el respaldo respaldo_2020-01-01_000000.sql'],
            'ruta fuera de la carpeta' => ['../../../.env', 'No existe el respaldo .env'],
        ];
    }

    #[DataProvider('respaldosInexistentes')]
    public function test_la_verificacion_falla_si_no_hay_ese_respaldo(?string $archivo, string $mensaje): void
    {
        Process::fake();

        $this->artisan('respaldo:verificar', array_filter(['archivo' => $archivo]))->expectsOutputToContain($mensaje)->assertFailed();

        Process::assertNothingRan();
    }

    /** @return array<string, array{Closure(FilesystemAdapter): mixed, string}> */
    public static function respaldosDanados(): array
    {
        return [
            'archivo modificado' => [fn (FilesystemAdapter $disco) => $disco->append('respaldos/respaldo_2026-12-08_020000.sql', 'DROP TABLE citas;'), 'no coincide con su huella SHA-256'],
            'sin manifiesto' => [fn (FilesystemAdapter $disco) => $disco->delete('respaldos/respaldo_2026-12-08_020000.json'), 'Falta el manifiesto'],
            'tabla no válida en el manifiesto' => [fn (FilesystemAdapter $disco) => $disco->put('respaldos/respaldo_2026-12-08_020000.json', json_encode(['sha256' => hash('sha256', self::VOLCADO), 'tablas' => ['citas`; DROP DATABASE x; --' => 1]])), 'tiene una tabla no válida'],
        ];
    }

    #[DataProvider('respaldosDanados')]
    public function test_no_restaura_un_respaldo_danado(Closure $danar, string $mensaje): void
    {
        $this->guardarRespaldo('respaldo_2026-12-08_020000.sql');
        $danar(Storage::disk('local'));
        Process::fake();

        $this->artisan('respaldo:verificar')->expectsOutputToContain($mensaje)->assertFailed();

        Process::assertNothingRan();
    }

    /** @return array<string, array{string}> */
    public static function basesDeVerificacionPeligrosas(): array
    {
        return [
            'la base principal' => ['sistema_citas_medicas'],
            'un nombre con SQL' => ['x`; DROP DATABASE sistema_citas_medicas; --'],
        ];
    }

    #[DataProvider('basesDeVerificacionPeligrosas')]
    public function test_nunca_usa_la_base_principal_como_base_temporal(string $base): void
    {
        config(['database.connections.sqlite.database' => 'sistema_citas_medicas', 'respaldos.base_verificacion' => $base]);
        $this->guardarRespaldo('respaldo_2026-12-08_020000.sql');
        Process::fake();

        $this->artisan('respaldo:verificar')->expectsOutputToContain('debe ser un nombre de base distinto de la base principal')->assertFailed();

        Process::assertNothingRan();
    }

    public function test_el_respaldo_es_diario_y_la_verificacion_semanal(): void
    {
        $programados = collect(app(Schedule::class)->events())
            ->filter(fn (Event $evento) => Str::contains($evento->command, 'respaldo:'))
            ->mapWithKeys(fn (Event $evento) => [Str::afterLast($evento->command, ' ') => $evento->expression])
            ->all();

        $this->assertSame(['respaldo:generar' => '0 2 * * *', 'respaldo:verificar' => '0 3 * * 0'], $programados);
    }

    private function fingirMysqldump(string $volcado, int $codigoSalida = 0): void
    {
        Process::fake(function (PendingProcess $proceso) use ($volcado, $codigoSalida) {
            if ($codigoSalida !== 0) {
                return Process::result(errorOutput: 'mysqldump: Got error: 1045: Access denied for user', exitCode: $codigoSalida);
            }

            file_put_contents($this->opcion($proceso, '--result-file'), $volcado);

            return Process::result();
        });
    }

    /** mysql responde al conteo de filas; la restauración es la única llamada sin --execute. */
    private function fingirMysql(string $conteo, int $codigoRestauracion = 0): void
    {
        Process::fake(function (PendingProcess $proceso) use ($conteo, $codigoRestauracion) {
            $sql = $this->opcion($proceso, '--execute');

            if ($sql === null) {
                return Process::result(errorOutput: $codigoRestauracion === 0 ? '' : 'ERROR 1064 (42000) at line 12', exitCode: $codigoRestauracion);
            }

            return Process::result(str_starts_with($sql, 'SELECT') ? $conteo : '');
        });
    }

    private function guardarRespaldo(string $archivo): void
    {
        Storage::disk('local')->put("respaldos/{$archivo}", self::VOLCADO);
        Storage::disk('local')->put('respaldos/'.Str::replaceLast('.sql', '.json', $archivo), json_encode([
            'sha256' => hash('sha256', self::VOLCADO),
            'tablas' => ['citas' => 3, 'usuarios' => 1],
        ]));
    }

    private function assertBaseTemporalBorrada(): void
    {
        Process::assertRan(fn (PendingProcess $proceso) => $this->opcion($proceso, '--execute') === 'DROP DATABASE IF EXISTS `'.self::BASE_TEMPORAL.'`;');
    }

    private function opcion(PendingProcess $proceso, string $nombre): ?string
    {
        foreach ((array) $proceso->command as $argumento) {
            if (str_starts_with($argumento, "{$nombre}=")) {
                return substr($argumento, strlen($nombre) + 1);
            }
        }

        return null;
    }
}
