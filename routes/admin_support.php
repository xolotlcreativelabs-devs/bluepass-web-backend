<?php

use App\Http\Controllers\Api\AdminSupportActionController;
use Illuminate\Support\Facades\Route;

// Rutas exclusivas para la atencion de incidencias.
Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:admin',
])->group(function () {
    Route::post(
        '/admin/support/requests/{id}/actions',
        [AdminSupportActionController::class, 'store']
    );

    Route::get(
        '/admin/support/requests/{id}/actions',
        [AdminSupportActionController::class, 'index']
    );
});