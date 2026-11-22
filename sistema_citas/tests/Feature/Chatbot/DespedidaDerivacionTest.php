<?php

namespace Tests\Feature\Chatbot;

use Illuminate\Support\Facades\Http;
use Tests\Concerns\ConversaConChatbot;
use Tests\TestCase;

// HU08: diseño conversacional con despedida y derivación a recepción
class DespedidaDerivacionTest extends TestCase
{
    use ConversaConChatbot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararChatbot();
    }

    public function test_se_despide_sin_abrir_un_flujo(): void
    {
        $this->intencion = 'despedida';

        $r = $this->chat('gracias, hasta luego');

        $this->assertStringContainsString('¡Gracias por escribirnos!', $r['respuesta']);
        $this->assertFalse($r['en_proceso']);
    }

    public function test_deriva_a_recepcion_con_los_datos_de_contacto(): void
    {
        config([
            'clinica.telefonos.fijo' => '(054) 123 456',
            'clinica.telefonos.celular' => '987 654 321',
            'clinica.horario' => 'Lunes a sábado de 8:00 a 20:00',
            'clinica.direccion' => 'Av. Ejemplo 456',
        ]);
        $this->intencion = 'derivar_recepcion';

        $r = $this->chat('quiero hablar con una persona');

        $this->assertStringContainsString('(054) 123 456', $r['respuesta']);
        $this->assertStringContainsString('987 654 321', $r['respuesta']);
        $this->assertStringContainsString('Lunes a sábado de 8:00 a 20:00', $r['respuesta']);
        $this->assertStringContainsString('Av. Ejemplo 456', $r['respuesta']);
        $this->assertSame(['texto' => 'Llamar a recepción', 'url' => 'tel:054123456'], $r['enlace']);
        $this->assertFalse($r['en_proceso']);
    }

    public function test_cuando_no_entiende_ofrece_hablar_con_recepcion(): void
    {
        $this->confianza = 0.1;

        $r = $this->chat('asdf qwerty');
        $this->assertContains('derivar_recepcion', $this->valores($r));
        $this->assertContains('Hablar con recepción', $this->textos($r));

        // El botón se atiende sin volver a consultar a Python
        $r = $this->chat('derivar_recepcion');
        $this->assertStringContainsString('te comunico con recepción', $r['respuesta']);
        Http::assertSentCount(1);
    }
}
