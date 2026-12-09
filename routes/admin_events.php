<?php

use App\Http\Controllers\Api\AdminEventDirectoryController;
use App\Http\Controllers\Api\EventStaffReactivationController;
use Illuminate\Support\Facades\Route;

// Consultas administrativas y reactivacion de personal.
Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:admin',
])->group(function () {

    Route::get(
        '/admin/events',
        [AdminEventDirectoryController::class, 'index']
    );

    Route::get(
        '/admin/sellers/{sellerId}/events',
        [AdminEventDirectoryController::class, 'sellerEvents']
    );

    Route::patch(
        '/events/{id}/staff/{staffId}/reactivate',
        [EventStaffReactivationController::class, 'update']
    );
});