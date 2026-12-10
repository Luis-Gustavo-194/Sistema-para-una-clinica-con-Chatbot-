<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// HU19: respaldo diario y prueba de restauración semanal. En Windows, el Programador de tareas
// ejecuta `php artisan schedule:run` cada minuto (ver el manual del sistema).
Schedule::command('respaldo:generar')
    ->dailyAt('02:00')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/respaldos.log'));

Schedule::command('respaldo:verificar')
    ->weeklyOn(0, '03:00')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/respaldos.log'));
