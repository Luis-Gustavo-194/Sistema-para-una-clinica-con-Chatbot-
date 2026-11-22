<?php

// Asistente virtual: motor NLP de Python (BETO afinado + extractor de entidades) y umbrales de confianza.
// Si Python no responde, las entidades se resuelven en Laravel (App\Chatbot\ExtractorEntidades).
return [

    // Servicio FastAPI que clasifica la intención (en Railway: http://chatbot.railway.internal:8001)
    'nlp_url' => env('CHATBOT_NLP_URL', 'http://127.0.0.1:8001'),

    // HU08: el asistente responde en menos de 3 s. Si el motor tarda más de esto se responde sin él
    // (menú o extractor de respaldo), así la respuesta total sigue por debajo de 3 s.
    'timeout' => (float) env('CHATBOT_NLP_TIMEOUT', 2),

    'connect_timeout' => (float) env('CHATBOT_NLP_CONNECT_TIMEOUT', 1),

    // Probabilidad de BETO (0 a 1) desde la que se acepta la intención sin preguntar
    'umbral_confianza' => (float) env('CHATBOT_UMBRAL_CONFIANZA', 0.60),

    // Entre este valor y umbral_confianza el bot pregunta "¿Quisiste decir…?"; por debajo, no entendió
    'umbral_aclaracion' => (float) env('CHATBOT_UMBRAL_ACLARACION', 0.40),

    // Etiqueta de cada intención en los botones de aclaración y del menú
    'intenciones' => [
        'agendar_cita' => 'Agendar una cita',
        'cancelar_cita' => 'Cancelar una cita',
        'reprogramar_cita' => 'Reprogramar una cita',
        'consultar_especialidades' => 'Ver especialidades',
        'consultar_agenda_medico' => 'Ver mi agenda (médicos)',
        'derivar_recepcion' => 'Hablar con recepción',
        'saludo' => 'Saludar',
        'despedida' => 'Despedirme',
    ],

    // Opciones que se ofrecen cuando el bot no entiende o el motor NLP está apagado
    'menu' => ['agendar_cita', 'cancelar_cita', 'reprogramar_cita', 'consultar_especialidades', 'derivar_recepcion'],
];
