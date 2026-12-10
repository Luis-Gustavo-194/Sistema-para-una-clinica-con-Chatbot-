<?php

namespace App\Services;

use App\Models\Cita;
use App\Models\Medico;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

// HU15 y HU16: reporte de atenciones (atendidas, canceladas e inasistencias) filtrable por periodo,
// especialidad y médico. La pantalla, el CSV y las pruebas usan los mismos filtros (filtrar()).
class ReporteService
{
    // Periodo máximo que se puede consultar de una vez
    const DIAS_MAXIMOS = 366;

    // En Perú (es-PE) Excel separa las columnas de un CSV con coma
    const SEPARADOR_CSV = ',';

    // Orden de los estados en el resumen y el gráfico (NULL cuenta como Pendiente)
    const ESTADOS = ['Pendiente', 'Confirmada', 'Atendida', 'No Asistio', 'Cancelada'];

    /**
     * @param  Builder<Cita>  $query
     * @param  array{desde: string, hasta: string, especialidad_id?: ?int, medico_id?: ?int}  $filtros
     * @return Builder<Cita>
     */
    public static function filtrar(Builder $query, array $filtros): Builder
    {
        return $query
            ->whereBetween('citas.fecha', [$filtros['desde'], $filtros['hasta']])
            ->when($filtros['medico_id'] ?? null, fn (Builder $q, int $medicoId) => $q->where('citas.medico_id', $medicoId))
            ->when($filtros['especialidad_id'] ?? null, fn (Builder $q, int $especialidadId) => $q->whereIn(
                'citas.medico_id',
                Medico::select('id')->where('especialidad_id', $especialidadId),
            ));
    }

    /**
     * @param  array{desde: string, hasta: string, especialidad_id?: ?int, medico_id?: ?int}  $filtros
     * @return array{total: int, por_estado: array<string, int>, atendidas: int, canceladas: int, no_asistio: int, tasa_cancelacion: ?float, tasa_inasistencia: ?float}
     */
    public static function resumen(array $filtros): array
    {
        $conteos = self::filtrar(Cita::query(), $filtros)
            ->selectRaw("coalesce(citas.estado, 'Pendiente') as estado_real, count(*) as total")
            ->groupBy('estado_real')
            ->pluck('total', 'estado_real');

        $porEstado = [];
        foreach (self::ESTADOS as $estado) {
            $porEstado[$estado] = (int) ($conteos[$estado] ?? 0);
        }

        $total = array_sum($porEstado);

        return [
            'total' => $total,
            'por_estado' => $porEstado,
            'atendidas' => $porEstado['Atendida'],
            'canceladas' => $porEstado['Cancelada'],
            'no_asistio' => $porEstado['No Asistio'],
            'tasa_cancelacion' => self::porcentaje($porEstado['Cancelada'], $total),
            'tasa_inasistencia' => self::porcentaje($porEstado['No Asistio'], $porEstado['Atendida'] + $porEstado['No Asistio']),
        ];
    }

    /**
     * Citas de cada médico en el periodo, con las atendidas, inasistencias y canceladas.
     *
     * @param  array{desde: string, hasta: string, especialidad_id?: ?int, medico_id?: ?int}  $filtros
     * @return Collection<int, object{medico_id: int, nombres: string, apellidos: string, especialidad: ?string, total: int, atendidas: int, no_asistio: int, canceladas: int}>
     */
    public static function porMedico(array $filtros): Collection
    {
        return self::filtrar(Cita::query(), $filtros)
            ->join('medicos', 'medicos.id', '=', 'citas.medico_id')
            ->leftJoin('especialidades', 'especialidades.id', '=', 'medicos.especialidad_id')
            ->selectRaw("citas.medico_id, medicos.nombres, medicos.apellidos, especialidades.nombre as especialidad, count(*) as total,
                sum(case when citas.estado = 'Atendida' then 1 else 0 end) as atendidas,
                sum(case when citas.estado = 'No Asistio' then 1 else 0 end) as no_asistio,
                sum(case when citas.estado = 'Cancelada' then 1 else 0 end) as canceladas")
            ->groupBy('citas.medico_id', 'medicos.nombres', 'medicos.apellidos', 'especialidades.nombre')
            ->orderByDesc('total')
            ->orderBy('medicos.apellidos')
            ->toBase()
            ->get();
    }

    /**
     * Datos del gráfico "por-especialidad" (resources/js/graficos.js).
     *
     * @param  array{desde: string, hasta: string, especialidad_id?: ?int, medico_id?: ?int}  $filtros
     * @return array{etiquetas: list<string>, valores: list<int>}
     */
    public static function porEspecialidad(array $filtros): array
    {
        $conteos = self::filtrar(Cita::query(), $filtros)
            ->join('medicos', 'medicos.id', '=', 'citas.medico_id')
            ->leftJoin('especialidades', 'especialidades.id', '=', 'medicos.especialidad_id')
            ->selectRaw("coalesce(especialidades.nombre, 'Sin especialidad') as especialidad, count(*) as total")
            ->groupBy('especialidad')
            ->orderByDesc('total')
            ->pluck('total', 'especialidad');

        return ['etiquetas' => $conteos->keys()->all(), 'valores' => $conteos->values()->map(fn ($total) => (int) $total)->all()];
    }

    /**
     * @param  array{desde: string, hasta: string, especialidad_id?: ?int, medico_id?: ?int}  $filtros
     * @return Builder<Cita>
     */
    public static function listado(array $filtros): Builder
    {
        return self::filtrar(Cita::with(['paciente', 'medico.especialidad']), $filtros)
            ->orderBy('citas.fecha')
            ->orderBy('citas.hora_inicio')
            ->orderBy('citas.id');
    }

    /**
     * Escribe el CSV del listado (BOM para que Excel lea las tildes). No incluye el DNI ni datos de
     * contacto del paciente: el reporte es estadístico (minimización de datos, Ley N.° 29733).
     *
     * @param  resource  $salida
     * @param  array{desde: string, hasta: string, especialidad_id?: ?int, medico_id?: ?int}  $filtros
     */
    public static function escribirCsv($salida, array $filtros): void
    {
        fwrite($salida, "\xEF\xBB\xBF");
        fputcsv($salida, ['Fecha', 'Hora', 'Paciente', 'Médico', 'Especialidad', 'Estado', 'Canal'], self::SEPARADOR_CSV, '"', '');

        self::listado($filtros)->lazy(500)->each(function (Cita $cita) use ($salida): void {
            $fila = [
                Carbon::parse($cita->fecha)->format('d/m/Y'),
                Carbon::parse($cita->hora_inicio)->format('H:i'),
                trim(($cita->paciente->apellidos ?? '').', '.($cita->paciente->nombres ?? ''), ', '),
                trim(($cita->medico->nombres ?? '').' '.($cita->medico->apellidos ?? '')),
                $cita->medico->especialidad->nombre ?? '',
                $cita->estado_texto,
                Cita::CANALES[$cita->canal] ?? (string) $cita->canal,
            ];

            fputcsv($salida, array_map(self::celda(...), $fila), self::SEPARADOR_CSV, '"', '');
        });
    }

    // Evita la inyección de fórmulas: Excel ejecutaría una celda que empieza con = + - @
    private static function celda(string $valor): string
    {
        return preg_match('/^[=+\-@\t\r]/', $valor) ? "'".$valor : $valor;
    }

    // Igual que AdminController::porcentaje(): null cuando no hay base para calcularlo
    private static function porcentaje(int $parte, int $total): ?float
    {
        return $total > 0 ? round($parte * 100 / $total, 1) : null;
    }
}
