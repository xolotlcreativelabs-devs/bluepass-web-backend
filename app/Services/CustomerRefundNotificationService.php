<?php

namespace App\Services;

use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use InvalidArgumentException;

class CustomerRefundNotificationService
{
    public const TYPES = [
        'refund_requested',
        'refund_approved',
        'refund_rejected',
    ];

    public static function create(
        FirestoreClient $firestore,
        Transaction $transaction,
        string $userId,
        string $orderId,
        string $refundId,
        string $status,
        Timestamp $timestamp
    ): void {
        foreach ([$userId, $orderId, $refundId] as $id) {
            if (preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $id) !== 1) {
                throw new InvalidArgumentException(
                    'Identificador de notificacion invalido.'
                );
            }
        }

        $type = 'refund_' . $status;

        $messages = match ($type) {
            'refund_requested' => [
                'Solicitud de reembolso recibida',
                'Tu solicitud fue registrada y esta pendiente de revision.',
            ],
            'refund_approved' => [
                'Solicitud de reembolso aprobada',
                'Tu solicitud fue aprobada. Esto no confirma que el dinero haya sido devuelto.',
            ],
            'refund_rejected' => [
                'Solicitud de reembolso rechazada',
                'Tu solicitud fue rechazada. Consulta el detalle de tu solicitud.',
            ],
            default => throw new InvalidArgumentException(
                'Estado de reembolso no permitido.'
            ),
        };

        $notificationId = hash(
            'sha256',
            $type . ':' . $refundId
        );

        $document = $firestore
            ->collection('notifications')
            ->document($notificationId);

        $transaction->create($document, [
            'userId' => $userId,
            'orderId' => $orderId,
            'refundId' => $refundId,
            'type' => $type,
            'title' => $messages[0],
            'message' => $messages[1],
            'status' => 'unread',
            'channel' => 'in_app',
            'ticketCount' => 0,
            'createdAt' => $timestamp,
            'readAt' => null,
        ]);
    }
}
