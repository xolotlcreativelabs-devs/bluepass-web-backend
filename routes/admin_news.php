<?php

use App\Http\Controllers\Api\AdminNewsController;
use App\Http\Controllers\Api\NewsCategoryController;
use Illuminate\Support\Facades\Route;

// Consultas administrativas de noticias.
Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:admin',
])->group(function () {

    // Directorio administrativo.
    Route::get(
        '/admin/news',
        [AdminNewsController::class, 'index']
    );

    // Categorias existentes de BluePass.
    Route::get(
        '/admin/news/categories',
        [NewsCategoryController::class, 'index']
    );

    // Detalle administrativo.
    Route::get(
        '/admin/news/{id}',
        [AdminNewsController::class, 'show']
    );

    // Portada administrativa.
    Route::get(
        '/admin/news/{id}/images/cover',
        [AdminNewsController::class, 'cover']
    );
});