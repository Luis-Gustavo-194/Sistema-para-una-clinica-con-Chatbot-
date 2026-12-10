<?php

namespace Tests\Unit\Chatbot;

use App\Chatbot\Ejecutores\DerivarRecepcion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// HU08: pedido explícito de hablar con recepción, que se reconoce sin BETO (por ejemplo dentro de un trámite)
class PedidoRecepcionTest extends TestCase
{
    #[DataProvider('pedidosDeRecepcion')]
    public function test_reconoce_el_pedido_explicito(string $mensaje): void
    {
        $this->assertTrue(DerivarRecepcion::esPedidoExplicito($mensaje));
    }

    #[DataProvider('respuestasDeUnTramite')]
    public function test_no_confunde_las_respuestas_de_un_tramite(string $mensaje): void
    {
        $this->assertFalse(DerivarRecepcion::esPedidoExplicito($mensaje));
    }

    /** @return array<string, array{string}> */
    public static function pedidosDeRecepcion(): array
    {
        return [
            'recepción con tilde' => ['Quiero hablar con Recepción'],
            'una palabra' => ['recepcionista'],
            'admisión' => ['¿me comunicas con admisión?'],
            'una persona' => ['no sé mi DNI, quiero hablar con una persona'],
            'alguien' => ['pásame con alguien'],
            'asesor' => ['necesito un asesor'],
            'humano' => ['quiero un humano'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function respuestasDeUnTramite(): array
    {
        return [
            'dni' => ['70123456'],
            'dni en una frase' => ['mi dni es 70123456'],
            'sin dni' => ['no tengo dni'],
            'especialidad' => ['Cardiología'],
            'médico' => ['con la dra. Ríos'],
            'horario' => ['mañana a las 10:30'],
            'confirmación' => ['confirmar'],
            'agendar no es agente' => ['quiero agendar'],
            'cita para otra persona' => ['la cita es para otra persona'],
        ];
    }
}
