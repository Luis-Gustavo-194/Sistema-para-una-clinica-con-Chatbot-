<?php

namespace App\Chatbot\Ejecutores;

use App\Chatbot\Respuesta;

// HU08: el paciente pide hablar con una persona o consulta algo que el asistente no resuelve
// (precios, seguros, reclamos...): se le dan los datos de contacto de recepción.
class DerivarRecepcion extends EjecutorSimple
{
    protected function responder(): Respuesta
    {
        $fijo = config('clinica.telefonos.fijo');
        $celular = config('clinica.telefonos.celular');

        return Respuesta::enlace(
            "Con gusto te comunico con recepción 👩‍💼\n"
            ."📞 Teléfono: {$fijo} · Celular: {$celular}\n"
            .'🕒 Horario: '.config('clinica.horario')."\n"
            .'📍 Dirección: '.config('clinica.direccion')."\n"
            .'Mientras tanto, puedo ayudarte a agendar, cancelar o reprogramar una cita.',
            'Llamar a recepción',
            'tel:'.preg_replace('/[^\d+]/', '', $fijo),
        );
    }
}
