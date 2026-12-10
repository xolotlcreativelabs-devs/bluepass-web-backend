<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// Comando de ejemplo de Laravel.
Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Revisar las reservas vencidas cada minuto.
Schedule::command('reservations:expire')
    ->everyMinute()
    ->withoutOverlapping();

// Procesar los correos de confirmacion pendientes.
Schedule::command(
    'bluepass:emails-process --limit=10 --execute'
)
    ->everyMinute()
    ->withoutOverlapping(10)
    ->when(
        fn (): bool =>
            config(
                'bluepass.purchase_emails_enabled',
                false
            ) === true &&
            config(
                'bluepass.purchase_email_automation_enabled',
                false
            ) === true
    );