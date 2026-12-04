<?php

use App\Http\Controllers\Api\UserProfileController;
use Illuminate\Support\Facades\Route;

// Rutas exclusivas del perfil del vendedor.
Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:seller',
])->prefix('seller')->group(function () {
    Route::get(
        '/profile',
        [UserProfileController::class, 'show']
    );

    Route::patch(
        '/profile',
        [UserProfileController::class, 'update']
    );
});