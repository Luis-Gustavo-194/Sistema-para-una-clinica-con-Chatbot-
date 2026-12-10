<?php

namespace App\Chatbot\Ejecutores;

use App\Chatbot\NormalizadorTexto;
use App\Chatbot\Respuesta;

// HU08: el paciente pide hablar con una persona o consulta algo que el asistente no resuelve
// (precios, seguros, reclamos...): se le dan los datos de contacto de recepción.
class DerivarRecepcion extends EjecutorSimple
{
    // Pedido explícito de hablar con una persona (sobre el texto normalizado). "persona" y "alguien"
    // solo cuentan junto a un verbo de contacto, para que "es para otra persona" no derive.
    const PEDIDO_EXPLICITO = '/\b(recepcion|recepcionista|admision|humano|asesora?|operadora?|agente)\b|\b(hablar|comunicarme|comunicame|pasame) con (una persona|alguien)\b|\bpersona real\b/';

    protected function responder(): Respuesta
    {
        return self::datosDeContacto('Mientras tanto, puedo ayudarte a agendar, cancelar o reprogramar una cita.');
    }

    /**
     * Dentro de un trámite se usa en lugar de BETO (un DNI o "no tengo dni" también le parecen
     * derivar_recepcion); fuera de él, cuando BETO duda o el motor de Python está apagado.
     */
    public static function esPedidoExplicito(string $mensaje): bool
    {
        return preg_match(self::PEDIDO_EXPLICITO, NormalizadorTexto::normalizar($mensaje)) === 1;
    }

    /**
     * Teléfonos, horario y dirección de la clínica con el botón «Llamar a recepción».
     * ChatbotController también la usa cuando el pedido llega en medio de un trámite.
     */
    public static function datosDeContacto(string $cierre): Respuesta
    {
        $fijo = config('clinica.telefonos.fijo');
        $celular = config('clinica.telefonos.celular');

        return Respuesta::enlace(
            "Con gusto te comunico con recepción 👩‍💼\n"
            ."📞 Teléfono: {$fijo} · Celular: {$celular}\n"
            .'🕒 Horario: '.config('clinica.horario')."\n"
            .'📍 Dirección: '.config('clinica.direccion')."\n"
            .$cierre,
            'Llamar a recepción',
            'tel:'.preg_replace('/[^\d+]/', '', $fijo),
        );
    }
}
