<?php

namespace App\Console\Commands;

use App\Exceptions\RespaldoFallido;
use App\Services\RespaldoService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

// HU19: prueba de restauración. Restaura un respaldo en una base temporal, compara las filas de cada
// tabla con su manifiesto y borra la base temporal. Termina con error si algo no coincide.
class RespaldoVerificar extends Command
{
    protected $signature = 'respaldo:verificar {archivo? : Nombre del respaldo (por defecto, el más reciente)}';

    protected $description = 'Restaura un respaldo en una base temporal y comprueba que tenga los mismos datos (HU19)';

    public function handle(): int
    {
        try {
            $verificacion = RespaldoService::verificar($this->argument('archivo'));
        } catch (RespaldoFallido $e) {
            Log::error('Verificación de respaldo fallida', ['error' => $e->getMessage()]);
            $this->error("No se pudo verificar el respaldo: {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->table(
            ['Tabla', 'Filas en el respaldo', 'Filas restauradas', ''],
            array_map(fn (array $fila) => [$fila['tabla'], $fila['respaldo'], $fila['restaurada'] ?? '—', $fila['coincide'] ? '✔' : '✖'], $verificacion['tablas'])
        );

        $diferentes = array_column(array_filter($verificacion['tablas'], fn (array $fila) => ! $fila['coincide']), 'tabla');

        if ($diferentes !== []) {
            Log::error('Verificación de respaldo fallida', ['archivo' => $verificacion['archivo'], 'tablas' => $diferentes]);
            $this->error('La restauración de '.$verificacion['archivo'].' no coincide en: '.implode(', ', $diferentes).'.');

            return self::FAILURE;
        }

        Log::info('Respaldo verificado', ['archivo' => $verificacion['archivo'], 'tablas' => count($verificacion['tablas'])]);
        $this->info('✔ Restauración verificada: '.count($verificacion['tablas']).' tablas coinciden ('.$verificacion['archivo'].').');

        return self::SUCCESS;
    }
}
