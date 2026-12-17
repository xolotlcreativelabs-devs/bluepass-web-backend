<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\DocumentReference;
use Google\Cloud\Firestore\Transaction;
use InvalidArgumentException;

final class SeatMapReservationReleaseService
{
    public function __construct(
        private readonly SeatReservationValidator $validator,
        private readonly SeatReservationLifecycleService $lifecycle,
        private readonly SeatMapCapacityService $capacity
    ) {
    }

    /**
     * Prepare every commercial inventory update before writing.
     *
     * The caller must already have validated reservation ownership,
     * status, expiration and any associated order.
     */
    public function prepare(
        Transaction $tx,
        DocumentReference $eventRef,
        string $reservationId,
        array $reservation
    ): array {
        if (
            ($reservation['schemaVersion'] ?? null) !== 1 ||
            ($reservation['source'] ?? null) !== 'seat_map' ||
            ($reservation['eventId'] ?? null) !== $eventRef->id() ||
            ($reservation['status'] ?? null) !== 'active' ||
            !is_int($reservation['mapRevision'] ?? null) ||
            $reservation['mapRevision'] < 1 ||
            !preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $reservationId)
        ) {
            throw new DomainException(
                'Invalid commercial reservation.',
                409
            );
        }

        $rawItems = $reservation['items'] ?? null;

        if (
            !is_array($rawItems) ||
            !array_is_list($rawItems) ||
            $rawItems === []
        ) {
            throw new DomainException(
                'Invalid reservation items.',
                409
            );
        }

        $selectionItems = [];

        foreach ($rawItems as $item) {
            if (
                !is_array($item) ||
                !is_array($item['seatIds'] ?? null) ||
                !is_int($item['quantity'] ?? null) ||
                !is_int($item['generalQuantity'] ?? null) ||
                $item['generalQuantity'] !==
                    $item['quantity'] - count($item['seatIds'])
            ) {
                throw new DomainException(
                    'Invalid reservation quantities.',
                    409
                );
            }

            $selectionItems[] = [
                'ticketTypeId' => $item['ticketTypeId'] ?? null,
                'quantity' => $item['quantity'],
                'seatIds' => $item['seatIds'],
            ];
        }

        try {
            $selection = $this->validator->normalize(
                $selectionItems
            );
        } catch (InvalidArgumentException $exception) {
            throw new DomainException(
                'Invalid commercial selection.',
                409,
                $exception
            );
        }

        foreach (
            ['quantity', 'generalQuantity', 'numberedQuantity']
            as $field
        ) {
            if (
                ($reservation[$field] ?? null) !==
                $selection[$field]
            ) {
                throw new DomainException(
                    'Inconsistent reservation totals.',
                    409
                );
            }
        }

        $eventSnapshot = $tx->snapshot($eventRef);

        if (!$eventSnapshot->exists()) {
            throw new DomainException(
                'Event inventory not found.',
                409
            );
        }

        $event = $eventSnapshot->data();

        $sellerId = $event['sellerId'] ?? null;

        if (
            !is_string($sellerId) ||
            ($reservation['sellerId'] ?? null) !== $sellerId
        ) {
            throw new DomainException(
                'Invalid inventory ownership.',
                409
            );
        }

        $manifestSnapshot = $tx->snapshot(
            $eventRef
                ->collection('accessInventory')
                ->document('current')
        );

        if (!$manifestSnapshot->exists()) {
            throw new DomainException(
                'Commercial inventory not found.',
                409
            );
        }

        $manifest = $manifestSnapshot->data();

        if (
            ($manifest['schemaVersion'] ?? null) !== 1 ||
            ($manifest['eventId'] ?? null) !== $eventRef->id() ||
            ($manifest['sellerId'] ?? null) !== $sellerId ||
            ($manifest['mapRevision'] ?? null) !==
                $reservation['mapRevision'] ||
            ($manifest['seatsGenerated'] ?? null) !== true
        ) {
            throw new DomainException(
                'Commercial inventory is inconsistent.',
                409
            );
        }

        // Releases remain possible when sales are disabled
        // or an event is unpublished or cancelled.

        $links = [];

        foreach ($manifest['ticketTypes'] ?? [] as $link) {
            $typeId = $link['ticketTypeId'] ?? null;

            if (
                !is_string($typeId) ||
                isset($links[$typeId])
            ) {
                throw new DomainException(
                    'Invalid inventory associations.',
                    409
                );
            }

            $links[$typeId] = $link;
        }

        $updates = [];

        foreach ($selection['items'] as $item) {
            $typeId = $item['ticketTypeId'];

            if (!isset($links[$typeId])) {
                throw new DomainException(
                    'Ticket association not found.',
                    409
                );
            }

            $link = $links[$typeId];

            $reference = $eventRef
                ->collection('ticketTypes')
                ->document($typeId);

            $snapshot = $tx->snapshot($reference);

            if (!$snapshot->exists()) {
                throw new DomainException(
                    'Ticket inventory not found.',
                    409
                );
            }

            $ticket = $snapshot->data();

            if (
                ($ticket['source'] ?? null) !== 'seat_map' ||
                ($ticket['eventId'] ?? null) !== $eventRef->id() ||
                ($ticket['sellerId'] ?? null) !== $sellerId ||
                ($ticket['mapRevision'] ?? null) !==
                    $reservation['mapRevision'] ||
                ($ticket['accessCategoryId'] ?? null) !==
                    ($link['categoryId'] ?? null) ||
                ($ticket['capacity'] ?? null) !==
                    ($link['capacity'] ?? null) ||
                ($ticket['generalCapacity'] ?? null) !==
                    ($link['general'] ?? null) ||
                ($ticket['numberedCapacity'] ?? null) !==
                    ($link['numbered'] ?? null)
            ) {
                throw new DomainException(
                    'Ticket inventory is inconsistent.',
                    409
                );
            }

            $fields = $this->capacity->release(
                $ticket,
                $item['generalQuantity'],
                count($item['seatIds'])
            );

            $updates[$typeId] = [
                'reference' => $reference,
                'fields' => $fields,
            ];
        }

        $seats = $this->lifecycle->prepareExistingReservation(
            $tx,
            $eventRef,
            $selection['items'],
            $reservation['mapRevision'],
            $reservationId
        );

        $expiresAt = $this->readDate(
            $reservation['expiresAt'] ?? null
        );

        if ($expiresAt === null) {
            throw new DomainException(
                'Invalid reservation expiration.',
                409
            );
        }

        foreach ($seats as $prepared) {
            $seat = $prepared['seat'];

            $link = $links[$seat['ticketTypeId']];

            if (
                ($seat['categoryId'] ?? null) !==
                    ($link['categoryId'] ?? null) ||
                !in_array(
                    $seat['elementId'] ?? null,
                    $link['elementIds'] ?? [],
                    true
                ) ||
                $this->readDate(
                    $seat['reservedUntil'] ?? null
                ) != $expiresAt
            ) {
                throw new DomainException(
                    'Seat reservation is inconsistent.',
                    409
                );
            }
        }

        return [
            'seats' => $seats,
            'updates' => $updates,
            'quantity' => $selection['quantity'],
        ];
    }

    /**
     * Apply prepared changes in the caller's transaction.
     */
    public function apply(
        Transaction $tx,
        array $prepared,
        DateTimeImmutable $now
    ): void {
        $this->lifecycle->release(
            $tx,
            $prepared['seats'],
            $now
        );

        foreach ($prepared['updates'] as $update) {
            $fields = [];

            foreach ($update['fields'] as $field => $value) {
                $fields[] = [
                    'path' => $field,
                    'value' => $value,
                ];
            }

            $fields[] = [
                'path' => 'updatedAt',
                'value' => new Timestamp($now),
            ];

            $tx->update(
                $update['reference'],
                $fields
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