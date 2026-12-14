<?php

use App\Http\Controllers\Api\AdminReviewController;
use Illuminate\Support\Facades\Route;

Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:admin',
])->group(function () {

    Route::get(
        '/admin/reviews',
        [AdminReviewController::class, 'index']
    );

    Route::get(
        '/admin/events/{eventId}/reviews/{reviewId}',
        [AdminReviewController::class, 'show']
    );
});