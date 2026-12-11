<?php

use App\Http\Controllers\Api\AdminEventDirectoryController;
use App\Http\Controllers\Api\AdminEventTicketTypeController;
use App\Http\Controllers\Api\EventStaffReactivationController;
use App\Http\Controllers\Api\PrivateEventController;
use App\Http\Controllers\Api\SellerEventTicketTypeController;
use App\Http\Controllers\Api\SellerTicketTypeUpdateController;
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

// Consultas privadas y configuración comercial del vendedor.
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

    // Consultar tipos activos e inactivos de eventos propios.
    Route::get(
        '/seller/events/{id}/ticket-types',
        [SellerEventTicketTypeController::class, 'index']
    )->where('id', '[A-Za-z0-9_-]{1,128}');

    // Actualizar la configuración comercial de un tipo de boleto.
    Route::patch(
        '/events/{id}/ticket-types/{ticketTypeId}',
        [SellerTicketTypeUpdateController::class, 'update']
    )->where([
        'id' => '[A-Za-z0-9_-]{1,128}',
        'ticketTypeId' => '[A-Za-z0-9_-]{1,128}',
    ]);
});