<?php

use App\Http\Controllers\Api\TicketAccessController;
use App\Http\Controllers\Api\StaffScanHistoryController;
use Illuminate\Support\Facades\Route;

// Validacion y consulta de accesos por personal autorizado.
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

    Route::get(
        '/staff/events/{eventId}/scan-history',
        [StaffScanHistoryController::class, 'index']
    );
});