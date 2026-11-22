<?php

namespace App\Chatbot;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

// Conexión con el motor NLP de Python (FastAPI). Envía el mensaje y la fecha de hoy de la clínica
// (para que "mañana" o "el viernes" se resuelvan en su zona horaria). Los tiempos de espera están
// en config/chatbot.php para cumplir el requisito de responder en menos de 3 segundos.
class ClienteNlp
{
    /**
     * @return array<string, mixed>
     *
     * @throws MotorNlpNoDisponible
     */
    public function enviar(string $ruta, string $texto): array
    {
        try {
            $respuesta = Http::connectTimeout(config('chatbot.connect_timeout'))
                ->timeout(config('chatbot.timeout'))
                ->post(rtrim(config('chatbot.nlp_url'), '/').$ruta, ['texto' => $texto, 'hoy' => today()->toDateString()]);
        } catch (ConnectionException) {
            throw new MotorNlpNoDisponible('El motor NLP de Python no responde.');
        }

        if (! $respuesta->successful()) {
            throw new MotorNlpNoDisponible('El motor NLP tuvo un problema. Intenta de nuevo en unos momentos.');
        }

        return (array) $respuesta->json();
    }
}
