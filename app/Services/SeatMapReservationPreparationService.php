<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\DocumentReference;
use Google\Cloud\Firestore\Transaction;

final class SeatMapReservationPreparationService
{
    public function __construct(
        private readonly SeatReservationLifecycleService $lifecycle,
        private readonly SeatMapCapacityService $capacity
    ) {
    }

    /**
     * Prepare commercial inventory without writing documents.
     *
     * The caller must validate the authenticated actor,
     * event ownership and commercial publication first.
     */
    public function prepare(
        Transaction $tx,
        DocumentReference $eventRef,
        string $eventId,
        array $event,
        array $manifest,
        array $selection,
        int $revision,
        DateTimeImmutable $eventStart,
        DateTimeImmutable $now
    ): array {
        if (
            $eventRef->id() !== $eventId ||
            ($event['status'] ?? null) !== 'published' ||
            ($event['visibility'] ?? 'public') !== 'public' ||
            ($event['isPrivate'] ?? false) !== false ||
            ($manifest['schemaVersion'] ?? null) !== 1 ||
            ($manifest['eventId'] ?? null) !== $eventId ||
            ($manifest['sellerId'] ?? null) !==
                ($event['sellerId'] ?? null) ||
            ($manifest['mapRevision'] ?? null) !== $revision ||
            ($manifest['status'] ?? null) !== 'published' ||
            ($manifest['salesEnabled'] ?? null) !== true ||
            ($manifest['seatsGenerated'] ?? null) !== true ||
            $now >= $eventStart
        ) {
            throw new DomainException(
                'Commercial inventory is not available.',
                409
            );
        }

        $publishedMap = $tx->snapshot(
            $eventRef
                ->collection('seatMaps')
                ->document('published')
        );

        if (
            !$publishedMap->exists() ||
            ($publishedMap->data()['eventId'] ?? null) !== $eventId ||
            ($publishedMap->data()['sellerId'] ?? null) !==
                ($event['sellerId'] ?? null) ||
            ($publishedMap->data()['revision'] ?? null) !== $revision ||
            ($publishedMap->data()['status'] ?? null) !== 'published'
        ) {
            throw new DomainException(
                'Published seat map is not valid.',
                409
            );
        }

        if (
            !is_array($manifest['ticketTypes'] ?? null) ||
            !array_is_list($manifest['ticketTypes']) ||
            $manifest['ticketTypes'] === [] ||
            count($manifest['ticketTypes']) > 100
        ) {
            throw new DomainException(
                'Invalid inventory associations.',
                409
            );
        }

        $links = [];

        foreach ($manifest['ticketTypes'] ?? [] as $link) {
            $typeId = $link['ticketTypeId'] ?? null;

            if (
                !$this->validId($typeId) ||
                isset($links[$typeId])
            ) {
                $this->failure(
                    409,
                    'Invalid inventory associations.'
                );
            }

            $links[$typeId] = $link;
        }

        $expiresAt = $now->modify('+10 minutes');

        if ($eventStart < $expiresAt) {
            $expiresAt = $eventStart;
        }

        $pricedItems = [];
        $inventoryUpdates = [];

        foreach ($selection['items'] as $item) {
            $typeId = $item['ticketTypeId'];

            if (!isset($links[$typeId])) {
                $this->failure(
                    409,
                    'Ticket type not associated with map.'
                );
            }

            $ticketRef = $eventRef
                ->collection('ticketTypes')
                ->document($typeId);

            $snapshot = $tx->snapshot($ticketRef);

            if (!$snapshot->exists()) {
                $this->failure(
                    404,
                    'Ticket type not found.'
                );
            }

            $ticket = $snapshot->data();
            $link = $links[$typeId];

            if (
                ($ticket['source'] ?? null) !== 'seat_map' ||
                ($ticket['eventId'] ?? null) !== $eventId ||
                ($ticket['sellerId'] ?? null) !==
                    ($event['sellerId'] ?? null) ||
                ($ticket['mapRevision'] ?? null) !== $revision ||
                ($ticket['status'] ?? null) !== 'active' ||
                ($ticket['currency'] ?? null) !== 'MXN' ||
                ($ticket['accessCategoryId'] ?? null) !==
                    ($link['categoryId'] ?? null) ||
                ($ticket['generalCapacity'] ?? null) !==
                    ($link['general'] ?? null) ||
                ($ticket['numberedCapacity'] ?? null) !==
                    ($link['numbered'] ?? null) ||
                ($ticket['capacity'] ?? null) !==
                    ($link['capacity'] ?? null)
            ) {
                $this->failure(
                    409,
                    'Ticket inventory is inconsistent.'
                );
            }

            $saleStart = $this->readDate(
                $ticket['saleStartAt'] ?? null
            );

            $saleEnd = $this->readDate(
                $ticket['saleEndAt'] ?? null
            );

            if (
                $saleStart === null ||
                $saleEnd === null ||
                $saleStart >= $saleEnd ||
                $now < $saleStart ||
                $now >= $saleEnd ||
                $saleEnd > $eventStart
            ) {
                $this->failure(
                    409,
                    'Ticket is outside its sale period.'
                );
            }

            if ($saleEnd < $expiresAt) {
                $expiresAt = $saleEnd;
            }

            $price = $ticket['price'] ?? null;

            if (
                !is_int($price) ||
                $price < 0 ||
                $price > 10000000 ||
                $price !== ($link['price'] ?? null)
            ) {
                $this->failure(
                    409,
                    'Invalid ticket price.'
                );
            }

            $updates = $this->capacity->reserve(
                $ticket,
                $item['generalQuantity'],
                count($item['seatIds'])
            );

            $inventoryUpdates[] = [
                'reference' => $ticketRef,
                'fields' => $updates,
            ];

            $pricedItems[] = [
                'ticketTypeId' => $typeId,
                'quantity' => $item['quantity'],
                'generalQuantity' =>
                    $item['generalQuantity'],
                'seatIds' => $item['seatIds'],
                'unitPrice' => $price,
                'currency' => 'MXN',
            ];
        }

        $preparedSeats =
            $this->lifecycle->prepareReservation(
                $tx,
                $eventRef,
                $selection['items'],
                $revision
            );

        foreach ($preparedSeats as $prepared) {
            $seat = $prepared['seat'];

            $link = $links[$seat['ticketTypeId']];

            if (
                ($seat['categoryId'] ?? null) !==
                    ($link['categoryId'] ?? null) ||
                !in_array(
                    $seat['elementId'] ?? null,
                    $link['elementIds'] ?? [],
                    true
                )
            ) {
                $this->failure(
                    409,
                    'Seat association is inconsistent.'
                );
            }
        }


        return [
            'pricedItems' => $pricedItems,
            'inventoryUpdates' => $inventoryUpdates,
            'preparedSeats' => $preparedSeats,
            'expiresAt' => $expiresAt,
        ];
    }

    /**
     * Apply the prepared inventory inside the same transaction.
     */
    public function apply(
        Transaction $tx,
        array $prepared,
        string $reservationId,
        DateTimeImmutable $now
    ): void {
        $this->lifecycle->reserve(
            $tx,
            $prepared['preparedSeats'],
            $reservationId,
            $prepared['expiresAt'],
            $now
        );

        $timestamp = new Timestamp($now);

        foreach ($prepared['inventoryUpdates'] as $update) {
            $fields = [];

            foreach ($update['fields'] as $field => $value) {
                $fields[] = [
                    'path' => $field,
                    'value' => $value,
                ];
            }

            $fields[] = [
                'path' => 'updatedAt',
                'value' => $timestamp,
            ];

            $tx->update(
                $update['reference'],
                $fields
            );
        }
    }

    private function validId(mixed $value): bool
    {
        return is_string($value) &&
            preg_match(
                '/^[A-Za-z0-9_-]{1,128}$/D',
                $value
            ) === 1;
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

    private function failure(
        int $code,
        string $message
    ): never {
        throw new DomainException(
            $message,
            $code
        );
    }
}
