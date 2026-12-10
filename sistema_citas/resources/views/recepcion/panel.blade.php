@extends('layouts.recepcion')

@section('titulo', 'Panel del día')
@section('subtitulo', 'Citas, turnos y disponibilidad de los médicos · ' . ucfirst(today()->translatedFormat('l d/m/Y')) . ' · se actualiza solo cada minuto')

@php
    // Porcentaje listo para mostrar: "—" cuando no hay turnos sobre los que calcularlo
    $pct = fn ($valor) => $valor === null ? '—' : number_format($valor, 1) . '%';
@endphp

@section('contenido')
    {{-- HU14: resources/js/panel-en-vivo.js vuelve a pedir el fragmento "panel" cada $intervalo segundos --}}
    <div x-data="panelEnVivo" data-url="{{ route('recepcion.panel', ['fragmento' => 1]) }}" data-intervalo="{{ $intervalo }}">
        <div class="mb-5 flex flex-wrap items-center gap-3 text-sm print:hidden">
            <x-ui.boton variante="secundario" tamano="sm" x-on:click="actualizar()" x-bind:disabled="cargando">
                <x-icono nombre="reloj" class="size-4" /> Actualizar ahora
            </x-ui.boton>
            <p role="status" aria-live="polite">
                <span x-show="cargando" x-cloak class="text-on-surface">Actualizando…</span>
                <span x-show="error" x-cloak x-text="error" class="font-medium text-danger"></span>
            </p>
        </div>

        <div x-ref="contenido" x-bind:aria-busy="cargando ? 'true' : 'false'">
            @fragment('panel')
                <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                    <x-ui.metrica titulo="Citas de hoy" :valor="$tarjetas['citas']"
                                  :detalle="$tarjetas['por_atender'] . ' por atender · ' . $tarjetas['atendidas'] . ' atendida(s)'" />
                    <x-ui.metrica titulo="Ocupación de turnos" :valor="$pct($tarjetas['ocupacion'])" tono="info"
                                  :detalle="$tarjetas['turnos_libres'] . ' turno(s) libre(s) desde ahora'" />
                    <x-ui.metrica titulo="No asistió" :valor="$tarjetas['no_asistio']" tono="aviso" detalle="Pacientes que no llegaron a su cita" />
                    <x-ui.metrica titulo="Canceladas hoy" :valor="$tarjetas['canceladas']" tono="peligro" detalle="Turnos que quedaron libres" />
                </div>

                <section class="mt-8">
                    <h2 class="mb-3 text-base font-semibold text-on-surface-strong">Disponibilidad de los médicos</h2>
                    <x-ui.tabla>
                        <thead>
                            <tr><th>Médico</th><th>Ahora</th><th>Consultorio</th><th>Ocupación</th><th>Próximo turno libre</th><th class="text-right">Libres</th></tr>
                        </thead>
                        <tbody>
                            @forelse ($medicos as $fila)
                                <tr>
                                    <td>
                                        <span class="block font-medium text-on-surface-strong">Dr(a). {{ $fila['medico']->nombres }} {{ $fila['medico']->apellidos }}</span>
                                        <span class="text-xs">{{ $fila['medico']->especialidad->nombre ?? '—' }}</span>
                                    </td>
                                    <td><x-ui.insignia :tono="$fila['tono']">{{ $fila['estado'] }}</x-ui.insignia></td>
                                    <td>{{ $fila['consultorio'] ?? '—' }}</td>
                                    <td class="whitespace-nowrap">
                                        @if ($fila['total'] > 0)
                                            <meter min="0" max="100" value="{{ $fila['ocupacion'] }}" class="h-2 w-20 align-middle"
                                                   aria-label="Ocupación {{ $pct($fila['ocupacion']) }}"></meter>
                                            <span class="ml-2 text-xs tabular-nums">{{ $fila['ocupados'] }}/{{ $fila['total'] }}</span>
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td>{{ $fila['proximo_libre'] ? \Carbon\Carbon::parse($fila['proximo_libre'])->format('h:i A') : '—' }}</td>
                                    <td class="text-right tabular-nums">{{ $fila['libres'] }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="py-8 text-center">No hay médicos activos.</td></tr>
                            @endforelse
                        </tbody>
                    </x-ui.tabla>
                </section>

                <section class="mt-8">
                    <h2 class="mb-3 text-base font-semibold text-on-surface-strong">Agenda de hoy</h2>
                    <x-ui.tabla>
                        <thead>
                            <tr><th>Hora</th><th>Paciente</th><th>Médico</th><th>Especialidad</th><th>Canal</th><th>Estado</th></tr>
                        </thead>
                        <tbody>
                            @forelse ($agenda as $cita)
                                <tr>
                                    <td class="whitespace-nowrap tabular-nums">{{ \Carbon\Carbon::parse($cita->hora_inicio)->format('h:i A') }}</td>
                                    <td>
                                        <a href="{{ route('recepcion.pacientes.show', $cita->paciente_id) }}" class="font-medium text-primary hover:underline">
                                            {{ $cita->paciente->apellidos ?? '' }}, {{ $cita->paciente->nombres ?? '' }}
                                        </a>
                                    </td>
                                    <td>Dr(a). {{ $cita->medico->apellidos ?? '—' }}</td>
                                    <td>{{ $cita->medico->especialidad->nombre ?? '—' }}</td>
                                    <td>{{ \App\Models\Cita::CANALES[$cita->canal] ?? $cita->canal }}</td>
                                    <td><x-estado-cita :cita="$cita" /></td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="py-8 text-center">No hay citas para hoy.</td></tr>
                            @endforelse
                        </tbody>
                    </x-ui.tabla>
                </section>

                <p class="mt-4 text-xs text-on-surface">Actualizado a las {{ $actualizado }}</p>
            @endfragment
        </div>
    </div>
@endsection
