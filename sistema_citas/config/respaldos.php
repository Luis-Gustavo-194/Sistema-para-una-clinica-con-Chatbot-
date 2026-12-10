<?php

// HU19: respaldos de la base de datos con `php artisan respaldo:generar` y `php artisan respaldo:verificar`.
// Los archivos se guardan en storage/app/private/respaldos (fuera de la carpeta pública).
return [

    // Ruta de mysqldump.exe y mysql.exe. Con solo el nombre se buscan en el PATH del sistema.
    'mysqldump' => env('RESPALDO_MYSQLDUMP', 'mysqldump'),

    'mysql' => env('RESPALDO_MYSQL', 'mysql'),

    // Carpeta dentro del disco "local" (storage/app/private)
    'carpeta' => env('RESPALDO_CARPETA', 'respaldos'),

    // Los respaldos más antiguos que estos días se borran después de generar uno nuevo
    'retencion_dias' => (int) env('RESPALDO_RETENCION_DIAS', 7),

    // Base temporal donde se restaura el respaldo para verificarlo; se borra al terminar
    'base_verificacion' => env('RESPALDO_BASE_VERIFICACION', 'sistema_citas_verificacion'),

    // Segundos máximos que puede tardar mysqldump o la restauración
    'timeout_segundos' => (int) env('RESPALDO_TIMEOUT', 900),
];
