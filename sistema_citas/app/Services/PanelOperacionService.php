<?php

namespace App\Services;

use App\Models\Cita;
use App\Models\Medico;
use Illuminate\Support\Collection;

// HU14: operación del día para recepción y administración: citas por estado, ocupación de los
// turnos, disponibilidad de cada médico en este momento y agenda completa del día.
// Hace siempre el mismo número de consultas, sin importar cuántos médicos o citas haya.
class PanelOperacionService
{
    /**
     * @return array{
     *     tarjetas: array{citas: int, por_atender: int, atendidas: int, no_asistio: int, canceladas: int, ocupacion: ?float, turnos_libres: int},
     *     medicos: list<array{medico: Medico, estado: string, tono: string, consultorio: ?string, total: int, ocupados: int, libres: int, proximo_libre: ?string, ocupacion: ?float}>,
     *     agenda: Collection<int, Cita>,
     *     actualizado: string
     * }
     */
    public static function resumenDelDia(): array
    {
        $hoy = today();
        $ahora = now()->format('H:i:s');

        // Citas de hoy por estado (las de estado NULL cuentan como Pendiente)
        $porEstado = Cita::where('fecha', $hoy->toDateString())
            ->selectRaw("coalesce(estado, 'Pendiente') as estado_real, count(*) as total")
            ->groupBy('estado_real')
            ->pluck('total', 'estado_real')
            ->map(fn ($total) => (int) $total);

        $medicos = Medico::activos()->with('especialidad')->orderBy('apellidos')->orderBy('nombres')->get();
        $turnosPorMedico = DisponibilidadService::turnosDelDiaPorMedico($medicos, $hoy);

        $filas = $medicos
            ->map(fn (Medico $medico) => self::disponibilidad($medico, $turnosPorMedico[$medico->id] ?? [], $ahora))
            ->all();

        $totalTurnos = array_sum(array_column($filas, 'total'));
        $ocupados = array_sum(array_column($filas, 'ocupados'));

        return [
            'tarjetas' => [
                'citas' => $porEstado->sum() - ($porEstado['Cancelada'] ?? 0),
                'por_atender' => ($porEstado['Pendiente'] ?? 0) + ($porEstado['Confirmada'] ?? 0),
                'atendidas' => $porEstado['Atendida'] ?? 0,
                'no_asistio' => $porEstado['No Asistio'] ?? 0,
                'canceladas' => $porEstado['Cancelada'] ?? 0,
                'ocupacion' => self::porcentaje($ocupados, $totalTurnos),
                'turnos_libres' => array_sum(array_column($filas, 'libres')),
            ],
            'medicos' => $filas,
            'agenda' => Cita::with(['paciente', 'medico.especialidad'])
                ->noCanceladas()
                ->where('fecha', $hoy->toDateString())
                ->orderBy('hora_inicio')
                ->get(),
            'actualizado' => now()->format('H:i:s'),
        ];
    }

    /**
     * Estado del médico ahora mismo, según sus turnos de hoy.
     *
     * @param  list<array{inicio: string, fin: string, consultorio: ?string, libre: bool}>  $turnos
     * @return array{medico: Medico, estado: string, tono: string, consultorio: ?string, total: int, ocupados: int, libres: int, proximo_libre: ?string, ocupacion: ?float}
     */
    private static function disponibilidad(Medico $medico, array $turnos, string $ahora): array
    {
        $ocupados = count(array_filter($turnos, fn (array $turno) => ! $turno['libre']));
        // Turnos que todavía se pueden ofrecer hoy (los ya pasados no cuentan)
        $libresPorVenir = array_values(array_filter($turnos, fn (array $turno) => $turno['libre'] && $turno['inicio'] > $ahora));
        $actual = collect($turnos)->first(fn (array $turno) => $turno['inicio'] <= $ahora && $ahora < $turno['fin']);

        [$estado, $tono] = match (true) {
            $turnos === [] => ['Sin horario hoy', 'neutro'],
            $actual !== null && ! $actual['libre'] => ['En consulta', 'aviso'],
            $actual !== null => ['Disponible', 'exito'],
            $ahora < $turnos[0]['inicio'] => ['Atiende desde las '.substr($turnos[0]['inicio'], 0, 5), 'info'],
            $libresPorVenir !== [] => ['Disponible', 'exito'],
            default => ['Terminó su jornada', 'neutro'],
        };

        return [
            'medico' => $medico,
            'estado' => $estado,
            'tono' => $tono,
            'consultorio' => $turnos[0]['consultorio'] ?? null,
            'total' => count($turnos),
            'ocupados' => $ocupados,
            'libres' => count($libresPorVenir),
            'proximo_libre' => isset($libresPorVenir[0]) ? substr($libresPorVenir[0]['inicio'], 0, 5) : null,
            'ocupacion' => self::porcentaje($ocupados, count($turnos)),
        ];
    }

    // Igual que AdminController::porcentaje(): null cuando no hay base para calcularlo
    private static function porcentaje(int $parte, int $total): ?float
    {
        return $total > 0 ? round($parte * 100 / $total, 1) : null;
    }
}
