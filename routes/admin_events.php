<?php

use App\Http\Controllers\Api\AdminEventDirectoryController;
use App\Http\Controllers\Api\AdminEventTicketTypeController;
use App\Http\Controllers\Api\EventStaffReactivationController;
use App\Http\Controllers\Api\PrivateEventController;
use Illuminate\Support\Facades\Route;

// Consultas administrativas y reactivación de personal.
Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:admin',
])->group(function () {

    Route::get(
        '/admin/events',
        [AdminEventDirectoryController::class, 'index']
    );

    Route::get(
        '/admin/events/{id}',
        [PrivateEventController::class, 'adminShow']
    )->where('id', '[A-Za-z0-9_-]{1,128}');

    // Consulta administrativa de tipos de boletos.
    Route::get(
        '/admin/events/{id}/ticket-types',
        [AdminEventTicketTypeController::class, 'index']
    )->where('id', '[A-Za-z0-9_-]{1,128}');

    Route::get(
        '/admin/sellers/{sellerId}/events',
        [AdminEventDirectoryController::class, 'sellerEvents']
    );

    Route::patch(
        '/events/{id}/staff/{staffId}/reactivate',
        [EventStaffReactivationController::class, 'update']
    );
});

// Consultas privadas del vendedor autenticado.
Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:seller',
])->group(function () {

    Route::get(
        '/seller/events',
        [PrivateEventController::class, 'sellerIndex']
    );

    Route::get(
        '/seller/events/{id}',
        [PrivateEventController::class, 'sellerShow']
    )->where('id', '[A-Za-z0-9_-]{1,128}');
});