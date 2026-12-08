<?php

use App\Http\Controllers\Api\PublicSellerProfileController;
use App\Http\Controllers\Api\SellerStaffController;
use Illuminate\Support\Facades\Route;

// Consultar el perfil público de un vendedor.
Route::middleware('throttle:bluepass-api')
    ->group(function () {
        Route::get(
            '/sellers/{sellerId}',
            [PublicSellerProfileController::class, 'show']
        );
    });

// Consultar el equipo autorizado del vendedor autenticado.
Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:seller',
])->group(function () {
    Route::get(
        '/seller/staff',
        [SellerStaffController::class, 'index']
    );
});