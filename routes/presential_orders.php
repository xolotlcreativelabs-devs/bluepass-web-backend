<?php

use App\Http\Controllers\Api\PresentialOrderController;
use Illuminate\Support\Facades\Route;

// Registro de pedidos presenciales por vendedores.
Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:seller',
])->group(function () {
    Route::post(
        '/seller/events/{eventId}/presential-orders',
        [PresentialOrderController::class, 'store']
    );
});