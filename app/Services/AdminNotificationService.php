<?php

namespace App\Services;

use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use InvalidArgumentException;

class AdminNotificationService
{
    public static function create(
        FirestoreClient $firestore,
        Transaction $transaction,
        string $adminId,
        string $operationId,
        string $type,
        array $references,
        Timestamp $timestamp
    ): void {
        if (
            !self::validId($adminId) ||
            !self::validId($operationId)
        ) {
            throw new InvalidArgumentException(
                'Identificadores de notificacion invalidos.'
            );
        }

        $messages = match ($type) {
            'support_requested' => [
                'Nueva solicitud de soporte',
                'New support request',
                'Hay una nueva solicitud de soporte pendiente de revision.',
                'A new support request is awaiting review.',
            ],
            'refund_requested' => [
                'Nueva solicitud de reembolso',
                'New refund request',
                'Hay una solicitud de reembolso pendiente de revision.',
                'A refund request is awaiting review.',
            ],
            'sale_confirmed' => [
                'Nueva venta confirmada',
                'New confirmed sale',
                'Se ha confirmado una nueva venta en BluePass.',
                'A new BluePass sale has been confirmed.',
            ],
            'event_published' => [
                'Evento publicado',
                'Event published',
                'Se ha publicado un evento en BluePass.',
                'A BluePass event has been published.',
            ],
            'event_cancelled' => [
                'Evento cancelado',
                'Event cancelled',
                'Se ha cancelado un evento en BluePass.',
                'A BluePass event has been cancelled.',
            ],
            default => throw new InvalidArgumentException(
                'Tipo de notificacion no permitido.'
            ),
        };

        $allowedReferences = [
            'eventId',
            'orderId',
            'refundId',
            'supportRequestId',
        ];

        $safeReferences = [];

        foreach ($references as $key => $value) {
            if (
                !in_array($key, $allowedReferences, true) ||
                !self::validId($value)
            ) {
                throw new InvalidArgumentException(
                    'Referencia de notificacion invalida.'
                );
            }

            $safeReferences[$key] = $value;
        }

        $notificationId = hash(
            'sha256',
            $type . ':' . $operationId
        );

        $document = $firestore
            ->collection('admin_notifications')
            ->document($adminId)
            ->collection('items')
            ->document($notificationId);

        $transaction->create($document, [
            'userId' => $adminId,
            'type' => $type,
            'title' => $messages[0],
            'titleEn' => $messages[1],
            'message' => $messages[2],
            'messageEn' => $messages[3],
            'references' => $safeReferences,
            'channel' => 'in_app',
            'status' => 'unread',
            'createdAt' => $timestamp,
            'readAt' => null,
        ]);
    }

    public static function activeRecipients(
        FirestoreClient $firestore,
        Transaction $transaction
    ): array {
        $query = $firestore
            ->collection('users')
            ->where('role', '=', 'admin')
            ->where('status', '=', 'active');

        $recipients = [];

        foreach ($transaction->runQuery($query) as $document) {
            if (!$document->exists()) {
                continue;
            }

            $uid = $document->id();
            $data = $document->data();

            if (
                self::validId($uid) &&
                ($data['authSubject'] ?? null) === $uid &&
                ($data['role'] ?? null) === 'admin' &&
                ($data['status'] ?? null) === 'active'
            ) {
                $recipients[] = $uid;
            }
        }

        return array_values(array_unique($recipients));
    }

    public static function notifyRecipients(
        FirestoreClient $firestore,
        Transaction $transaction,
        array $recipients,
        string $operationId,
        string $type,
        array $references,
        Timestamp $timestamp
    ): void {
        foreach (array_unique($recipients) as $adminId) {
            self::create(
                $firestore,
                $transaction,
                $adminId,
                $operationId,
                $type,
                $references,
                $timestamp
            );
        }
    }

    private static function validId(mixed $value): bool
    {
        return is_string($value) &&
            preg_match(
                '/^[A-Za-z0-9_-]{1,128}$/D',
                $value
            ) === 1;
    }
}
