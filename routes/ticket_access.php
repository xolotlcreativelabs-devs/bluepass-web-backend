<?php

use App\Http\Controllers\Api\TicketAccessController;
use Illuminate\Support\Facades\Route;

// Validacion de entradas por personal autorizado.
Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:staff',
])->group(function () {
    Route::post(
        '/staff/events/{eventId}/validate-qr',
        [TicketAccessController::class, 'validateQr']
    );

    Route::get(
        '/staff/events/{eventId}/access-counts',
        [TicketAccessController::class, 'counts']
    );
});