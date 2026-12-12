<?php

use App\Http\Controllers\Api\RefundController;
use Illuminate\Support\Facades\Route;

// Solicitudes y seguimiento del comprador.
Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:customer',
])->group(function () {

    Route::get(
        '/orders/{orderId}/refund-eligibility',
        [RefundController::class, 'eligibility']
    )->where(
        'orderId',
        '[A-Za-z0-9_-]{1,128}'
    );

    Route::post(
        '/orders/{orderId}/refunds',
        [RefundController::class, 'store']
    )->where(
        'orderId',
        '[A-Za-z0-9_-]{1,128}'
    );

    Route::get(
        '/refunds',
        [RefundController::class, 'index']
    );

    Route::get(
        '/refunds/{id}',
        [RefundController::class, 'show']
    )->where(
        'id',
        '[A-Za-z0-9_-]{1,128}'
    );
});

// Revision administrativa de devoluciones.
Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:admin',
])->group(function () {

    Route::get(
        '/admin/refunds',
        [RefundController::class, 'adminIndex']
    );

    Route::get(
        '/admin/refunds/{id}',
        [RefundController::class, 'adminShow']
    )->where(
        'id',
        '[A-Za-z0-9_-]{1,128}'
    );

    Route::patch(
        '/admin/refunds/{id}/status',
        [RefundController::class, 'updateStatus']
    )->where(
        'id',
        '[A-Za-z0-9_-]{1,128}'
    );
});