<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use DateTimeInterface;
use DateTimeZone;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FieldValue;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Throwable;

class EventStatusController extends Controller
{
    /**
     * Publicar o despublicar un evento.
     */
    public function update(
        Request $request,
        string $id,
        FirestoreClient $firestore,
        AuditLogger $auditLogger
    ): JsonResponse {
        $uid = $request->attributes->get('firebase_uid');
        $role = $request->attributes->get('firebase_role');

        // Verificar la identidad del usuario.
        if (!is_string($uid) || $uid === '') {
            return response()->json([
                'message' => 'No fue posible verificar la identidad.',
            ], 401);
        }

        // Permitir únicamente vendedores y administradores.
        if (!in_array($role, ['seller', 'admin'], true)) {
            return response()->json([
                'message' => 'No tienes permisos para gestionar eventos.',
            ], 403);
        }

        // Validar el identificador del evento.
        if (!preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $id)) {
            return response()->json([
                'message' => 'El identificador del evento no es válido.',
            ], 422);
        }

        // Impedir que se modifiquen otros campos.
        if (array_diff(array_keys($request->all()), ['status'])) {
            return response()->json([
                'message' => 'Se enviaron campos no autorizados.',
            ], 422);
        }

        // Validar el estado solicitado.
        $validator = Validator::make($request->all(), [
            'status' => [
                'required',
                'string',
                'in:published,unpublished,cancelled',
            ],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'El estado solicitado no es válido.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $newStatus = $validator->validated()['status'];

        try {
            $document = $firestore
                ->collection('events')
                ->document($id);

            // Leer y modificar el evento dentro de la transacción.
            $result = \App\Services\FirestoreProtectedTransactionRunner::run($firestore,
                function (Transaction $transaction) use (
                    $firestore,
                    $document,
                    $uid,
                    $role,
                    $newStatus,
                    $auditLogger
                ): array {
                    $snapshot = $transaction->snapshot($document);

                    if (!$snapshot->exists()) {
                        return [
                            'code' => 404,
                            'message' => 'El evento no existe.',
                        ];
                    }

                    $event = $snapshot->data();

                    if (!is_array($event)) {
                        throw new RuntimeException(
                            'No fue posible leer los datos del evento.'
                        );
                    }

                    // Un vendedor solo puede gestionar sus eventos.
                    if (
                        $role === 'seller' &&
                        ($event['sellerId'] ?? null) !== $uid
                    ) {
                        throw new AuthorizationException(
                            'No tienes permisos sobre este evento.'
                        );
                    }

                    $currentStatus = $event['status'] ?? null;

                    if ($currentStatus === $newStatus) {
                        return [
                            'code' => 409,
                            'message' => 'El evento ya tiene ese estado.',
                        ];
                    }

                    // Publicar desde borrador o despublicado.
                    $canPublish = $newStatus === 'published'
                        && in_array(
                            $currentStatus,
                            ['draft', 'unpublished'],
                            true
                        );

                    // Despublicar únicamente eventos publicados.
                    $canUnpublish = $newStatus === 'unpublished'
                        && $currentStatus === 'published';

                    // La cancelacion definitiva es administrativa.
                    if ($newStatus === 'cancelled' && $role !== 'admin') {
                        return [
                            'code' => 403,
                            'message' => 'Solo un administrador puede cancelar eventos.',
                        ];
                    }

                    $canCancel = $newStatus === 'cancelled'
                        && $currentStatus === 'published'
                        && $role === 'admin';

                    if (!$canPublish && !$canUnpublish && !$canCancel) {
                        return [
                            'code' => 422,
                            'message' => 'No se permite este cambio de estado.',
                        ];
                    }

                    // Comprobar fechas y zona horaria al publicar.
                    if (
                        $newStatus === 'published' &&
                        !$this->hasValidDates($event)
                    ) {
                        return [
                            'code' => 422,
                            'message' =>
                                'El evento necesita fechas de inicio y ' .
                                'finalización válidas para publicarse.',
                        ];
                    }

                    // Validar información e inventario al publicar.
                    // BLUEPASS_COMMERCIAL_PUBLICATION_INTEGRATED

                    $commercialPrepared = null;

                    $commercialNow = new \DateTimeImmutable();

                    $commercialCoordinator = app(
                        \App\Services\EventCommercialPublicationCoordinator::class
                    );

                    if ($newStatus === 'published') {
                        $publication = app(
                            \App\Services\EventPublicationValidator::class
                        )->validate(
                            $transaction,
                            $document,
                            $event
                        );

                        if (!$publication['valid']) {
                            if (
                                isset(
                                    $publication['errors']['accessInventory']
                                )
                            ) {
                                // BLUEPASS_PUBLICATION_ENVIRONMENT_GUARD

                                if (
                                    !\App\Services\CommercialSeatMapEnvironment::publicationEnabled(
                                        $firestore
                                    )
                                ) {
                                    return [
                                        'code' => 409,
                                        'message' =>
                                            'La publicacion comercial no esta habilitada en este entorno.',
                                    ];
                                }

                                try {
                                    $commercialPrepared =
                                        $commercialCoordinator->prepare(
                                            $transaction,
                                            $document,
                                            $event,
                                            $newStatus,
                                            $commercialNow
                                        );

                                } catch (\DomainException $exception) {
                                    return [
                                        'code' => 409,
                                        'message' =>
                                            'El inventario comercial no cumple los requisitos de publicacion.',
                                    ];
                                }

                                if ($commercialPrepared === null) {
                                    return [
                                        'code' => 409,
                                        'message' =>
                                            'La publicacion comercial no esta habilitada.',
                                    ];
                                }

                            } else {
                                return [
                                    'code' => 422,
                                    'message' =>
                                        'El evento no cumple los requisitos de publicacion.',
                                    'errors' => $publication['errors'],
                                ];
                            }
                        }

                    } else {
                        // Commercial suspension must remain possible
                        // even when new commercial publications are disabled.

                        $inventorySnapshot =
                            $transaction->snapshot(
                                $document
                                    ->collection('accessInventory')
                                    ->document('current')
                            );

                        if ($inventorySnapshot->exists()) {
                            try {
                                $commercialPrepared =
                                    $commercialCoordinator->prepare(
                                        $transaction,
                                        $document,
                                        $event,
                                        $newStatus,
                                        $commercialNow
                                    );

                            } catch (\DomainException $exception) {
                                return [
                                    'code' => 409,
                                    'message' =>
                                        'No se puede suspender el inventario mientras existan reservas pendientes o ventas que requieran conciliacion.',
                                ];
                            }
                        }
                    }

                    $auditData = $auditLogger->prepare(
                        $newStatus,
                        'events',
                        $document->id(),
                        $uid,
                        $role,
                        $commercialPrepared === null
                            ? ['status']
                            : (
                                $newStatus === 'published'
                                    ? [
                                        'status',
                                        'accessInventory',
                                        'ticketTypes',
                                        'seatMaps',
                                    ]
                                    : [
                                        'status',
                                        'accessInventory',
                                        'ticketTypes',
                                    ]
                            )
                    );

                    if ($auditData === null) {
                        throw new RuntimeException(
                            'No fue posible preparar la auditoría.'
                        );
                    }

                    $auditDocument = $firestore
                        ->collection('audit_logs')
                        ->newDocument();

                    $adminRecipients = [];

                    if (in_array($newStatus, ['published', 'cancelled'], true)) {
                        $adminRecipients =
                            \App\Services\AdminNotificationService::activeRecipients(
                                $firestore,
                                $transaction
                            );
                    }

                    // Modificar el estado del evento.
                    if ($commercialPrepared !== null) {
                        $commercialCoordinator->apply(
                            $transaction,
                            $commercialPrepared,
                            $commercialNow
                        );
                    }

                    $transaction->update($document, [
                        [
                            'path' => 'status',
                            'value' => $newStatus,
                        ],
                        [
                            'path' => 'updatedAt',
                            'value' => FieldValue::serverTimestamp(),
                        ],
                    ]);

                    // Guardar la auditoría en la misma transacción.
                    $transaction->create(
                        $auditDocument,
                        $auditData
                    );

                    \App\Services\SellerNotificationService::eventStatusChanged(
                        $firestore,
                        $transaction,
                        $auditDocument->id(),
                        $document->id(),
                        $event,
                        $newStatus
                    );

                    if (in_array($newStatus, ['published', 'cancelled'], true)) {
                        \App\Services\AdminNotificationService::notifyRecipients(
                            $firestore,
                            $transaction,
                            $adminRecipients,
                            $auditDocument->id(),
                            $newStatus === 'published'
                                ? 'event_published'
                                : 'event_cancelled',
                            ['eventId' => $document->id()],
                            new \Google\Cloud\Core\Timestamp(
                                new \DateTimeImmutable()
                            )
                        );
                    }

                    return [
                        'code' => 200,
                        'message' => $newStatus === 'published'
                            ? 'Evento publicado correctamente.'
                            : ($newStatus === 'cancelled' ? 'Evento cancelado correctamente.' : 'Evento despublicado correctamente.'),
                        'event' => [
                            'id' => $document->id(),
                            'status' => $newStatus,
                        ],
                    ];
                }
            );

            return response()->json(
                array_filter(
                    $result,
                    fn ($key) => $key !== 'code',
                    ARRAY_FILTER_USE_KEY
                ),
                $result['code']
            );

        } catch (AuthorizationException $e) {
            return response()->json([
                'message' => 'No tienes permisos sobre este evento.',
            ], 403);

        } catch (Throwable $e) {
            // Registrar únicamente información técnica necesaria.
            Log::error('Error al cambiar el estado del evento', [
                'eventId' => $id,
                'exception' => get_class($e),
            ]);

            return response()->json([
                'message' => 'No fue posible cambiar el estado del evento.',
            ], 500);
        }
    }

    /**
     * Comprobar las fechas y la zona horaria del evento.
     */
    private function hasValidDates(array $event): bool
    {
        $start = $event['date'] ?? null;
        $end = $event['endAt'] ?? null;
        $timezone = $event['timezone'] ?? null;

        // Exigir una zona horaria reconocida por PHP.
        if (
            !is_string($timezone) ||
            $timezone === '' ||
            !in_array(
                $timezone,
                DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC),
                true
            )
        ) {
            return false;
        }

        // Convertir las fechas almacenadas en Firestore.
        if ($start instanceof Timestamp) {
            $start = $start->get();
        }

        if ($end instanceof Timestamp) {
            $end = $end->get();
        }

        // No publicar eventos sin fechas reconocidas.
        if (
            !$start instanceof DateTimeInterface ||
            !$end instanceof DateTimeInterface
        ) {
            return false;
        }

        // La finalización debe ser posterior al inicio real.
        // Los distintos desfases UTC no afectan la comparación.
        return $end->getTimestamp() > $start->getTimestamp();
    }
}
