<?php

use App\Http\Controllers\Api\SellerSeatMapController;
use Illuminate\Support\Facades\Route;

Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:seller',
])->group(function () {
    Route::get(
        '/seller/events/{eventId}/seat-map',
        [SellerSeatMapController::class, 'show']
    );

    Route::put(
        '/seller/events/{eventId}/seat-map',
        [SellerSeatMapController::class, 'save']
    );
});

Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:seller',
])->group(function () {

    $controller = \App\Http\Controllers\Api\SellerSeatMapTemplateController::class;

    Route::get(
        '/seller/seat-map-templates',
        [$controller, 'index']
    );

    Route::post(
        '/seller/seat-map-templates',
        [$controller, 'store']
    );

    Route::get(
        '/seller/seat-map-templates/{id}',
        [$controller, 'show']
    );

    Route::put(
        '/seller/seat-map-templates/{id}',
        [$controller, 'update']
    );

    Route::delete(
        '/seller/seat-map-templates/{id}',
        [$controller, 'destroy']
    );

    Route::post(
        '/seller/seat-map-templates/{id}/duplicate',
        [$controller, 'duplicate']
    );

    Route::post(
        '/seller/events/{eventId}/seat-map/from-template',
        [$controller, 'apply']
    );

});

/*
|--------------------------------------------------------------------------
| Configuracion comercial privada de croquis
|--------------------------------------------------------------------------
*/

\Illuminate\Support\Facades\Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:seller',
])->group(function (): void {
    \Illuminate\Support\Facades\Route::get(
        '/seller/events/{eventId}/access-configuration',
        [
            \App\Http\Controllers\Api\SellerSeatMapCommercialController::class,
            'show',
        ]
    );

    \Illuminate\Support\Facades\Route::put(
        '/seller/events/{eventId}/access-configuration',
        [
            \App\Http\Controllers\Api\SellerSeatMapCommercialController::class,
            'save',
        ]
    );
});

/*
|--------------------------------------------------------------------------
| Modalidad de acceso y distribucion del evento
|--------------------------------------------------------------------------
*/

\Illuminate\Support\Facades\Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:seller',
])->group(function (): void {

    \Illuminate\Support\Facades\Route::get(
        '/seller/events/{eventId}/access-setup',
        [
            \App\Http\Controllers\Api\SellerEventAccessSetupController::class,
            'show',
        ]
    );

    \Illuminate\Support\Facades\Route::put(
        '/seller/events/{eventId}/access-setup',
        [
            \App\Http\Controllers\Api\SellerEventAccessSetupController::class,
            'save',
        ]
    );
});

/*
|--------------------------------------------------------------------------
| Generacion de inventario comercial
|--------------------------------------------------------------------------
*/

\Illuminate\Support\Facades\Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:seller',
])->group(function (): void {

    \Illuminate\Support\Facades\Route::get(
        '/seller/events/{eventId}/access-inventory',
        [
            \App\Http\Controllers\Api\SellerSeatMapInventoryController::class,
            'show',
        ]
    );

    \Illuminate\Support\Facades\Route::post(
        '/seller/events/{eventId}/access-inventory',
        [
            \App\Http\Controllers\Api\SellerSeatMapInventoryController::class,
            'save',
        ]
    );
});

\Illuminate\Support\Facades\Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:seller',
])->post(
    '/seller/events/{eventId}/access-inventory/seats',
    [
        \App\Http\Controllers\Api\SellerSeatGenerationController::class,
        'generate',
    ]
);

\Illuminate\Support\Facades\Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:seller',
])->get(
    '/seller/events/{eventId}/access-inventory/sections/{elementId}/seats',
    [
        \App\Http\Controllers\Api\SellerSeatAvailabilityController::class,
        'show',
    ]
);


// BLUEPASS_COMMERCIAL_CUSTOMER_ROUTES

Route::middleware(
    'throttle:bluepass-api'
)->group(function (): void {
    $controller =
        \App\Http\Controllers\Api\CustomerSeatMapController::class;

    Route::get(
        '/events/{eventId}/access-map',
        [$controller, 'map']
    );

    Route::get(
        '/events/{eventId}/access-inventory',
        [$controller, 'inventory']
    );

    Route::get(
        '/events/{eventId}/access-inventory/sections/{elementId}/seats',
        [$controller, 'seats']
    );
});

Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:customer',
])->group(function (): void {
    $controller =
        \App\Http\Controllers\Api\CustomerSeatMapController::class;

    // BLUEPASS_COMMERCIAL_RESERVATION_READ_ROUTES

    $reservationController =
        \App\Http\Controllers\Api\CustomerSeatReservationController::class;

    Route::get(
        '/seat-reservations',
        [$reservationController, 'index']
    );

    Route::get(
        '/events/{eventId}/seat-reservations/by-idempotency-key',
        [$reservationController, 'byIdempotencyKey']
    );

    Route::get(
        '/events/{eventId}/seat-reservations/{reservationId}',
        [$reservationController, 'show']
    );

    Route::post(
        '/events/{eventId}/seat-reservations',
        [$controller, 'reserve']
    );

    Route::post(
        '/events/{eventId}/seat-orders',
        [$controller, 'order']
    );
});
