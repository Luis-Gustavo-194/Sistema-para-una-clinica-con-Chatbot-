<?php

namespace Tests\Feature\Chatbot;

use Tests\Concerns\ConversaConChatbot;
use Tests\TestCase;

// HU08: el asistente responde en menos de 3 segundos. Aquí se mide el trabajo de Laravel con el
// motor NLP simulado; la latencia de BETO se prueba en Clinica/tests/test_api.py y en producción
// con `php artisan chatbot:salud`.
class RendimientoTest extends TestCase
{
    use ConversaConChatbot;

    const LIMITE_SEGUNDOS = 3;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararChatbot();
    }

    // Cada mensaje hace una sola llamada al motor y `timeout` es el límite total de esa petición
    // (incluye la conexión), así que si Python no responde la espera queda por debajo de 3 s
    public function test_si_el_motor_no_responde_la_espera_maxima_queda_bajo_3_segundos(): void
    {
        $this->assertLessThan(self::LIMITE_SEGUNDOS, config('chatbot.timeout'));
        $this->assertLessThanOrEqual(config('chatbot.timeout'), config('chatbot.connect_timeout'));
    }

    public function test_cada_mensaje_del_flujo_completo_responde_en_menos_de_3_segundos(): void
    {
        $mensajes = ['quiero una cita', 'Cardiología', '1', '1', '11111111', 'confirmar'];

        foreach ($mensajes as $mensaje) {
            $inicio = microtime(true);
            $r = $this->chat($mensaje);
            $segundos = microtime(true) - $inicio;

            $this->assertLessThan(self::LIMITE_SEGUNDOS, $segundos, "«{$mensaje}» tardó {$segundos} s");
        }

        $this->assertStringContainsString('agendada exitosamente', $r['respuesta']);
    }
}
