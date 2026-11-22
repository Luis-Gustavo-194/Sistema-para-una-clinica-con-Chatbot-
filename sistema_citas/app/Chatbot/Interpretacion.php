<?php

namespace App\Chatbot;

// Resultado del servicio de intenciones. decision: 'aceptada', 'aclarar' o 'desconocida'.
// entidades: las que extrajo el motor NLP (null si no las envió).
final readonly class Interpretacion
{
    const ACEPTADA = 'aceptada';

    const ACLARAR = 'aclarar';

    const DESCONOCIDA = 'desconocida';

    /**
     * @param  array<int, string>  $candidatas
     * @param  array<string, mixed>|null  $entidades
     */
    public function __construct(
        public string $intencion,
        public ?float $confianza,
        public array $candidatas,
        public string $decision,
        public ?array $entidades = null,
    ) {}
}
