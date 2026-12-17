<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\DocumentReference;
use Google\Cloud\Firestore\Transaction;

final class SeatReservationLifecycleService
{
    /**
     * Read and validate seats before any transaction writes.
     */
    public function prepareReservation(
        Transaction $transaction,
        DocumentReference $eventRef,
        array $items,
        int $mapRevision
    ): array {
        $prepared = [];
        $seen = [];

        foreach ($items as $item) {
            $typeId = $item['ticketTypeId'] ?? null;
            $seatIds = $item['seatIds'] ?? [];

            if (
                !is_string($typeId) ||
                !is_array($seatIds) ||
                !array_is_list($seatIds)
            ) {
                throw new DomainException(
                    'Invalid seat selection.',
                    422
                );
            }

            foreach ($seatIds as $seatId) {
                if (
                    !is_string($seatId) ||
                    !preg_match('/^seat_[a-f0-9]{64}$/D', $seatId) ||
                    isset($seen[$seatId])
                ) {
                    throw new DomainException(
                        'Invalid or duplicated seat.',
                        422
                    );
                }

                $seen[$seatId] = true;

                if (count($seen) > 10) {
                    throw new DomainException(
                        'Seat selection limit exceeded.',
                        422
                    );
                }

                $reference = $eventRef
                    ->collection('seats')
                    ->document($seatId);

                $snapshot = $transaction->snapshot(
                    $reference
                );

                if (!$snapshot->exists()) {
                    throw new DomainException(
                        'Seat not found.',
                        409
                    );
                }

                $seat = $snapshot->data();

                $this->validateIdentity(
                    $seat,
                    $seatId,
                    $eventRef->id(),
                    $typeId,
                    $mapRevision
                );

                if (
                    ($seat['status'] ?? null) !== 'available' ||
                    ($seat['reservationId'] ?? null) !== null ||
                    ($seat['orderId'] ?? null) !== null ||
                    ($seat['reservedUntil'] ?? null) !== null
                ) {
                    throw new DomainException(
                        'One or more seats are no longer available.',
                        409
                    );
                }

                $prepared[] = [
                    'reference' => $reference,
                    'seat' => $seat,
                ];
            }
        }

        return $prepared;
    }

    /**
     * Read all seats belonging to an existing reservation.
     */
    public function prepareExistingReservation(
        Transaction $transaction,
        DocumentReference $eventRef,
        array $items,
        int $mapRevision,
        string $reservationId
    ): array {
        $prepared = [];
        $seen = [];

        foreach ($items as $item) {
            $typeId = $item['ticketTypeId'] ?? null;
            $seatIds = $item['seatIds'] ?? [];

            if (
                !is_string($typeId) ||
                !is_array($seatIds) ||
                !array_is_list($seatIds)
            ) {
                throw new DomainException(
                    'Invalid reservation seats.',
                    409
                );
            }

            foreach ($seatIds as $seatId) {
                if (
                    !is_string($seatId) ||
                    !preg_match('/^seat_[a-f0-9]{64}$/D', $seatId) ||
                    isset($seen[$seatId])
                ) {
                    throw new DomainException(
                        'Invalid reservation seat identity.',
                        409
                    );
                }

                $seen[$seatId] = true;

                if (count($seen) > 10) {
                    throw new DomainException(
                        'Invalid reservation capacity.',
                        409
                    );
                }

                $reference = $eventRef
                    ->collection('seats')
                    ->document($seatId);

                $snapshot = $transaction->snapshot(
                    $reference
                );

                if (!$snapshot->exists()) {
                    throw new DomainException(
                        'Reserved seat not found.',
                        409
                    );
                }

                $seat = $snapshot->data();

                $this->validateIdentity(
                    $seat,
                    $seatId,
                    $eventRef->id(),
                    $typeId,
                    $mapRevision
                );

                if (
                    ($seat['status'] ?? null) !== 'reserved' ||
                    ($seat['reservationId'] ?? null) !== $reservationId ||
                    ($seat['orderId'] ?? null) !== null
                ) {
                    throw new DomainException(
                        'Seat does not belong to the active reservation.',
                        409
                    );
                }

                $prepared[] = [
                    'reference' => $reference,
                    'seat' => $seat,
                ];
            }
        }

        return $prepared;
    }

    /**
     * Enqueue writes only after all inventory reads.
     */
    public function reserve(
        Transaction $transaction,
        array $prepared,
        string $reservationId,
        DateTimeImmutable $expiresAt,
        DateTimeImmutable $now
    ): void {
        if ($expiresAt <= $now || $reservationId === '') {
            throw new DomainException(
                'Invalid reservation expiration.',
                409
            );
        }

        foreach ($prepared as $item) {
            $transaction->update(
                $item['reference'],
                [
                    [
                        'path' => 'status',
                        'value' => 'reserved',
                    ],
                    [
                        'path' => 'reservationId',
                        'value' => $reservationId,
                    ],
                    [
                        'path' => 'reservedUntil',
                        'value' => new Timestamp($expiresAt),
                    ],
                    [
                        'path' => 'updatedAt',
                        'value' => new Timestamp($now),
                    ],
                ]
            );
        }
    }

    /**
     * Release seats from the validated reservation.
     */
    public function release(
        Transaction $transaction,
        array $prepared,
        DateTimeImmutable $now
    ): void {
        foreach ($prepared as $item) {
            $transaction->update(
                $item['reference'],
                [
                    [
                        'path' => 'status',
                        'value' => 'available',
                    ],
                    [
                        'path' => 'reservationId',
                        'value' => null,
                    ],
                    [
                        'path' => 'reservedUntil',
                        'value' => null,
                    ],
                    [
                        'path' => 'orderId',
                        'value' => null,
                    ],
                    [
                        'path' => 'updatedAt',
                        'value' => new Timestamp($now),
                    ],
                ]
            );
        }
    }

    /**
     * Convert reserved seats to sold after confirmed payment.
     */
    public function sell(
        Transaction $transaction,
        array $prepared,
        string $orderId,
        DateTimeImmutable $now
    ): void {
        if ($orderId === '') {
            throw new DomainException(
                'Invalid order identity.',
                409
            );
        }

        // Validate every seat before enqueueing writes.

        foreach ($prepared as $item) {
            $expiresAt = $this->readDate(
                $item['seat']['reservedUntil'] ?? null
            );

            if (
                $expiresAt === null ||
                $now >= $expiresAt
            ) {
                throw new DomainException(
                    'Seat reservation expired.',
                    409
                );
            }
        }

        foreach ($prepared as $item) {
            $transaction->update(
                $item['reference'],
                [
                    [
                        'path' => 'status',
                        'value' => 'sold',
                    ],
                    [
                        'path' => 'orderId',
                        'value' => $orderId,
                    ],
                    [
                        'path' => 'reservedUntil',
                        'value' => null,
                    ],
                    [
                        'path' => 'updatedAt',
                        'value' => new Timestamp($now),
                    ],
                ]
            );
        }
    }

    private function validateIdentity(
        array $seat,
        string $seatId,
        string $eventId,
        string $ticketTypeId,
        int $mapRevision
    ): void {
        $key = $seat['seatKey'] ?? null;

        if (
            ($seat['schemaVersion'] ?? null) !== 1 ||
            ($seat['eventId'] ?? null) !== $eventId ||
            ($seat['ticketTypeId'] ?? null) !== $ticketTypeId ||
            ($seat['mapRevision'] ?? null) !== $mapRevision ||
            ($seat['id'] ?? null) !== $seatId ||
            !is_string($key) ||
            $seatId !== 'seat_' . hash('sha256', $key)
        ) {
            throw new DomainException(
                'Seat inventory is inconsistent.',
                409
            );
        }
    }

    private function readDate(
        mixed $value
    ): ?DateTimeImmutable {
        if ($value instanceof Timestamp) {
            $value = $value->get();
        }

        return $value instanceof DateTimeInterface
            ? DateTimeImmutable::createFromInterface($value)
            : null;
    }
}