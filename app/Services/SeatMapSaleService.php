<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\DocumentReference;
use Google\Cloud\Firestore\Transaction;

final class SeatMapSaleService
{
    public function __construct(
        private readonly SeatMapOrderValidator $validator,
        private readonly SeatMapReservationReleaseService $inventory,
        private readonly SeatReservationLifecycleService $lifecycle,
        private readonly SeatMapCapacityService $capacity,
        private readonly OrderAmountCalculator $calculator
    ) {
    }

    /**
     * Validate all commercial sale documents before writing.
     *
     * This method does not authorize or confirm a payment.
     * It must be called by the trusted payment transaction.
     */
    public function prepare(
        Transaction $tx,
        DocumentReference $eventRef,
        string $orderId,
        string $reservationId,
        array $order,
        array $reservation,
        DateTimeImmutable $now
    ): array {
        if (
            ($order['schemaVersion'] ?? null) !== 1 ||
            ($order['source'] ?? null) !== 'seat_map' ||
            ($order['status'] ?? null) !== 'pending' ||
            ($order['eventId'] ?? null) !== $eventRef->id() ||
            ($order['reservationId'] ?? null) !== $reservationId ||
            ($reservation['orderId'] ?? null) !== $orderId ||
            ($order['userId'] ?? null) !==
                ($reservation['userId'] ?? null) ||
            ($order['sellerId'] ?? null) !==
                ($reservation['sellerId'] ?? null) ||
            ($order['mapRevision'] ?? null) !==
                ($reservation['mapRevision'] ?? null) ||
            ($order['currency'] ?? null) !== 'MXN' ||
            !$this->validId($orderId) ||
            !$this->validId($reservationId) ||
            !$this->validId($order['userId'] ?? null)
        ) {
            throw new DomainException(
                'Commercial order is inconsistent.',
                409
            );
        }

        $orderExpiration = $this->readDate(
            $order['expiresAt'] ?? null
        );

        $reservationExpiration = $this->readDate(
            $reservation['expiresAt'] ?? null
        );

        if (
            $orderExpiration === null ||
            $reservationExpiration === null ||
            $orderExpiration != $reservationExpiration ||
            $now >= $orderExpiration
        ) {
            throw new DomainException(
                'Commercial order has expired.',
                409
            );
        }

        $eventSnapshot = $tx->snapshot($eventRef);

        if (!$eventSnapshot->exists()) {
            throw new DomainException(
                'Event not found.',
                409
            );
        }

        $event = $eventSnapshot->data();

        $eventStart = $this->readDate(
            $event['date'] ?? null
        );

        if (
            ($event['status'] ?? null) !== 'published' ||
            ($event['sellerId'] ?? null) !==
                ($order['sellerId'] ?? null) ||
            $eventStart === null ||
            $now >= $eventStart
        ) {
            throw new DomainException(
                'Event is not available for sale.',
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
            ($manifest['sellerId'] ?? null) !==
                ($order['sellerId'] ?? null) ||
            ($manifest['status'] ?? null) !== 'published' ||
            ($manifest['salesEnabled'] ?? null) !== true ||
            ($manifest['seatsGenerated'] ?? null) !== true ||
            ($manifest['mapRevision'] ?? null) !==
                ($order['mapRevision'] ?? null)
        ) {
            throw new DomainException(
                'Commercial sales are not enabled.',
                409
            );
        }

        $orderItems = $order['items'] ?? null;

        if (
            !is_array($orderItems) ||
            !array_is_list($orderItems) ||
            $orderItems === []
        ) {
            throw new DomainException(
                'Order items are invalid.',
                409
            );
        }

        $selection = [];
        $orderItemsByType = [];

        foreach ($orderItems as $item) {
            if (
                !is_array($item) ||
                !$this->validId(
                    $item['ticketTypeId'] ?? null
                ) ||
                !is_int($item['quantity'] ?? null) ||
                !is_int($item['generalQuantity'] ?? null) ||
                !is_array($item['seatIds'] ?? null) ||
                !is_int($item['unitPrice'] ?? null) ||
                !is_int($item['subtotal'] ?? null) ||
                $item['quantity'] < 1 ||
                $item['unitPrice'] < 0 ||
                $item['generalQuantity'] !==
                    $item['quantity'] - count($item['seatIds'])
            ) {
                throw new DomainException(
                    'Order selection is inconsistent.',
                    409
                );
            }

            $typeId = $item['ticketTypeId'];

            if (isset($orderItemsByType[$typeId])) {
                throw new DomainException(
                    'Duplicated order ticket type.',
                    409
                );
            }

            $orderItemsByType[$typeId] = $item;

            $selection[] = [
                'ticketTypeId' => $typeId,
                'quantity' => $item['quantity'],
                'seatIds' => $item['seatIds'],
            ];
        }

        $validated = $this->validator->validate(
            $reservation,
            $order['userId'],
            $eventRef->id(),
            ['items' => $selection],
            $now
        );

        foreach (
            ['quantity', 'generalQuantity', 'numberedQuantity']
            as $field
        ) {
            if (
                ($order[$field] ?? null) !==
                $validated[$field]
            ) {
                throw new DomainException(
                    'Order quantities are inconsistent.',
                    409
                );
            }
        }

        $pricedItems = [];

        foreach ($validated['items'] as $item) {
            $typeId = $item['ticketTypeId'];

            $stored = $orderItemsByType[$typeId];

            if ($stored['unitPrice'] !== $item['unitPrice']) {
                throw new DomainException(
                    'Order price does not match reservation.',
                    409
                );
            }

            $pricedItems[] = [
                'ticketTypeId' => $typeId,
                'quantity' => $item['quantity'],
                'unitPrice' => $item['unitPrice'],
                'currency' => 'MXN',
            ];
        }

        // BLUEPASS_ACCEPTED_ORDER_AMOUNTS

        // Preserve the accepted commission instead of
        // recalculating it from the current configuration.

        $subtotal = 0;
        $quantity = 0;

        foreach ($pricedItems as $item) {
            $stored = $orderItemsByType[
                $item['ticketTypeId']
            ];

            $expectedSubtotal =
                $item['quantity'] * $item['unitPrice'];

            if (
                $stored['subtotal'] !== $expectedSubtotal
            ) {
                throw new DomainException(
                    'Order item subtotal is inconsistent.',
                    409
                );
            }

            $quantity += $item['quantity'];
            $subtotal += $expectedSubtotal;
        }

        $fees = $order['fees'] ?? null;

        if (
            ($order['quantity'] ?? null) !== $quantity ||
            ($order['currency'] ?? null) !== 'MXN' ||
            ($order['subtotal'] ?? null) !== $subtotal ||
            !is_int($fees) ||
            $fees < 0 ||
            $fees > $subtotal ||
            ($order['total'] ?? null) !== $subtotal + $fees
        ) {
            throw new DomainException(
                'Order amounts are inconsistent.',
                409
            );
        }

        // Reuse the validation of reserved inventory,
        // seat ownership and reservation expiration.

        $prepared = $this->inventory->prepare(
            $tx,
            $eventRef,
            $reservationId,
            $reservation
        );

        $updates = [];

        foreach ($validated['items'] as $item) {
            $typeId = $item['ticketTypeId'];

            $ticketRef = $eventRef
                ->collection('ticketTypes')
                ->document($typeId);

            $snapshot = $tx->snapshot($ticketRef);

            if (!$snapshot->exists()) {
                throw new DomainException(
                    'Ticket inventory not found.',
                    409
                );
            }

            $ticket = $snapshot->data();

            $updates[$typeId] = [
                'reference' => $ticketRef,
                'fields' => $this->capacity->sell(
                    $ticket,
                    $item['generalQuantity'],
                    count($item['seatIds'])
                ),
            ];
        }

        $seatsByType = [];

        foreach ($prepared['seats'] as $entry) {
            $seat = $entry['seat'];

            $seatsByType[$seat['ticketTypeId']][] = [
                'seatId' => $entry['reference']->id(),
                'seatKey' => $seat['seatKey'],
                'elementId' => $seat['elementId'],
                'sectionName' => $seat['sectionName'] ?? '',
                'row' => $seat['row'],
                'number' => $seat['number'],
                'label' => $seat['label'],
            ];
        }

        // Produce a deterministic issuance plan.
        // No tickets or QR codes are created here.

        $issuance = [];

        foreach ($validated['items'] as $item) {
            $typeId = $item['ticketTypeId'];

            $seats = $seatsByType[$typeId] ?? [];

            usort(
                $seats,
                static fn (array $a, array $b): int =>
                    strcmp($a['seatId'], $b['seatId'])
            );

            if (count($seats) !== count($item['seatIds'])) {
                throw new DomainException(
                    'Seat issuance plan is inconsistent.',
                    409
                );
            }

            foreach ($seats as $seat) {
                $issuance[] = [
                    'ticketTypeId' => $typeId,
                    'accessKind' => 'numbered',
                    'seat' => $seat,
                ];
            }

            for (
                $i = 0;
                $i < $item['generalQuantity'];
                $i++
            ) {
                $issuance[] = [
                    'ticketTypeId' => $typeId,
                    'accessKind' => 'general',
                    'seat' => null,
                ];
            }
        }

        if (count($issuance) !== $order['quantity']) {
            throw new DomainException(
                'Ticket issuance quantity mismatch.',
                409
            );
        }

        return [
            'orderId' => $orderId,
            'reservationId' => $reservationId,
            'mapRevision' => $validated['mapRevision'],
            'seats' => $prepared['seats'],
            'updates' => $updates,
            'issuance' => $issuance,
            'quantity' => $validated['quantity'],
        ];
    }

    /**
     * Enqueue seat and inventory updates.
     *
     * The trusted caller must also update the payment,
     * order, reservation, audit and issued tickets
     * in the same transaction.
     */
    public function apply(
        Transaction $tx,
        array $prepared,
        DateTimeImmutable $now
    ): void {
        $this->lifecycle->sell(
            $tx,
            $prepared['seats'],
            $prepared['orderId'],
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
}