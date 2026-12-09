<?php

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;

class ReviewEligibilityService
{
    private const SCAN_LIMIT = 500;

    /**
     * Validar un identificador de Firestore.
     */
    public function validId(mixed $value): bool
    {
        return is_string($value) &&
            preg_match(
                '/^[A-Za-z0-9_-]{1,128}$/D',
                $value
            ) === 1;
    }

    /**
     * Comprobar que el evento sea publico.
     */
    public function isPublic(mixed $event): bool
    {
        return is_array($event) &&
            ($event['status'] ?? null) === 'published' &&
            ($event['visibility'] ?? 'public') === 'public' &&
            ($event['isPrivate'] ?? false) === false;
    }

    /**
     * Comprobar que el evento haya finalizado.
     */
    public function isPast(mixed $event): bool
    {
        if (!is_array($event)) {
            return false;
        }

        $start = $this->readTimestamp(
            $event['date'] ?? null
        );

        $end = $this->readTimestamp(
            $event['endAt'] ?? null
        );

        return $start !== null &&
            $end !== null &&
            $end > $start &&
            new DateTimeImmutable() >= $end;
    }

    /**
     * Localizar boletos que puedan acreditar una compra.
     */
    public function findCandidates(
        FirestoreClient $firestore,
        string $uid,
        string $eventId
    ): array {
        $documents = $firestore
            ->collection('tickets')
            ->where('userId', '=', $uid)
            ->limit(self::SCAN_LIMIT)
            ->documents();

        $candidates = [];

        foreach ($documents as $document) {
            if (!$document->exists()) {
                continue;
            }

            $ticket = $document->data();

            if (
                !is_array($ticket) ||
                ($ticket['userId'] ?? null) !== $uid ||
                ($ticket['eventId'] ?? null) !== $eventId ||
                !in_array(
                    $ticket['status'] ?? null,
                    ['valid', 'used'],
                    true
                )
            ) {
                continue;
            }

            $orderId = $ticket['orderId'] ?? null;
            $ticketId = $document->id();

            if (
                !$this->validId($orderId) ||
                !$this->validId($ticketId)
            ) {
                continue;
            }

            $candidates[] = [
                'ticketId' => $ticketId,
                'orderId' => $orderId,
            ];
        }

        return $candidates;
    }

    /**
     * Verificar la compra y los boletos dentro de una transaccion.
     */
    public function hasEligiblePurchase(
        FirestoreClient $firestore,
        Transaction $transaction,
        string $uid,
        string $eventId,
        string $sellerId,
        array $candidates
    ): bool {
        foreach ($candidates as $candidate) {
            $ticketId = $candidate['ticketId'] ?? null;
            $orderId = $candidate['orderId'] ?? null;

            if (
                !$this->validId($ticketId) ||
                !$this->validId($orderId)
            ) {
                continue;
            }

            $ticketDocument = $firestore
                ->collection('tickets')
                ->document($ticketId);

            $ticketSnapshot = $transaction->snapshot(
                $ticketDocument
            );

            if (!$ticketSnapshot->exists()) {
                continue;
            }

            $ticket = $ticketSnapshot->data();

            if (
                !is_array($ticket) ||
                ($ticket['userId'] ?? null) !== $uid ||
                ($ticket['eventId'] ?? null) !== $eventId ||
                ($ticket['orderId'] ?? null) !== $orderId ||
                !in_array(
                    $ticket['status'] ?? null,
                    ['valid', 'used'],
                    true
                )
            ) {
                continue;
            }

            $orderDocument = $firestore
                ->collection('orders')
                ->document($orderId);

            $orderSnapshot = $transaction->snapshot(
                $orderDocument
            );

            if (!$orderSnapshot->exists()) {
                continue;
            }

            $order = $orderSnapshot->data();

            if (
                !is_array($order) ||
                ($order['userId'] ?? null) !== $uid ||
                ($order['eventId'] ?? null) !== $eventId ||
                ($order['sellerId'] ?? null) !== $sellerId ||
                ($order['status'] ?? null) !== 'paid'
            ) {
                continue;
            }

            $issuedIds = $order['issuedTicketIds'] ?? null;

            if (
                !is_array($issuedIds) ||
                !in_array($ticketId, $issuedIds, true)
            ) {
                continue;
            }

            $paymentReference =
                $order['paymentReference'] ?? null;

            if (
                !is_string($paymentReference) ||
                preg_match(
                    '/^[A-Za-z0-9._-]{8,128}$/D',
                    $paymentReference
                ) !== 1
            ) {
                continue;
            }

            $paymentDocument = $firestore
                ->collection('paymentReferences')
                ->document(
                    hash('sha256', $paymentReference)
                );

            $paymentSnapshot = $transaction->snapshot(
                $paymentDocument
            );

            if (!$paymentSnapshot->exists()) {
                continue;
            }

            $payment = $paymentSnapshot->data();

            if (
                !is_array($payment) ||
                ($payment['orderId'] ?? null) !== $orderId ||
                ($payment['paymentReference'] ?? null)
                    !== $paymentReference
            ) {
                continue;
            }

            return true;
        }

        return false;
    }

    /**
     * Comprobar que la resena pertenezca al comprador.
     */
    public function ownsReview(
        mixed $review,
        string $uid,
        string $eventId
    ): bool {
        return is_array($review) &&
            ($review['userId'] ?? null) === $uid &&
            ($review['eventId'] ?? null) === $eventId;
    }

    /**
     * Convertir las fechas almacenadas en Firestore.
     */
    public function readTimestamp(
        mixed $value
    ): ?DateTimeImmutable {
        if ($value instanceof Timestamp) {
            $value = $value->get();
        }

        if (!$value instanceof DateTimeInterface) {
            return null;
        }

        return DateTimeImmutable::createFromInterface(
            $value
        );
    }

    /**
     * Formatear una fecha para las aplicaciones.
     */
    public function formatDate(mixed $value): ?string
    {
        return $this->readTimestamp($value)?->format(
            DateTimeInterface::ATOM
        );
    }
}