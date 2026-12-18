<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;
use Google\Cloud\Firestore\DocumentReference;
use Google\Cloud\Firestore\DocumentSnapshot;
use Google\Cloud\Firestore\Transaction;

final class GeneralAdmissionCapacityService
{
    public function limit(
        Transaction $transaction,
        DocumentReference $event,
        array $eventData,
        ?DocumentSnapshot $setupSnapshot = null
    ): ?int {
        $snapshot = $setupSnapshot ?? $transaction->snapshot(
            $event
                ->collection('setup')
                ->document('draft')
        );

        if (!$snapshot->exists()) {
            return null;
        }

        $setup = $snapshot->data();

        if (($setup['mode'] ?? null) !== 'general') {
            return null;
        }

        $limit = $setup['capacityLimit'] ?? null;

        if ($limit === null) {
            return null;
        }

        if (
            ($setup['eventId'] ?? null) !== $event->id() ||
            ($setup['sellerId'] ?? null) !== ($eventData['sellerId'] ?? null) ||
            !is_int($limit) ||
            $limit < 1 ||
            $limit > 1000000
        ) {
            throw new DomainException(
                'La capacidad del evento es inconsistente.'
            );
        }

        return $limit;
    }

    public function assigned(
        Transaction $transaction,
        DocumentReference $event,
        ?string $excludeTicketId = null
    ): int {
        $total = 0;

        $query = $event->collection('ticketTypes');

        foreach ($transaction->runQuery($query) as $snapshot) {
            if (
                !$snapshot->exists() ||
                $snapshot->id() === $excludeTicketId
            ) {
                continue;
            }

            $ticket = $snapshot->data();

            $capacity = $ticket['capacity'] ?? null;

            if (
                !is_int($capacity) ||
                $capacity < 1 ||
                $capacity > 1000000
            ) {
                throw new DomainException(
                    'Existe un tipo de boleto con capacidad inconsistente.'
                );
            }

            $total += $capacity;
        }

        return $total;
    }

    public function validateChange(
        Transaction $transaction,
        DocumentReference $event,
        array $eventData,
        int $newCapacity,
        ?string $ticketId = null,
        int $previousCapacity = 0,
        ?DocumentSnapshot $setupSnapshot = null
    ): bool {
        $limit = $this->limit(
            $transaction,
            $event,
            $eventData,
            $setupSnapshot
        );

        if ($limit === null) {
            return false;
        }

        $assigned = $this->assigned(
            $transaction,
            $event,
            $ticketId
        );

        $nextTotal = $assigned + $newCapacity;

        $reducing = $ticketId !== null &&
            $newCapacity < $previousCapacity;

        if ($nextTotal > $limit && !$reducing) {
            throw new DomainException(
                sprintf(
                    'La capacidad excede el limite por %d lugares. El evento admite %d personas.',
                    $nextTotal - $limit,
                    $limit
                )
            );
        }

        return true;
    }
}