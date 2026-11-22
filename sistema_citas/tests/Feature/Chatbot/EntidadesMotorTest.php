<?php

namespace Tests\Feature\Chatbot;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\ConversaConChatbot;
use Tests\TestCase;

// HU21: las entidades las extrae el motor NLP (spaCy EntityRuler) y Laravel las convierte en modelos.
// Si Python no las envía o no responde, se usa el extractor de Laravel como respaldo (EntidadesTest).
class EntidadesMotorTest extends TestCase
{
    use ConversaConChatbot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararChatbot();
    }

    public function test_usa_las_entidades_que_envia_el_motor(): void
    {
        // El extractor de Laravel no encontraría nada en este texto: los datos vienen solo del motor
        $this->entidades = [
            'especialidad' => ['id' => 1, 'nombre' => 'Cardiología'],
            'medico' => ['id' => 1, 'nombre' => 'Ana Ríos', 'especialidad_id' => 1],
            'fecha' => '2026-11-17',
            'hora' => '10:00',
            'dni' => '11111111',
        ];

        $r = $this->chat('lo de siempre, por favor');

        $this->assertStringContainsString('Revisa los datos de tu cita', $r['respuesta']);
        $this->assertStringContainsString('Ana Ríos', $r['respuesta']);
        $this->assertStringContainsString('Martes 17/11/2026', $r['respuesta']);
        $this->assertStringContainsString('10:00 AM', $r['respuesta']);
    }

    public function test_ignora_entidades_inactivas_inexistentes_o_con_formato_invalido(): void
    {
        DB::table('especialidades')->where('id', 2)->update(['estado' => 0]);
        $this->entidades = [
            'especialidad' => ['id' => 2, 'nombre' => 'Pediatría'],
            'medico' => ['id' => 99, 'nombre' => 'No existe'],
            'fecha' => 'mañana',
            'hora' => '10',
            'dni' => '123',
        ];

        $r = $this->chat('quiero una cita');

        $this->assertStringContainsString('¿Para qué especialidad deseas agendar tu cita?', $r['respuesta']);
        $this->assertSame(['Cardiología'], $this->valores($r));
    }

    public function test_dentro_del_flujo_las_entidades_vienen_de_nlp_entidades(): void
    {
        $this->chat('quiero una cita');
        $this->entidadesFlujo = ['especialidad' => ['id' => 2, 'nombre' => 'Pediatría']];

        $r = $this->chat('la de niños');

        $this->assertStringContainsString('Para Pediatría tenemos a los siguientes médicos', $r['respuesta']);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/nlp/entidades')
            && $request['texto'] === 'la de niños' && $request['hoy'] === '2026-11-16');
    }

    public function test_si_python_se_cae_a_mitad_del_flujo_sigue_con_el_extractor_de_laravel(): void
    {
        $this->chat('quiero una cita');
        Http::fake(['127.0.0.1:8001/*' => fn () => throw new ConnectionException('apagado')]);

        $r = $this->chat('cardiología');

        $this->assertStringContainsString('Para Cardiología tenemos a los siguientes médicos', $r['respuesta']);
        $this->assertSame(['1'], $this->valores($r));
    }
}
