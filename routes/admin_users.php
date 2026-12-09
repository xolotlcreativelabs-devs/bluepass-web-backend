<?php

use App\Http\Controllers\Api\AdminUserController;
use App\Http\Controllers\Api\AdminUserDirectoryController;
use Illuminate\Support\Facades\Route;

// Gestion administrativa de usuarios y vendedores.
Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:admin',
])->prefix('admin')->group(function () {
    Route::get(
        '/users',
        [AdminUserDirectoryController::class, 'index']
    );

    Route::get(
        '/sellers',
        [AdminUserDirectoryController::class, 'sellers']
    );

    Route::get(
        '/users/{id}',
        [AdminUserController::class, 'show']
    );

    Route::patch(
        '/users/{id}/role',
        [AdminUserController::class, 'updateRole']
    );

    Route::patch(
        '/users/{id}/status',
        [AdminUserController::class, 'updateStatus']
    );
});