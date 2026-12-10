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

        $safeActorId = $this->safeId($actorId);

        $safeActorRole =
            $safeActorId !== null &&
            in_array($actorRole, $allowedRoles, true)
                ? $actorRole
                : null;

        try {
            $firestore
                ->collection('audit_logs')
                ->newDocument()
                ->create([
                    'action' => $action,
                    'resourceType' => $resourceType,
                    'resourceId' => $this->safeId($resourceId),
                    'actorId' => $safeActorId,
                    'actorRole' => $safeActorRole,
                    'eventId' => $this->safeId($eventId),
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