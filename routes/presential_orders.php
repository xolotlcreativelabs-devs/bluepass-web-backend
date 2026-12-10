<?php

use App\Http\Controllers\Api\PresentialOrderController;
use App\Http\Controllers\Api\PresentialPaymentController;
use Illuminate\Support\Facades\Route;

// Operaciones presenciales de vendedores.
Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:seller',
])->group(function () {
    Route::post(
        '/seller/events/{eventId}/presential-orders',
        [PresentialOrderController::class, 'store']
    );

    Route::get(
        '/seller/events/{eventId}/presential-settings',
        [PresentialPaymentController::class, 'settings']
    );

    Route::put(
        '/seller/events/{eventId}/presential-settings',
        [PresentialPaymentController::class, 'updateSettings']
    );

    Route::post(
        '/seller/events/{eventId}/presential-orders/{orderId}/confirm-payment',
        [PresentialPaymentController::class, 'confirm']
    );
});

// Control administrativo de permisos de cobro.
Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:admin',
])->group(function () {
    Route::patch(
        '/admin/sellers/{sellerId}/presential-permission',
        [PresentialPaymentController::class, 'updatePermission']
    );
});