<?php

namespace App\Chatbot;

// Pregunta al motor NLP (BETO afinado) qué quiere el paciente y decide según la probabilidad:
// alta → se acepta; intermedia → se le pregunta "¿Quisiste decir…?"; baja → no se entendió.
// Los umbrales están en config/chatbot.php. La misma respuesta trae las entidades del mensaje.
class ServicioIntenciones
{
    public function __construct(private ClienteNlp $cliente) {}

    /**
     * @throws MotorNlpNoDisponible
     */
    public function interpretar(string $mensaje): Interpretacion
    {
        $datos = $this->cliente->enviar('/nlp/parse', $mensaje);

        $intencion = (string) ($datos['intencion'] ?? 'desconocida');
        $confianza = is_numeric($datos['confianza'] ?? null) ? (float) $datos['confianza'] : null;

        // Candidatas conocidas, de mayor a menor probabilidad (Python envía las 3 mejores)
        $conocidas = config('chatbot.intenciones');
        $candidatas = collect($datos['candidatas'] ?? [['intencion' => $intencion]])
            ->pluck('intencion')
            ->filter(fn ($i) => is_string($i) && array_key_exists($i, $conocidas))
            ->values()
            ->all();

        $entidades = is_array($datos['entidades'] ?? null) ? $datos['entidades'] : null;

        return new Interpretacion($intencion, $confianza, $candidatas, $this->decidir($intencion, $confianza), $entidades);
    }

    private function decidir(string $intencion, ?float $confianza): string
    {
        if (! array_key_exists($intencion, config('chatbot.intenciones'))) {
            return Interpretacion::DESCONOCIDA;
        }

        // Sin confianza (versión anterior del motor) se confía en la intención recibida
        if ($confianza === null || $confianza >= config('chatbot.umbral_confianza')) {
            return Interpretacion::ACEPTADA;
        }

        return $confianza >= config('chatbot.umbral_aclaracion') ? Interpretacion::ACLARAR : Interpretacion::DESCONOCIDA;
    }
}
