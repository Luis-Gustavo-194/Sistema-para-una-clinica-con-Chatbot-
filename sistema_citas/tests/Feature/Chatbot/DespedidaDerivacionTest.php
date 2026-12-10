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

    public function test_pedir_recepcion_en_medio_de_agendar_no_pierde_el_tramite(): void
    {
        $this->intencion = 'agendar_cita';
        $this->chat('quiero una cita');

        $r = $this->chat('mejor quiero hablar con recepción');

        $this->assertStringContainsString('te comunico con recepción', $r['respuesta']);
        $this->assertStringContainsString('responde la pregunta anterior', $r['respuesta']);
        $this->assertSame('Llamar a recepción', $r['enlace']['texto']);
        $this->assertTrue($r['en_proceso']);

        // La especialidad sigue siendo la respuesta al paso pendiente, no un pedido de recepción
        $r = $this->chat('Cardiología');
        $this->assertStringContainsString('Para Cardiología tenemos a los siguientes médicos', $r['respuesta']);
    }

    public function test_pedir_recepcion_en_el_paso_del_dni_de_cancelar(): void
    {
        $this->intencion = 'cancelar_cita';
        $this->chat('cancela mi cita');

        $r = $this->chat('no sé mi dni, quiero hablar con una persona');
        $this->assertStringContainsString('te comunico con recepción', $r['respuesta']);
        $this->assertTrue($r['en_proceso']);

        // Un DNI se sigue tomando como DNI
        $r = $this->chat('11111111');
        $this->assertSame('No tienes citas pendientes para cancelar.', $r['respuesta']);
        $this->assertFalse($r['en_proceso']);
    }

    public function test_si_beto_duda_un_pedido_explicito_de_recepcion_se_atiende_sin_aclarar(): void
    {
        $this->intencion = 'consultar_especialidades';
        $this->confianza = 0.45;
        $this->candidatas = [
            ['intencion' => 'consultar_especialidades', 'confianza' => 0.45],
            ['intencion' => 'agendar_cita', 'confianza' => 0.26],
        ];

        $r = $this->chat('recepcionista');

        $this->assertStringContainsString('te comunico con recepción', $r['respuesta']);
        $this->assertArrayNotHasKey('opciones', $r);
    }

    public function test_con_el_motor_apagado_un_pedido_de_recepcion_igual_se_atiende(): void
    {
        $this->estadoNlp = 503;

        $r = $this->chat('quiero hablar con recepción');

        $this->assertStringContainsString('te comunico con recepción', $r['respuesta']);
    }

    public function test_si_beto_acepta_otra_intencion_con_confianza_se_respeta(): void
    {
        $this->intencion = 'cancelar_cita';
        $this->confianza = 0.95;

        $r = $this->chat('quiero cancelar mi cita o llamo a recepción');

        $this->assertStringContainsString('deseas cancelar tu cita', $r['respuesta']);
        $this->assertTrue($r['en_proceso']);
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
