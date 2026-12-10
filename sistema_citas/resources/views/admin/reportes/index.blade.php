@extends('layouts.admin')

@section('titulo', 'Reporte de atenciones')
@section('subtitulo', 'Citas atendidas, canceladas e inasistencias del ' . \Carbon\Carbon::parse($filtros['desde'])->format('d/m/Y') . ' al ' . \Carbon\Carbon::parse($filtros['hasta'])->format('d/m/Y'))

@php
    // Porcentaje listo para mostrar: "—" cuando no hay base para calcularlo
    $pct = fn ($valor) => $valor === null ? '—' : number_format($valor, 1) . '%';
    $nombresEspecialidad = $especialidades->pluck('nombre', 'id');
    $grafico = ['etiquetas' => array_keys($resumen['por_estado']), 'valores' => array_values($resumen['por_estado'])];
@endphp

@section('acciones')
    {{-- La descarga lleva los mismos filtros que la pantalla (HU16) --}}
    <x-ui.boton :href="route('admin.reportes.exportar', array_filter($filtros))" variante="secundario">
        <x-icono nombre="documento" class="size-4" /> Descargar CSV
    </x-ui.boton>
    <x-ui.boton variante="fantasma" x-data x-on:click="window.print()">Imprimir / guardar PDF</x-ui.boton>
@endsection

@section('contenido')
    {{-- HU16: filtros combinables por periodo, especialidad y médico --}}
    <form method="GET" action="{{ route('admin.reportes.index') }}" class="mb-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-5 lg:items-end print:hidden">
        <x-ui.input nombre="desde" etiqueta="Desde" type="date" :valor="$filtros['desde']" />
        <x-ui.input nombre="hasta" etiqueta="Hasta" type="date" :valor="$filtros['hasta']" />
        <x-ui.select nombre="especialidad_id" etiqueta="Especialidad">
            <option value="">Todas</option>
            @foreach ($especialidades as $especialidad)
                <option value="{{ $especialidad->id }}" @selected($filtros['especialidad_id'] === $especialidad->id)>{{ $especialidad->nombre }}</option>
            @endforeach
        </x-ui.select>
        <x-ui.select nombre="medico_id" etiqueta="Médico">
            <option value="">Todos</option>
            @foreach ($medicos->groupBy('especialidad_id') as $especialidadId => $delGrupo)
                <optgroup label="{{ $nombresEspecialidad[$especialidadId] ?? 'Sin especialidad' }}">
                    @foreach ($delGrupo as $medico)
                        <option value="{{ $medico->id }}" @selected($filtros['medico_id'] === $medico->id)>{{ $medico->apellidos }}, {{ $medico->nombres }}</option>
                    @endforeach
                </optgroup>
            @endforeach
        </x-ui.select>
        <div class="flex flex-wrap items-center gap-3">
            <x-ui.boton type="submit" variante="secundario"><x-icono nombre="buscar" class="size-4" /> Filtrar</x-ui.boton>
            @if ($filtrado)
                <x-ui.boton :href="route('admin.reportes.index')" variante="fantasma">Limpiar</x-ui.boton>
            @endif
        </div>
    </form>

    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <x-ui.metrica titulo="Citas del periodo" :valor="$resumen['total']" :detalle="($resumen['por_estado']['Pendiente'] + $resumen['por_estado']['Confirmada']) . ' pendiente(s) o confirmada(s)'" />
        <x-ui.metrica titulo="Atendidas" :valor="$resumen['atendidas']" tono="exito" detalle="Atenciones realizadas" />
        <x-ui.metrica titulo="Tasa de cancelación" :valor="$pct($resumen['tasa_cancelacion'])" tono="peligro"
                      :detalle="$resumen['canceladas'] . ' cancelada(s) sobre el total'" />
        <x-ui.metrica titulo="Tasa de inasistencia" :valor="$pct($resumen['tasa_inasistencia'])" tono="aviso"
                      :detalle="$resumen['no_asistio'] . ' «No asistió» sobre las citas ya realizadas'" />
    </div>

    @if ($resumen['total'] === 0)
        <x-ui.alerta class="mt-6" titulo="Sin resultados">No hay citas con estos filtros. Prueba con otro periodo, especialidad o médico.</x-ui.alerta>
    @else
        {{-- Gráficos (resources/js/graficos.js) --}}
        <div class="mt-8 grid gap-5 xl:grid-cols-2">
            <x-ui.tarjeta titulo="Citas por estado">
                <div class="relative h-64">
                    <canvas data-grafico="por-estado" data-datos='@json($grafico)' role="img" aria-label="Gráfico de barras de citas por estado"></canvas>
                </div>
            </x-ui.tarjeta>
            <x-ui.tarjeta titulo="Citas por especialidad">
                <div class="relative h-64">
                    <canvas data-grafico="por-especialidad" data-datos='@json($porEspecialidad)' role="img" aria-label="Gráfico de barras de citas por especialidad"></canvas>
                </div>
            </x-ui.tarjeta>
        </div>

        <section class="mt-8">
            <h2 class="mb-3 text-base font-semibold text-on-surface-strong">Atenciones por médico</h2>
            <x-ui.tabla>
                <thead>
                    <tr><th>Médico</th><th class="text-right">Citas</th><th class="text-right">Atendidas</th><th class="text-right">No asistió</th><th class="text-right">Canceladas</th></tr>
                </thead>
                <tbody>
                    @foreach ($porMedico as $fila)
                        <tr>
                            <td>
                                <span class="block font-medium text-on-surface-strong">Dr(a). {{ $fila->nombres }} {{ $fila->apellidos }}</span>
                                <span class="text-xs">{{ $fila->especialidad ?? '—' }}</span>
                            </td>
                            <td class="text-right tabular-nums">{{ $fila->total }}</td>
                            <td class="text-right tabular-nums">{{ $fila->atendidas }}</td>
                            <td class="text-right tabular-nums">{{ $fila->no_asistio }}</td>
                            <td class="text-right tabular-nums">{{ $fila->canceladas }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-ui.tabla>
        </section>

        <section class="mt-8">
            <h2 class="mb-3 text-base font-semibold text-on-surface-strong">Detalle de citas</h2>
            <x-ui.tabla>
                <thead>
                    <tr><th>Fecha</th><th>Hora</th><th>Paciente</th><th>Médico</th><th>Especialidad</th><th>Canal</th><th>Estado</th></tr>
                </thead>
                <tbody>
                    @foreach ($citas as $cita)
                        <tr>
                            <td class="whitespace-nowrap tabular-nums">{{ \Carbon\Carbon::parse($cita->fecha)->format('d/m/Y') }}</td>
                            <td class="whitespace-nowrap tabular-nums">{{ \Carbon\Carbon::parse($cita->hora_inicio)->format('h:i A') }}</td>
                            <td class="text-on-surface-strong">{{ $cita->paciente->apellidos ?? '' }}, {{ $cita->paciente->nombres ?? '' }}</td>
                            <td>Dr(a). {{ $cita->medico->apellidos ?? '—' }}</td>
                            <td>{{ $cita->medico->especialidad->nombre ?? '—' }}</td>
                            <td>{{ \App\Models\Cita::CANALES[$cita->canal] ?? $cita->canal }}</td>
                            <td><x-estado-cita :cita="$cita" /></td>
                        </tr>
                    @endforeach
                </tbody>
            </x-ui.tabla>

            <div class="print:hidden">{{ $citas->links('vendor.pagination.clinica') }}</div>
        </section>
    @endif
@endsection
