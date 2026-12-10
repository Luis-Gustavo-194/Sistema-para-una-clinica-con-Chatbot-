<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Auditoria;
use App\Models\Especialidad;
use App\Models\Medico;
use App\Services\ReporteService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

// HU15 y HU16: reporte de atenciones con filtros combinables y descarga CSV con los mismos filtros
class ReporteController extends Controller
{
    public function index(Request $request): View
    {
        // Antes de validar, porque validarFiltros() completa el periodo por defecto
        $filtrado = $request->anyFilled(['desde', 'hasta', 'especialidad_id', 'medico_id']);
        $filtros = $this->validarFiltros($request);

        return view('admin.reportes.index', [
            'filtros' => $filtros,
            'filtrado' => $filtrado,
            'resumen' => ReporteService::resumen($filtros),
            'porMedico' => ReporteService::porMedico($filtros),
            'porEspecialidad' => ReporteService::porEspecialidad($filtros),
            'citas' => ReporteService::listado($filtros)->paginate(25)->withQueryString(),
            'especialidades' => Especialidad::orderBy('nombre')->get(['id', 'nombre']),
            'medicos' => Medico::orderBy('apellidos')->orderBy('nombres')->get(['id', 'nombres', 'apellidos', 'especialidad_id']),
        ]);
    }

    public function exportar(Request $request): StreamedResponse
    {
        $filtros = $this->validarFiltros($request);

        Auditoria::registrar("Exportó el reporte de atenciones del {$filtros['desde']} al {$filtros['hasta']}", 'citas');

        return response()->streamDownload(function () use ($filtros): void {
            $salida = fopen('php://output', 'w');
            ReporteService::escribirCsv($salida, $filtros);
            fclose($salida);
        }, "reporte_atenciones_{$filtros['desde']}_{$filtros['hasta']}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Sin periodo elegido se muestra el mes actual.
     *
     * @return array{desde: string, hasta: string, especialidad_id: ?int, medico_id: ?int}
     */
    private function validarFiltros(Request $request): array
    {
        $request->merge([
            'desde' => $request->filled('desde') ? $request->input('desde') : today()->startOfMonth()->toDateString(),
            'hasta' => $request->filled('hasta') ? $request->input('hasta') : today()->endOfMonth()->toDateString(),
        ]);

        $validados = $request->validate([
            'desde' => ['required', 'date_format:Y-m-d'],
            'hasta' => ['required', 'date_format:Y-m-d', 'after_or_equal:desde'],
            'especialidad_id' => ['nullable', 'integer', 'exists:especialidades,id'],
            'medico_id' => ['nullable', 'integer', 'exists:medicos,id'],
        ], [
            'desde.date_format' => 'La fecha inicial no tiene un formato válido.',
            'hasta.date_format' => 'La fecha final no tiene un formato válido.',
            'hasta.after_or_equal' => 'La fecha final no puede ser anterior a la fecha inicial.',
            'especialidad_id.exists' => 'La especialidad elegida no existe.',
            'medico_id.exists' => 'El médico elegido no existe.',
        ]);

        if (Carbon::parse($validados['desde'])->diffInDays(Carbon::parse($validados['hasta'])) >= ReporteService::DIAS_MAXIMOS) {
            throw ValidationException::withMessages(['hasta' => 'El periodo del reporte no puede superar un año.']);
        }

        return [
            'desde' => $validados['desde'],
            'hasta' => $validados['hasta'],
            'especialidad_id' => isset($validados['especialidad_id']) ? (int) $validados['especialidad_id'] : null,
            'medico_id' => isset($validados['medico_id']) ? (int) $validados['medico_id'] : null,
        ];
    }
}
