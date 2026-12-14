<?php

use App\Http\Controllers\Api\AdminReviewController;
use App\Http\Controllers\Api\ReviewRestoreController;
use Illuminate\Support\Facades\Route;

Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:admin',
])->group(function () {

    // Directorio administrativo de resenas.
    Route::get(
        '/admin/reviews',
        [AdminReviewController::class, 'index']
    );

    // Detalle e historial de moderacion.
    Route::get(
        '/admin/events/{eventId}/reviews/{reviewId}',
        [AdminReviewController::class, 'show']
    );

    // Restaurar una resena oculta.
    Route::patch(
        '/admin/events/{eventId}/reviews/{reviewId}/restore',
        [ReviewRestoreController::class, 'restore']
    );
});