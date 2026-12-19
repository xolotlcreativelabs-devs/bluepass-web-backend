<?php

use App\Http\Controllers\Api\AdminSupportRequestController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DeleteAccountController;
use App\Http\Controllers\Api\EventAvailabilityController;
use App\Http\Controllers\Api\EventCatalogController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\EventImageController;
use App\Http\Controllers\Api\EventStatusController;
use App\Http\Controllers\Api\EventTicketManagementController;
use App\Http\Controllers\Api\EventTicketTypeController;
use App\Http\Controllers\Api\FavoriteController;
use App\Http\Controllers\Api\HelpController;
use App\Http\Controllers\Api\NewsController;
use App\Http\Controllers\Api\NewsImageController;
use App\Http\Controllers\Api\NewsStatusController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\OrderQueryController;
use App\Http\Controllers\Api\OrderReceiptController;
use App\Http\Controllers\Api\PasswordResetController;
use App\Http\Controllers\Api\PastEventController;
use App\Http\Controllers\Api\PublicEventImageController;
use App\Http\Controllers\Api\PurchaseNotificationController;
use App\Http\Controllers\Api\RegisterCustomerController;
use App\Http\Controllers\Api\ReviewController;
use App\Http\Controllers\Api\ReviewModerationController;
use App\Http\Controllers\Api\SellerReviewController;
use App\Http\Controllers\Api\SupportRequestController;
use App\Http\Controllers\Api\TicketPrintController;
use App\Http\Controllers\Api\TicketQueryController;
use App\Http\Controllers\Api\TicketReservationController;
use App\Http\Controllers\Api\TicketReservationReleaseController;
use App\Http\Controllers\Api\UserProfileController;
use Illuminate\Support\Facades\Route;

// Rutas de autenticacion.
Route::middleware('throttle:bluepass-auth')->group(function () {
    Route::post(
        '/auth/register/seller',
        [\App\Http\Controllers\Api\RegisterSellerController::class, 'store']
    );

    Route::post(
        '/auth/register',
        [RegisterCustomerController::class, 'store']
    );

    Route::post(
        '/auth/session',
        [AuthController::class, 'session']
    );

    Route::post(
        '/auth/logout',
        [AuthController::class, 'logout']
    );

    Route::post(
        '/auth/password-reset',
        [PasswordResetController::class, 'store']
    );
});

// Rutas protegidas del usuario autenticado.
Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth',
])->group(function () {
    Route::get(
        '/users/me',
        [UserProfileController::class, 'show']
    );

    Route::patch(
        '/users/me',
        [UserProfileController::class, 'update']
    );

    Route::delete(
        '/users/me',
        [DeleteAccountController::class, 'destroy']
    );

    Route::get(
        '/users/me/favorites',
        [FavoriteController::class, 'index']
    );

    Route::post(
        '/users/me/favorites/{eventId}',
        [FavoriteController::class, 'store']
    );

    Route::delete(
        '/users/me/favorites/{eventId}',
        [FavoriteController::class, 'destroy']
    );
});

// Rutas publicas del catalogo y eventos pasados.
Route::middleware('throttle:bluepass-api')->group(function () {
    Route::get(
        '/events',
        [EventCatalogController::class, 'index']
    );

    Route::get(
        '/events/past',
        [PastEventController::class, 'index']
    );

    Route::get(
        '/events/past/{id}',
        [PastEventController::class, 'show']
    );

    Route::get(
        '/events/{id}/reviews',
        [PastEventController::class, 'reviews']
    );

    Route::get(
        '/events/{id}',
        [EventCatalogController::class, 'show']
    );

    Route::get(
        '/events/{id}/ticket-types',
        [EventTicketTypeController::class, 'index']
    );

    Route::get(
        '/events/{id}/availability',
        [EventAvailabilityController::class, 'index']
    );

    // Consultar portada y galeria de eventos publicos.
    Route::get(
        '/events/{id}/public-images',
        [PublicEventImageController::class, 'index']
    );

    // Descargar una imagen de un evento publico.
    Route::get(
        '/events/{id}/public-images/{imageId}',
        [PublicEventImageController::class, 'show']
    );
});

// Rutas protegidas de administracion de eventos.
Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:seller,admin',
])->group(function () {
    Route::post(
        '/events',
        [EventController::class, 'store']
    );

    Route::patch(
        '/events/{id}',
        [EventController::class, 'update']
    );

    Route::patch(
        '/events/{id}/status',
        [EventStatusController::class, 'update']
    );

    Route::post(
        '/events/{id}/ticket-types',
        [EventTicketManagementController::class, 'store']
    );

    Route::get(
        '/events/{id}/images',
        [EventImageController::class, 'index']
    );

    Route::post(
        '/events/{id}/images/cover',
        [EventImageController::class, 'uploadCover']
    );

    Route::post(
        '/events/{id}/images/gallery',
        [EventImageController::class, 'uploadGallery']
    );

    Route::get(
        '/events/{id}/images/{imageId}',
        [EventImageController::class, 'show']
    );

    Route::delete(
        '/events/{id}/images/{imageId}',
        [EventImageController::class, 'destroy']
    );
});

// Rutas exclusivas de vendedores.
Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:seller',
])->group(function () {
    Route::get(
        '/seller/events/{eventId}/reviews',
        [SellerReviewController::class, 'index']
    );
});

// Rutas protegidas de compradores.
Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:customer',
])->group(function () {
    Route::post(
        '/events/{eventId}/reservations',
        [TicketReservationController::class, 'store']
    );

    Route::delete(
        '/events/{eventId}/reservations/{reservationId}',
        [TicketReservationReleaseController::class, 'destroy']
    );

    Route::post(
        '/events/{eventId}/orders',
        [OrderController::class, 'store']
    );

    Route::get(
        '/orders',
        [OrderQueryController::class, 'index']
    );

    Route::get(
        '/orders/{orderId}',
        [OrderQueryController::class, 'show']
    );

    Route::get(
        '/orders/{orderId}/receipt',
        [OrderReceiptController::class, 'show']
    );

    Route::get(
        '/tickets',
        [TicketQueryController::class, 'index']
    );

    Route::get(
        '/tickets/{ticketId}',
        [TicketQueryController::class, 'show']
    );

    Route::get(
        '/tickets/{ticketId}/qr',
        [TicketQueryController::class, 'qr']
    );

    Route::get(
        '/tickets/{ticketId}/print',
        [TicketPrintController::class, 'show']
    );

    // Consultar la elegibilidad del comprador para resenar.
    Route::get(
        '/events/{id}/reviews/eligibility',
        [ReviewController::class, 'eligibility']
    );

    // Consultar la resena propia del comprador.
    Route::get(
        '/events/{id}/reviews/me',
        [ReviewController::class, 'me']
    );

    // Publicar una resena despues del evento.
    Route::post(
        '/events/{id}/reviews',
        [ReviewController::class, 'store']
    );

    // Editar la resena del comprador autenticado.
    Route::patch(
        '/events/{id}/reviews/me',
        [ReviewController::class, 'update']
    );

    Route::get(
        '/users/me/notifications',
        [PurchaseNotificationController::class, 'index']
    );

    Route::patch(
        '/users/me/notifications/{notificationId}/read',
        [PurchaseNotificationController::class, 'markRead']
    );

    // Registrar una solicitud de soporte.
    Route::post(
        '/support/requests',
        [SupportRequestController::class, 'store']
    );
});

// Rutas publicas de noticias.
Route::middleware('throttle:bluepass-api')->group(function () {
    Route::get(
        '/news',
        [NewsController::class, 'index']
    );

    // Consultar la portada de una noticia publicada.
    Route::get(
        '/news/{id}/images/cover',
        [NewsImageController::class, 'show']
    );

    Route::get(
        '/news/{id}',
        [NewsController::class, 'show']
    );
});

// Ruta publica del centro de ayuda.
Route::middleware('throttle:bluepass-api')->group(function () {
    Route::get(
        '/help',
        [HelpController::class, 'index']
    );
});

// Rutas exclusivas del administrador.
Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:admin',
])->group(function () {
    // Ocultar una resena y registrar la auditoria.
    Route::patch(
        '/admin/events/{eventId}/reviews/{reviewId}/hide',
        [ReviewModerationController::class, 'hide']
    );

    // Consultar las solicitudes de soporte.
    Route::get(
        '/admin/support/requests',
        [AdminSupportRequestController::class, 'index']
    );

    // Consultar el detalle de una solicitud de soporte.
    Route::get(
        '/admin/support/requests/{id}',
        [AdminSupportRequestController::class, 'show']
    );

    // Subir o reemplazar la portada de una noticia.
    Route::post(
        '/news/{id}/images/cover',
        [NewsImageController::class, 'uploadCover']
    );

    // Crear una noticia.
    Route::post(
        '/news',
        [NewsController::class, 'store']
    );

    // Editar una noticia.
    Route::patch(
        '/news/{id}',
        [NewsController::class, 'update']
    );

    // Publicar o despublicar una noticia.
    Route::patch(
        '/news/{id}/status',
        [NewsStatusController::class, 'update']
    );
});
// Gestion administrativa de usuarios.
require __DIR__ . '/admin_users.php';

// Perfil exclusivo del vendedor.
require __DIR__ . '/seller_profile.php';

// Personal de acceso a eventos.
require __DIR__ . '/event_staff.php';

// Indicadores y reportes.
require __DIR__ . '/reports.php';

 // Perfil público del vendedor y equipo autorizado.
require __DIR__ . '/seller_directory.php';

// Pedidos presenciales.
require __DIR__ . '/presential_orders.php';

// Validacion QR y conteos de acceso.
require __DIR__ . '/ticket_access.php';

// Directorio administrativo de eventos y reactivacion de personal.
require __DIR__ . '/admin_events.php';


// Directorio administrativo de noticias.
require __DIR__ . '/admin_news.php';

// Atencion administrativa de incidencias.
require __DIR__ . '/admin_support.php';

require __DIR__ . '/admin_activity.php';

// Solicitudes y revision administrativa de devoluciones.
require __DIR__ . '/refunds.php';

// Consultas administrativas de resenas.
require __DIR__ . '/admin_reviews.php';

// Gestion de croquis de eventos.
require __DIR__ . '/seat_maps.php';


// Notificaciones privadas de vendedores.
Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:seller',
])->group(function () {
    Route::get(
        '/seller/notifications',
        [\App\Http\Controllers\Api\SellerNotificationController::class, 'index']
    );

    Route::patch(
        '/seller/notifications/{notificationId}/read',
        [\App\Http\Controllers\Api\SellerNotificationController::class, 'markRead']
    );
});


// Gestion de asignaciones por el propietario del evento.
Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:seller',
])->group(function () {
    Route::post(
        '/seller/events/{id}/staff',
        [\App\Http\Controllers\Api\SellerEventStaffController::class, 'store']
    );

    Route::patch(
        '/seller/events/{id}/staff/{staffId}/revoke',
        [\App\Http\Controllers\Api\SellerEventStaffController::class, 'revoke']
    );

    Route::patch(
        '/seller/events/{id}/staff/{staffId}/reactivate',
        [\App\Http\Controllers\Api\SellerEventStaffController::class, 'reactivate']
    );
});

/*
|--------------------------------------------------------------------------
| Notificaciones de administradores
|--------------------------------------------------------------------------
*/

Route::middleware(['throttle:bluepass-api', 'firebase.auth:admin'])
    ->prefix('admin')
    ->group(function (): void {
        Route::get(
            '/notifications',
            [\App\Http\Controllers\Api\AdminNotificationController::class, 'index']
        );

        Route::patch(
            '/notifications/{notificationId}/read',
            [\App\Http\Controllers\Api\AdminNotificationController::class, 'markRead']
        );
    });


// Invitaciones administrativas.
Route::middleware([
    'throttle:bluepass-api',
    'firebase.auth:admin',
])->prefix('admin/invitations')->group(function () {
    Route::get(
        '/',
        [\App\Http\Controllers\Api\AdminInvitationController::class, 'index']
    );

    Route::post(
        '/',
        [\App\Http\Controllers\Api\AdminInvitationController::class, 'store']
    );

    Route::delete(
        '/{id}',
        [\App\Http\Controllers\Api\AdminInvitationController::class, 'destroy']
    )->where('id', '[a-f0-9]{64}');
});

Route::middleware('throttle:bluepass-api')
    ->prefix('auth/admin-invitations')
    ->group(function () {
        Route::post(
            '/validate',
            [\App\Http\Controllers\Api\AdminInvitationController::class, 'validateInvitation']
        );

        Route::post(
            '/accept',
            [\App\Http\Controllers\Api\AdminInvitationController::class, 'accept']
        );
    });
