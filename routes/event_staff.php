<?php

use App\Http\Controllers\Api\EventStaffController;
use App\Http\Controllers\Api\EventStaffRevocationController;
use Illuminate\Support\Facades\Route;

// Consultar personal asignado a eventos.
Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:admin,seller',
])->group(function () {
    Route::get(
        '/events/{id}/staff',
        [EventStaffController::class, 'index']
    );
});

// Gestionar asignaciones de personal.
Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:admin',
])->group(function () {
    Route::post(
        '/events/{id}/staff',
        [EventStaffController::class, 'store']
    );

    Route::patch(
        '/events/{id}/staff/{staffId}/revoke',
        [EventStaffRevocationController::class, 'update']
    );
});

// Consultar eventos propios del personal de acceso.
Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:staff',
])->group(function () {
    Route::get(
        '/staff/events',
        [EventStaffController::class, 'myEvents']
    );
});