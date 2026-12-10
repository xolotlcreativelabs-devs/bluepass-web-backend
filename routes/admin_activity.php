<?php

use App\Http\Controllers\Api\AdminEventActivityController;
use Illuminate\Support\Facades\Route;

Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:admin',
])->group(function () {
    Route::get(
        '/admin/events/{eventId}/activity',
        [AdminEventActivityController::class, 'index']
    );
});