<?php

namespace App\Chatbot\Ejecutores;

use App\Chatbot\Respuesta;

// HU08: cierre de la conversación
class Despedida extends EjecutorSimple
{
    protected function responder(): Respuesta
    {
        return new Respuesta('¡Gracias por escribirnos! Que tengas un buen día. Si necesitas algo más, aquí estaré las 24 horas.');
    }
}
