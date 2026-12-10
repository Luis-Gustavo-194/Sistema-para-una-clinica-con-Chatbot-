<?php

namespace Tests\Feature\Recepcion;

use App\Models\Rol;
use App\Models\Usuario;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EsquemaClinica;
use Tests\TestCase;

// HU14: panel del día de recepción (citas por estado, ocupación de turnos y disponibilidad de los médicos)
class PanelDelDiaTest extends TestCase
{
    use EsquemaClinica;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEsquemaClinica();
        $this->actingAs(Usuario::find($this->crearUsuario(Rol::RECEPCIONISTA, 'recepcion@x.com')));

        // Lunes a las 9:15
        $this->travelTo(Carbon::parse('2026-10-12 09:15:00'));
    }

    public function test_tarjetas_ocupacion_y_disponibilidad_de_cada_medico(): void
    {
        $paciente = $this->crearPaciente('11111111');
        $cardiologa = $this->crearMedico($this->crearEspecialidad('Cardiología'), 'a@x.com', 'Ríos');
        $pediatra = $this->crearMedico($this->crearEspecialidad('Pediatría'), 'b@x.com', 'Salazar');
        $soloMartes = $this->crearMedico($this->crearEspecialidad('Dermatología'), 'c@x.com', 'Torres');
        $inactivo = $this->crearMedico($this->crearEspecialidad('Oftalmología'), 'd@x.com', 'Vega', 0);

        $this->crearHorario($cardiologa, 1, '08:00', '10:00', '101'); // 4 turnos de 30 min
        $this->crearHorario($pediatra, 1, '10:00', '11:00', '102');   // 2 turnos
        $this->crearHorario($soloMartes, 2, '08:00', '12:00', '103');
        $this->crearHorario($inactivo, 1, '08:00', '12:00', '104');

        $this->crearCita($paciente, $cardiologa, '2026-10-12', '08:00:00', 'Atendida');
        $this->crearCita($paciente, $cardiologa, '2026-10-12', '08:30:00', 'No Asistio');
        $this->crearCita($paciente, $cardiologa, '2026-10-12', '09:00:00', 'Confirmada'); // en curso a las 9:15
        $this->crearCita($paciente, $cardiologa, '2026-10-12', '09:30:00', 'Cancelada');  // libera el turno
        $this->crearCita($paciente, $pediatra, '2026-10-12', '10:30:00', null);           // NULL = Pendiente
        $this->crearCita($paciente, $pediatra, '2026-10-13', '10:00:00');                 // mañana: no cuenta

        $respuesta = $this->get(route('recepcion.panel'))->assertOk();

        $this->assertSame([
            'citas' => 4,
            'por_atender' => 2,
            'atendidas' => 1,
            'no_asistio' => 1,
            'canceladas' => 1,
            'ocupacion' => 66.7, // 4 de 6 turnos
            'turnos_libres' => 2, // 9:30 con la cardióloga y 10:00 con el pediatra
        ], $respuesta->viewData('tarjetas'));

        $medicos = collect($respuesta->viewData('medicos'))->keyBy(fn (array $fila) => $fila['medico']->apellidos);
        $this->assertSame(['Ríos', 'Salazar', 'Torres'], $medicos->keys()->all());

        $this->assertSame(['En consulta', '101', 4, 3, 1, '09:30', 75.0], $this->resumen($medicos['Ríos']));
        $this->assertSame(['Atiende desde las 10:00', '102', 2, 1, 1, '10:00', 50.0], $this->resumen($medicos['Salazar']));
        $this->assertSame(['Sin horario hoy', null, 0, 0, 0, null, null], $this->resumen($medicos['Torres']));

        $this->assertSame(['08:00:00', '08:30:00', '09:00:00', '10:30:00'], $respuesta->viewData('agenda')->pluck('hora_inicio')->all());
    }

    public function test_un_medico_libre_en_su_horario_y_otro_que_ya_termino(): void
    {
        $disponible = $this->crearMedico($this->crearEspecialidad('Cardiología'), 'a@x.com', 'Ríos');
        $termino = $this->crearMedico($this->crearEspecialidad('Pediatría'), 'b@x.com', 'Salazar');
        $this->crearHorario($disponible, 1, '09:00', '10:00', '101');
        $this->crearHorario($termino, 1, '07:00', '08:00', '102');

        $medicos = collect($this->get(route('recepcion.panel'))->viewData('medicos'))->keyBy(fn (array $fila) => $fila['medico']->apellidos);

        $this->assertSame('Disponible', $medicos['Ríos']['estado']);
        $this->assertSame('09:30', $medicos['Ríos']['proximo_libre']);
        $this->assertSame('Terminó su jornada', $medicos['Salazar']['estado']);
        $this->assertSame(0, $medicos['Salazar']['libres']);
    }

    public function test_sin_turnos_hoy_la_ocupacion_se_muestra_como_guion(): void
    {
        $this->get(route('recepcion.panel'))
            ->assertOk()
            ->assertViewHas('tarjetas', fn (array $tarjetas) => $tarjetas['ocupacion'] === null)
            ->assertSee('No hay citas para hoy.');
    }

    public function test_el_fragmento_trae_solo_lo_que_se_recarga(): void
    {
        $paciente = $this->crearPaciente('11111111', 'Rosa');
        $medico = $this->crearMedico($this->crearEspecialidad('Cardiología'), 'a@x.com', 'Ríos');
        $this->crearCita($paciente, $medico, '2026-10-12', '11:00:00');

        $fragmento = $this->get(route('recepcion.panel', ['fragmento' => 1]))->assertOk()->getContent();

        $this->assertStringContainsString('Agenda de hoy', $fragmento);
        $this->assertStringContainsString('Prueba, Rosa', $fragmento);
        $this->assertStringNotContainsString('<html', $fragmento);
        $this->assertStringNotContainsString('Menú del panel', $fragmento);
    }

    public function test_hace_las_mismas_consultas_con_1_o_con_30_medicos(): void
    {
        $paciente = $this->crearPaciente('11111111');
        $especialidad = $this->crearEspecialidad('Cardiología');
        $sembrarMedico = function (int $numero) use ($paciente, $especialidad): void {
            $medico = $this->crearMedico($especialidad, "m{$numero}@x.com", "Medico {$numero}");
            $this->crearHorario($medico, 1, '08:00', '12:00', (string) $numero);
            $this->crearCita($paciente, $medico, '2026-10-12', '10:00:00');
        };

        $sembrarMedico(1);
        $conUno = $this->contarConsultas();

        foreach (range(2, 30) as $numero) {
            $sembrarMedico($numero);
        }

        $this->assertSame($conUno, $this->contarConsultas());
    }

    private function crearHorario(int $medicoId, int $diaSemana, string $inicio, string $fin, string $consultorio): void
    {
        DB::table('horarios_medicos')->insert([
            'medico_id' => $medicoId,
            'dia_semana' => $diaSemana,
            'hora_inicio' => "{$inicio}:00",
            'hora_fin' => "{$fin}:00",
            'duracion_consulta_minutos' => 30,
            'consultorio' => $consultorio,
        ]);
    }

    /**
     * @param  array<string, mixed>  $fila
     * @return list<mixed>
     */
    private function resumen(array $fila): array
    {
        return [$fila['estado'], $fila['consultorio'], $fila['total'], $fila['ocupados'], $fila['libres'], $fila['proximo_libre'], $fila['ocupacion']];
    }

    private function contarConsultas(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route('recepcion.panel'))->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }
}
