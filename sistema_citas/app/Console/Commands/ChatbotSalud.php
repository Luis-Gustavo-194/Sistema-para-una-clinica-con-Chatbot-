<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

// HU08: comprueba que el motor NLP del asistente esté disponible (24/7) y que responda en menos de
// 3 segundos. Consulta GET /salud y envía una frase de prueba a POST /nlp/parse. Termina con error
// si algo falla, por lo que sirve como prueba manual o como chequeo periódico (cron de Railway).
class ChatbotSalud extends Command
{
    protected $signature = 'chatbot:salud {--limite=3 : Segundos máximos para responder}';

    protected $description = 'Comprueba que el motor NLP del asistente esté disponible y responda a tiempo (HU08)';

    const FRASE_PRUEBA = 'Quiero una cita de cardiología mañana a las 10';

    public function handle(): int
    {
        $url = rtrim(config('chatbot.nlp_url'), '/');
        $limite = (float) $this->option('limite');
        $cliente = Http::connectTimeout(config('chatbot.connect_timeout'))->timeout($limite);

        try {
            $salud = $cliente->get("{$url}/salud");
            $inicio = microtime(true);
            $parse = $cliente->post("{$url}/nlp/parse", ['texto' => self::FRASE_PRUEBA, 'hoy' => today()->toDateString()]);
            $segundos = microtime(true) - $inicio;
        } catch (ConnectionException $e) {
            $this->error("El motor NLP ({$url}) no responde: {$e->getMessage()}");

            return self::FAILURE;
        }

        if (! $salud->successful() || ! $parse->successful()) {
            $this->error("El motor NLP ({$url}) respondió con error: ".($salud->json('error') ?? $parse->json('detail') ?? "HTTP {$parse->status()}"));

            return self::FAILURE;
        }

        $catalogo = $salud->json('catalogo', []);
        $this->table(['Comprobación', 'Resultado'], [
            ['Modelo', (string) $salud->json('modelo')],
            ['Intenciones', count($salud->json('intenciones', []))],
            ['Catálogo', ($catalogo['especialidades'] ?? 0).' especialidades, '.($catalogo['medicos'] ?? 0).' médicos'.(($catalogo['error'] ?? null) ? ' (error: '.$catalogo['error'].')' : '')],
            ['Frase de prueba', self::FRASE_PRUEBA],
            ['Intención', $parse->json('intencion').' ('.round(100 * (float) $parse->json('confianza')).' %)'],
            ['Tiempo de respuesta', round($segundos * 1000).' ms'],
        ]);

        if ($segundos >= $limite) {
            $this->error("El motor NLP tardó más de {$limite} s.");

            return self::FAILURE;
        }

        $this->info("✔ El motor NLP está disponible y responde en menos de {$limite} s.");

        return self::SUCCESS;
    }
}
