<?php

namespace Tests\Feature\Admin;

use App\Models\Auditoria;
use App\Models\Rol;
use App\Models\Usuario;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\EsquemaClinica;
use Tests\TestCase;

// HU15 y HU16: reporte de atenciones con filtros por periodo, especialidad y médico, y descarga CSV
class ReporteAtencionesTest extends TestCase
{
    use EsquemaClinica;

    /** @var array<string, int> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEsquemaClinica();
        $this->actingAs(Usuario::find($this->crearUsuario(Rol::ADMINISTRADOR, 'admin@x.com')));
        $this->travelTo(Carbon::parse('2026-10-15 10:00:00'));

        $this->ids['cardiologia'] = $this->crearEspecialidad('Cardiología');
        $this->ids['pediatria'] = $this->crearEspecialidad('Pediatría');
        $this->ids['rios'] = $this->crearMedico($this->ids['cardiologia'], 'rios@x.com', 'Ríos');
        $this->ids['salazar'] = $this->crearMedico($this->ids['pediatria'], 'salazar@x.com', 'Salazar');

        $paciente = $this->crearPaciente('11111111', 'Rosa');
        $this->crearCita($paciente, $this->ids['rios'], '2026-10-01', '09:00:00', 'Atendida');
        $this->crearCita($paciente, $this->ids['rios'], '2026-10-02', '09:00:00', 'Cancelada');
        $this->crearCita($paciente, $this->ids['rios'], '2026-10-03', '09:00:00', 'No Asistio');
        $this->crearCita($paciente, $this->ids['rios'], '2026-10-20', '09:00:00', null);
        $this->crearCita($paciente, $this->ids['salazar'], '2026-10-05', '10:00:00', 'Atendida');
        $this->crearCita($paciente, $this->ids['salazar'], '2026-10-25', '10:00:00', 'Confirmada');
        $this->crearCita($paciente, $this->ids['rios'], '2026-09-10', '09:00:00', 'Atendida'); // mes anterior
    }

    public function test_sin_filtros_resume_el_mes_actual_por_estado_y_por_medico(): void
    {
        $respuesta = $this->get(route('admin.reportes.index'))->assertOk();

        $this->assertSame([
            'total' => 6,
            'por_estado' => ['Pendiente' => 1, 'Confirmada' => 1, 'Atendida' => 2, 'No Asistio' => 1, 'Cancelada' => 1],
            'atendidas' => 2,
            'canceladas' => 1,
            'no_asistio' => 1,
            'tasa_cancelacion' => 16.7,
            'tasa_inasistencia' => 33.3,
        ], $respuesta->viewData('resumen'));

        $rios = $respuesta->viewData('porMedico')->firstWhere('apellidos', 'Ríos');
        $this->assertSame([4, 1, 1, 1], [(int) $rios->total, (int) $rios->atendidas, (int) $rios->no_asistio, (int) $rios->canceladas]);
        $this->assertSame(['Cardiología', 'Pediatría'], $respuesta->viewData('porEspecialidad')['etiquetas']);
    }

    /** @return array<string, array{array<string, string>, int}> */
    public static function filtros(): array
    {
        return [
            'rango de fechas' => [['desde' => '2026-10-01', 'hasta' => '2026-10-03'], 3],
            'especialidad en el mes actual' => [['especialidad_id' => 'cardiologia'], 4],
            'médico en dos meses' => [['desde' => '2026-09-01', 'hasta' => '2026-10-31', 'medico_id' => 'rios'], 5],
            'especialidad y médico que coinciden' => [['especialidad_id' => 'pediatria', 'medico_id' => 'salazar'], 2],
            'especialidad y médico que no coinciden' => [['especialidad_id' => 'pediatria', 'medico_id' => 'rios'], 0],
            'periodo sin citas' => [['desde' => '2026-11-01', 'hasta' => '2026-11-30'], 0],
        ];
    }

    #[DataProvider('filtros')]
    public function test_los_filtros_se_combinan_y_coinciden_con_la_bd(array $filtros, int $esperadas): void
    {
        $filtros = array_map(fn (string $valor) => $this->ids[$valor] ?? $valor, $filtros);

        $respuesta = $this->get(route('admin.reportes.index', $filtros))->assertOk();

        $this->assertSame($esperadas, $respuesta->viewData('resumen')['total']);
        $this->assertSame($esperadas, $respuesta->viewData('citas')->total());
        $this->assertSame($esperadas, $this->contarEnBd($filtros));
    }

    public function test_sin_resultados_muestra_un_aviso(): void
    {
        $this->get(route('admin.reportes.index', ['desde' => '2026-11-01', 'hasta' => '2026-11-30']))
            ->assertOk()
            ->assertSee('No hay citas con estos filtros.')
            ->assertDontSee('data-grafico', false);
    }

    /** @return array<string, array{array<string, mixed>, string, string}> */
    public static function filtrosInvalidos(): array
    {
        return [
            'fecha final anterior a la inicial' => [['desde' => '2026-10-10', 'hasta' => '2026-10-01'], 'hasta', 'La fecha final no puede ser anterior a la fecha inicial.'],
            'periodo de más de un año' => [['desde' => '2025-01-01', 'hasta' => '2026-10-01'], 'hasta', 'El periodo del reporte no puede superar un año.'],
            'formato de fecha' => [['desde' => '01/10/2026'], 'desde', 'La fecha inicial no tiene un formato válido.'],
            'especialidad inexistente' => [['especialidad_id' => 999], 'especialidad_id', 'La especialidad elegida no existe.'],
        ];
    }

    #[DataProvider('filtrosInvalidos')]
    public function test_valida_los_filtros(array $filtros, string $campo, string $mensaje): void
    {
        $this->get(route('admin.reportes.index', $filtros))->assertSessionHasErrors([$campo => $mensaje]);
    }

    public function test_el_enlace_de_descarga_conserva_los_filtros(): void
    {
        $filtros = ['desde' => '2026-10-01', 'hasta' => '2026-10-31', 'especialidad_id' => $this->ids['pediatria']];

        $this->get(route('admin.reportes.index', $filtros))
            ->assertOk()
            ->assertSee(e(route('admin.reportes.exportar', $filtros)), false);
    }

    public function test_el_csv_tiene_las_mismas_citas_que_el_filtro_y_queda_en_la_auditoria(): void
    {
        $respuesta = $this->get(route('admin.reportes.exportar', ['medico_id' => $this->ids['rios']]))
            ->assertOk()
            ->assertDownload('reporte_atenciones_2026-10-01_2026-10-31.csv');

        $contenido = $respuesta->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $contenido);

        $lineas = array_map(str_getcsv(...), explode("\n", trim(substr($contenido, 3))));
        $this->assertSame(['Fecha', 'Hora', 'Paciente', 'Médico', 'Especialidad', 'Estado', 'Canal'], $lineas[0]);
        $this->assertSame([
            ['01/10/2026', 'Atendida'],
            ['02/10/2026', 'Cancelada'],
            ['03/10/2026', 'No asistió'],
            ['20/10/2026', 'Pendiente'],
        ], array_map(fn (array $fila) => [$fila[0], $fila[5]], array_slice($lineas, 1)));
        $this->assertSame(['Prueba, Rosa', 'Doc Ríos', 'Cardiología'], array_slice($lineas[1], 2, 3));

        $this->assertTrue(Auditoria::where('accion', 'Exportó el reporte de atenciones del 2026-10-01 al 2026-10-31')->exists());
    }

    public function test_el_csv_neutraliza_las_formulas(): void
    {
        DB::table('pacientes')->update(['apellidos' => '=HYPERLINK("http://malo.example")']);

        $contenido = $this->get(route('admin.reportes.exportar'))->streamedContent();

        $this->assertStringContainsString('"\'=HYPERLINK(""http://malo.example""), Rosa"', $contenido);
    }

    /** @param  array<string, mixed>  $filtros */
    private function contarEnBd(array $filtros): int
    {
        return DB::table('citas')
            ->join('medicos', 'medicos.id', '=', 'citas.medico_id')
            ->whereBetween('citas.fecha', [$filtros['desde'] ?? '2026-10-01', $filtros['hasta'] ?? '2026-10-31'])
            ->when($filtros['especialidad_id'] ?? null, fn ($q, $id) => $q->where('medicos.especialidad_id', $id))
            ->when($filtros['medico_id'] ?? null, fn ($q, $id) => $q->where('citas.medico_id', $id))
            ->count();
    }
}
