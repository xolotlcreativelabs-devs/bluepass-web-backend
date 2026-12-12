<?php

use App\Http\Controllers\Api\AdminDashboardController;
use App\Http\Controllers\Api\SellerDashboardController;
use App\Http\Controllers\Api\SalesReportController;
use App\Http\Controllers\Api\InventoryReportController;
use App\Http\Controllers\Api\AccessReportController;
use App\Http\Controllers\Api\PanelSalesQueryController;
use Illuminate\Support\Facades\Route;

// Indicadores y reportes administrativos.
Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:admin',
])
    ->prefix('admin')
    ->group(function () {
        Route::get(
            '/dashboard',
            [AdminDashboardController::class, 'index']
        );

        Route::get(
            '/reports/orders',
            [SalesReportController::class, 'adminOrders']
        );

        Route::get(
            '/reports/payments',
            [SalesReportController::class, 'adminPayments']
        );

        Route::get(
            '/reports/inventory',
            [InventoryReportController::class, 'adminInventory']
        );

        Route::get(
            '/reports/access',
            [AccessReportController::class, 'adminAccess']
        );

        // HU-21: consultas comerciales administrativas.
        Route::get(
            '/reports/tickets',
            [PanelSalesQueryController::class, 'tickets']
        );

        Route::get(
            '/reports/tickets/{ticketId}',
            [PanelSalesQueryController::class, 'ticket']
        );

        Route::get(
            '/reports/orders/{orderId}',
            [PanelSalesQueryController::class, 'order']
        );

        Route::get(
            '/reports/orders/{orderId}/receipt',
            [PanelSalesQueryController::class, 'receipt']
        );
    });

// Indicadores y reportes propios del vendedor.
Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:seller',
])
    ->prefix('seller')
    ->group(function () {
        Route::get(
            '/dashboard',
            [SellerDashboardController::class, 'index']
        );

        Route::get(
            '/reports/orders',
            [SalesReportController::class, 'sellerOrders']
        );

        Route::get(
            '/reports/payments',
            [SalesReportController::class, 'sellerPayments']
        );

        Route::get(
            '/reports/inventory',
            [InventoryReportController::class, 'sellerInventory']
        );

        Route::get(
            '/reports/access',
            [AccessReportController::class, 'sellerAccess']
        );

        // HU-21: consultas de eventos propios.
        Route::get(
            '/reports/tickets',
            [PanelSalesQueryController::class, 'tickets']
        );

        Route::get(
            '/reports/tickets/{ticketId}',
            [PanelSalesQueryController::class, 'ticket']
        );

        Route::get(
            '/reports/orders/{orderId}',
            [PanelSalesQueryController::class, 'order']
        );

        Route::get(
            '/reports/orders/{orderId}/receipt',
            [PanelSalesQueryController::class, 'receipt']
        );
    });