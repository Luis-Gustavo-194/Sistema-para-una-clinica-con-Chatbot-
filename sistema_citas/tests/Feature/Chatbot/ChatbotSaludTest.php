<?php

namespace Tests\Feature\Chatbot;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

// HU08: `php artisan chatbot:salud` comprueba la disponibilidad del motor NLP y su tiempo de respuesta
class ChatbotSaludTest extends TestCase
{
    public function test_informa_que_el_motor_esta_disponible(): void
    {
        Http::fake([
            '127.0.0.1:8001/salud' => Http::response(['estado' => 'ok', 'modelo' => 'modelo_beto', 'intenciones' => array_keys(config('chatbot.intenciones')), 'catalogo' => ['especialidades' => 6, 'medicos' => 8, 'error' => null]]),
            '127.0.0.1:8001/nlp/parse' => Http::response(['intencion' => 'agendar_cita', 'confianza' => 0.98]),
        ]);

        $this->artisan('chatbot:salud')
            ->expectsOutputToContain('agendar_cita (98 %)')
            ->expectsOutputToContain('El motor NLP está disponible')
            ->assertSuccessful();
    }

    public function test_falla_si_el_motor_no_responde(): void
    {
        Http::fake(['127.0.0.1:8001/*' => fn () => throw new ConnectionException('Connection refused')]);

        $this->artisan('chatbot:salud')
            ->expectsOutputToContain('no responde')
            ->assertFailed();
    }

    public function test_falla_si_el_modelo_no_esta_cargado(): void
    {
        Http::fake([
            '127.0.0.1:8001/salud' => Http::response(['estado' => 'sin_modelo', 'error' => 'No se pudo cargar el modelo'], 503),
            '127.0.0.1:8001/nlp/parse' => Http::response(['detail' => 'No se pudo cargar el modelo'], 503),
        ]);

        $this->artisan('chatbot:salud')
            ->expectsOutputToContain('No se pudo cargar el modelo')
            ->assertFailed();
    }
}
