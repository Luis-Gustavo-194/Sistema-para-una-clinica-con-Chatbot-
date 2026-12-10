<?php

namespace App\Console\Commands;

use App\Exceptions\RespaldoFallido;
use App\Services\RespaldoService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

// HU19: genera el respaldo diario de la base de datos (programado a las 02:00 en routes/console.php).
// Comprueba que el volcado esté completo, guarda su manifiesto y borra los respaldos vencidos.
class RespaldoGenerar extends Command
{
    protected $signature = 'respaldo:generar';

    protected $description = 'Genera un respaldo de la base de datos con mysqldump y aplica la retención (HU19)';

    public function handle(): int
    {
        try {
            $respaldo = RespaldoService::generar();
        } catch (RespaldoFallido $e) {
            Log::error('Respaldo no generado', ['error' => $e->getMessage()]);
            $this->error("No se pudo generar el respaldo: {$e->getMessage()}");

            return self::FAILURE;
        }

        Log::info('Respaldo generado', [
            'archivo' => $respaldo['archivo'],
            'bytes' => $respaldo['bytes'],
            'tablas' => count($respaldo['tablas']),
            'eliminados' => $respaldo['eliminados'],
        ]);

        $this->table(['Comprobación', 'Resultado'], [
            ['Archivo', $respaldo['ruta']],
            ['Tamaño', number_format($respaldo['bytes'] / 1024, 1).' KB'],
            ['SHA-256', $respaldo['sha256']],
            ['Contenido', count($respaldo['tablas']).' tablas, '.array_sum($respaldo['tablas']).' filas'],
            ['Respaldos vencidos borrados', $respaldo['eliminados'] === [] ? 'Ninguno' : implode(', ', $respaldo['eliminados'])],
        ]);
        $this->info("✔ Respaldo {$respaldo['archivo']} generado y comprobado.");

        return self::SUCCESS;
    }
}
