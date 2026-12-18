<?php

namespace App\Services;

use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;

class SellerNotificationService
{
    public static function eventStatusChanged(
        FirestoreClient $firestore,
        Transaction $transaction,
        string $operationId,
        string $eventId,
        array $event,
        string $status
    ): void {
        $sellerId = $event['sellerId'] ?? null;

        if (
            !is_string($sellerId) ||
            preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $sellerId) !== 1
        ) {
            return;
        }

        $name = $event['name'] ?? $eventId;

        if (!is_string($name) || trim($name) === '') {
            $name = $eventId;
        }

        $messages = match ($status) {
            'published' => [
                'Evento publicado',
                'Event published',
                "Tu evento «{$name}» se ha publicado correctamente.",
                "Your event \"{$name}\" was successfully published.",
            ],
            'unpublished' => [
                'Evento despublicado',
                'Event unpublished',
                "Tu evento «{$name}» ya no está publicado.",
                "Your event \"{$name}\" is no longer published.",
            ],
            'cancelled' => [
                'Evento cancelado',
                'Event cancelled',
                "Administración ha cancelado tu evento «{$name}».",
                "Administration has cancelled your event \"{$name}\".",
            ],
            default => null,
        };

        if ($messages === null) {
            return;
        }

        $type = 'event_' . $status;

        $notificationId = hash(
            'sha256',
            $type . ':' . $operationId
        );

        $document = $firestore
            ->collection('seller_notifications')
            ->document($sellerId)
            ->collection('items')
            ->document($notificationId);

        $transaction->create($document, [
            'userId' => $sellerId,
            'type' => $type,
            'title' => $messages[0],
            'titleEn' => $messages[1],
            'message' => $messages[2],
            'messageEn' => $messages[3],
            'references' => ['eventId' => $eventId],
            'channel' => 'in_app',
            'status' => 'unread',
            'createdAt' => new Timestamp(new DateTimeImmutable()),
            'readAt' => null,
        ]);
    }

    public static function reviewPublished(
        FirestoreClient $firestore,
        Transaction $transaction,
        string $eventId,
        array $event,
        string $reviewId,
        int $rating,
        Timestamp $timestamp
    ): void {
        $sellerId = $event['sellerId'] ?? null;

        if (
            !is_string($sellerId) ||
            preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $sellerId) !== 1 ||
            $rating < 1 ||
            $rating > 5
        ) {
            return;
        }

        $name = $event['name'] ?? $eventId;

        if (!is_string($name) || trim($name) === '') {
            $name = $eventId;
        }

        $notificationId = hash(
            'sha256',
            'review_published:' . $eventId . ':' . $reviewId
        );

        $document = $firestore
            ->collection('seller_notifications')
            ->document($sellerId)
            ->collection('items')
            ->document($notificationId);

        $transaction->create($document, [
            'userId' => $sellerId,
            'type' => 'review_published',
            'title' => 'Nueva reseña',
            'titleEn' => 'New review',
            'message' => "Tu evento «{$name}» recibió una calificación de {$rating}/5.",
            'messageEn' => "Your event \"{$name}\" received a rating of {$rating}/5.",
            'references' => ['eventId' => $eventId],
            'channel' => 'in_app',
            'status' => 'unread',
            'createdAt' => $timestamp,
            'readAt' => null,
        ]);
    }


    public static function saleConfirmed(
        FirestoreClient $firestore,
        Transaction $transaction,
        string $orderId,
        string $eventId,
        array $event,
        array $order,
        int $quantity,
        Timestamp $timestamp
    ): void {
        $sellerId = $event['sellerId'] ?? null;

        if (
            !is_string($sellerId) ||
            preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $sellerId) !== 1 ||
            ($order['sellerId'] ?? null) !== $sellerId ||
            $quantity < 1
        ) {
            return;
        }

        $name = $event['name'] ?? $eventId;

        if (!is_string($name) || trim($name) === '') {
            $name = $eventId;
        }

        $notificationId = hash(
            'sha256',
            'sale_confirmed:' . $orderId
        );

        $document = $firestore
            ->collection('seller_notifications')
            ->document($sellerId)
            ->collection('items')
            ->document($notificationId);

        $transaction->create($document, [
            'userId' => $sellerId,
            'type' => 'sale_confirmed',
            'title' => 'Nueva venta confirmada',
            'titleEn' => 'New confirmed sale',
            'message' => "Se confirmaron {$quantity} boletos para «{$name}».",
            'messageEn' => "{$quantity} tickets were confirmed for \"{$name}\".",
            'references' => [
                'eventId' => $eventId,
                'orderId' => $orderId,
            ],
            'channel' => 'in_app',
            'status' => 'unread',
            'createdAt' => $timestamp,
            'readAt' => null,
        ]);
    }

}
