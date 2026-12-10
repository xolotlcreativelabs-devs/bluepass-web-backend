<?php

namespace App\Services;

use Google\Cloud\Firestore\FieldValue;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Support\Facades\Log;
use Throwable;

class AuditErrorService
{
    public function record(
        FirestoreClient $firestore,
        string $action,
        string $resourceType,
        ?string $resourceId,
        ?string $actorId,
        ?string $actorRole,
        Throwable $exception,
        ?string $eventId = null
    ): bool {
        $allowedActions = [
            'account_registration',
            'account_deletion',
            'event_management',
            'news_management',
            'review_moderation',
            'payment_processing',
            'refund_processing',
            'qr_validation',
            'access_counts',
            'support_management',
            'audit_query',
        ];

        $allowedResources = [
            'users',
            'events',
            'news',
            'reviews',
            'payments',
            'orders',
            'refunds',
            'tickets',
            'support_requests',
            'audit_logs',
        ];

        if (
            !in_array($action, $allowedActions, true) ||
            !in_array($resourceType, $allowedResources, true)
        ) {
            return false;
        }

        $allowedRoles = [
            'customer',
            'seller',
            'staff',
            'admin',
            'system',
        ];

        $safeActorId = null;
        $safeActorRole = null;

        // Conservar solamente actores autenticados por el backend.
        if (
            $this->safeId($actorId) !== null &&
            in_array($actorRole, $allowedRoles, true)
        ) {
            $safeActorId = $actorId;
            $safeActorRole = $actorRole;
        }

        // Nunca guardar identificadores de recursos no verificados.
        $safeEventId = $this->verifiedDocumentId(
            $firestore,
            'events',
            $eventId
        );

        $safeResourceId = null;

        if ($resourceType === 'events') {
            $safeResourceId = $this->verifiedDocumentId(
                $firestore,
                'events',
                $resourceId
            );

            if (
                $safeEventId !== null &&
                $safeResourceId !== $safeEventId
            ) {
                $safeResourceId = null;
                $safeEventId = null;
            }
        } elseif ($resourceType === 'reviews') {
            $safeResourceId = $this->verifiedReviewId(
                $firestore,
                $safeEventId,
                $resourceId
            );
        } elseif ($resourceType === 'users') {
            // Los errores del ciclo de vida de una cuenta pueden
            // ocurrir antes de crear o despues de eliminar el perfil.
            if (
                in_array(
                    $action,
                    [
                        'account_registration',
                        'account_deletion',
                    ],
                    true
                ) &&
                $safeActorId !== null &&
                $resourceId === $safeActorId
            ) {
                $safeResourceId = $safeActorId;
            } else {
                $safeResourceId = $this->verifiedDocumentId(
                    $firestore,
                    'users',
                    $resourceId
                );
            }
        } elseif (
            in_array(
                $resourceType,
                [
                    'orders',
                    'payments',
                    'refunds',
                    'tickets',
                ],
                true
            )
        ) {
            // Si se proporciono un evento, debe ser verificable
            // antes de conservar recursos asociados.
            if ($eventId !== null && $safeEventId === null) {
                $safeResourceId = null;
            } else {
                $safeResourceId = $this->verifiedDocumentId(
                    $firestore,
                    $resourceType,
                    $resourceId,
                    $safeEventId
                );
            }
        } else {
            $safeResourceId = $this->verifiedDocumentId(
                $firestore,
                $resourceType,
                $resourceId
            );
        }

        // El registro debe conservarse incluso si el recurso
        // no existe o Firestore no permite verificarlo.
        try {
            $firestore
                ->collection('audit_logs')
                ->newDocument()
                ->create([
                    'action' => $action,
                    'resourceType' => $resourceType,
                    'resourceId' => $safeResourceId,
                    'actorId' => $safeActorId,
                    'actorRole' => $safeActorRole,
                    'eventId' => $safeEventId,
                    'result' => 'error',
                    'errorType' => get_class($exception),
                    'changedFields' => [],
                    'schemaVersion' => 1,
                    'createdAt' => FieldValue::serverTimestamp(),
                ]);

            return true;
        } catch (Throwable $failure) {
            Log::warning(
                'No fue posible registrar el error de auditoria',
                [
                    'exception' => get_class($failure),
                ]
            );

            return false;
        }
    }

    private function verifiedDocumentId(
        FirestoreClient $firestore,
        string $collection,
        ?string $id,
        ?string $eventId = null
    ): ?string {
        $id = $this->safeId($id);

        if ($id === null) {
            return null;
        }

        try {
            $snapshot = $firestore
                ->collection($collection)
                ->document($id)
                ->snapshot();

            if (!$snapshot->exists()) {
                return null;
            }

            if (
                $eventId !== null &&
                ($snapshot->data()['eventId'] ?? null) !== $eventId
            ) {
                return null;
            }

            return $this->safeId($snapshot->id());
        } catch (Throwable) {
            // No incluir identificadores, mensajes ni datos
            // internos de la excepcion en los registros.
            return null;
        }
    }

    private function verifiedReviewId(
        FirestoreClient $firestore,
        ?string $eventId,
        ?string $reviewId
    ): ?string {
        $reviewId = $this->safeId($reviewId);

        if ($eventId === null || $reviewId === null) {
            return null;
        }

        try {
            $snapshot = $firestore
                ->collection('events')
                ->document($eventId)
                ->collection('reviews')
                ->document($reviewId)
                ->snapshot();

            if (!$snapshot->exists()) {
                return null;
            }

            return $this->safeId($snapshot->id());
        } catch (Throwable) {
            return null;
        }
    }

    private function safeId(?string $value): ?string
    {
        if (
            $value === null ||
            preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $value
            ) !== 1
        ) {
            return null;
        }

        return $value;
    }
}
