<?php

namespace App\Chatbot;

use App\Models\Especialidad;
use App\Models\Medico;

// HU21: entidades del mensaje (especialidad, médico, fecha, hora y DNI). Las extrae el motor NLP de
// Python (spaCy EntityRuler con el diccionario de la BD); si Python no responde o no las envía,
// las resuelve ExtractorEntidades de Laravel, que queda como respaldo.
class ServicioEntidades
{
    public function __construct(private ClienteNlp $cliente, private ExtractorEntidades $respaldo) {}

    // Primer mensaje: /nlp/parse ya trajo las entidades junto con la intención
    public function desdeInterpretacion(Interpretacion $interpretacion, string $mensaje): Entidades
    {
        return $interpretacion->entidades !== null
            ? $this->desdeMotor($interpretacion->entidades)
            : $this->respaldo->extraer($mensaje);
    }

    // Mensajes dentro de un flujo: solo hacen falta las entidades (/nlp/entidades, sin BETO)
    public function extraer(string $mensaje): Entidades
    {
        try {
            $datos = $this->cliente->enviar('/nlp/entidades', $mensaje);
        } catch (MotorNlpNoDisponible) {
            return $this->respaldo->extraer($mensaje);
        }

        return is_array($datos['entidades'] ?? null)
            ? $this->desdeMotor($datos['entidades'])
            : $this->respaldo->extraer($mensaje);
    }

    /**
     * Convierte la respuesta del motor en modelos. Una especialidad o un médico que ya no está
     * activo se ignora aunque Python lo tenga en su catálogo (se relee cada minuto).
     *
     * @param  array{especialidad?: array{id?: int}|null, medico?: array{id?: int}|null, fecha?: string|null, hora?: string|null, dni?: string|null}  $entidades
     */
    public function desdeMotor(array $entidades): Entidades
    {
        $especialidadId = $entidades['especialidad']['id'] ?? null;
        $medicoId = $entidades['medico']['id'] ?? null;

        return new Entidades(
            dni: $this->conFormato($entidades['dni'] ?? null, '/^\d{8}$/'),
            especialidad: $especialidadId ? Especialidad::where('estado', 1)->find($especialidadId) : null,
            medico: $medicoId ? Medico::activos()->find($medicoId) : null,
            fecha: $this->conFormato($entidades['fecha'] ?? null, '/^\d{4}-\d{2}-\d{2}$/'),
            hora: $this->conFormato($entidades['hora'] ?? null, '/^\d{2}:\d{2}$/'),
        );
    }

    private function conFormato(mixed $valor, string $formato): ?string
    {
        return is_string($valor) && preg_match($formato, $valor) ? $valor : null;
    }
}
