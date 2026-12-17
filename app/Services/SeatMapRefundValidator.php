<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;

final class SeatMapRefundValidator
{
    public function __construct(
        private readonly SeatMapReleaseOrderValidator $orderValidator,
        private readonly SeatReservationValidator $selectionValidator,
        private readonly SeatMapCapacityService $capacity
    ) {
    }

    public function prepare(
        Transaction $tx,
        FirestoreClient $firestore,
        string $orderId,
        array $order
    ): array {
        if (
            ($order['source'] ?? null) !== 'seat_map' ||
            ($order['schemaVersion'] ?? null) !== 1 ||
            ($order['status'] ?? null) !== 'paid' ||
            !$this->validId($order['eventId'] ?? null) ||
            !$this->validId($order['reservationId'] ?? null) ||
            !$this->validId($order['sellerId'] ?? null) ||
            !is_int($order['mapRevision'] ?? null) ||
            $order['mapRevision'] < 1 ||
            RefundEnvironment::usesDemoCollections($firestore)
        ) {
            $this->reject();
        }

        $eventRef = $firestore
            ->collection('events')
            ->document($order['eventId']);

        $event = $this->read($tx, $eventRef);

        if (
            ($event['sellerId'] ?? null) !==
                $order['sellerId']
        ) {
            $this->reject();
        }

        $reservation = $this->read(
            $tx,
            $eventRef
                ->collection('reservations')
                ->document($order['reservationId'])
        );

        if (
            ($reservation['status'] ?? null) !==
                'confirmed' ||
            ($reservation['orderId'] ?? null) !==
                $orderId
        ) {
            $this->reject();
        }

        $this->orderValidator->validate(
            $reservation,
            $order
        );

        $manifest = $this->read(
            $tx,
            $eventRef
                ->collection('accessInventory')
                ->document('current')
        );

        if (
            ($manifest['schemaVersion'] ?? null) !== 1 ||
            ($manifest['eventId'] ?? null) !==
                $order['eventId'] ||
            ($manifest['sellerId'] ?? null) !==
                $order['sellerId'] ||
            ($manifest['mapRevision'] ?? null) !==
                $order['mapRevision'] ||
            ($manifest['seatsGenerated'] ?? null) !== true ||
            !is_array($manifest['ticketTypes'] ?? null)
        ) {
            $this->reject();
        }

        $links = [];

        foreach ($manifest['ticketTypes'] as $link) {
            $typeId = $link['ticketTypeId'] ?? null;

            if (
                !$this->validId($typeId) ||
                isset($links[$typeId])
            ) {
                $this->reject();
            }

            $links[$typeId] = $link;
        }

        $selection = [];
        $subtotal = 0;

        foreach ($order['items'] as $item) {
            $selection[] = [
                'ticketTypeId' => $item['ticketTypeId'],
                'quantity' => $item['quantity'],
                'seatIds' => $item['seatIds'],
            ];

            $expectedSubtotal =
                $item['quantity'] * $item['unitPrice'];

            if (
                ($item['subtotal'] ?? null) !==
                    $expectedSubtotal
            ) {
                $this->reject();
            }

            $subtotal += $expectedSubtotal;
        }

        if (($order['subtotal'] ?? null) !== $subtotal) {
            $this->reject();
        }

        try {
            $selection = $this->selectionValidator
                ->normalize($selection);
        } catch (\InvalidArgumentException $exception) {
            throw new DomainException(
                'Invalid commercial refund selection.',
                409,
                $exception
            );
        }

        foreach (
            ['quantity', 'generalQuantity', 'numberedQuantity']
            as $field
        ) {
            if (
                ($order[$field] ?? null) !==
                    $selection[$field]
            ) {
                $this->reject();
            }
        }

        $plan = [];

        foreach ($selection['items'] as $item) {
            $typeId = $item['ticketTypeId'];

            if (!isset($links[$typeId])) {
                $this->reject();
            }

            $link = $links[$typeId];

            $inventory = $this->read(
                $tx,
                $eventRef
                    ->collection('ticketTypes')
                    ->document($typeId)
            );

            if (
                ($inventory['source'] ?? null) !==
                    'seat_map' ||
                ($inventory['eventId'] ?? null) !==
                    $order['eventId'] ||
                ($inventory['sellerId'] ?? null) !==
                    $order['sellerId'] ||
                ($inventory['mapRevision'] ?? null) !==
                    $order['mapRevision'] ||
                ($inventory['accessCategoryId'] ?? null) !==
                    ($link['categoryId'] ?? null) ||
                ($inventory['capacity'] ?? null) !==
                    ($link['capacity'] ?? null) ||
                ($inventory['generalCapacity'] ?? null) !==
                    ($link['general'] ?? null) ||
                ($inventory['numberedCapacity'] ?? null) !==
                    ($link['numbered'] ?? null)
            ) {
                $this->reject();
            }

            $counters = $this->capacity->counters(
                $inventory
            );

            if (
                $counters['generalSold'] <
                    $item['generalQuantity'] ||
                $counters['numberedSold'] <
                    count($item['seatIds'])
            ) {
                $this->reject();
            }

            foreach ($item['seatIds'] as $seatId) {
                $seat = $this->read(
                    $tx,
                    $eventRef
                        ->collection('seats')
                        ->document($seatId)
                );

                if (
                    ($seat['schemaVersion'] ?? null) !== 1 ||
                    ($seat['id'] ?? null) !== $seatId ||
                    ($seat['eventId'] ?? null) !==
                        $order['eventId'] ||
                    ($seat['mapRevision'] ?? null) !==
                        $order['mapRevision'] ||
                    ($seat['ticketTypeId'] ?? null) !==
                        $typeId ||
                    ($seat['categoryId'] ?? null) !==
                        ($link['categoryId'] ?? null) ||
                    ($seat['status'] ?? null) !== 'sold' ||
                    ($seat['orderId'] ?? null) !== $orderId ||
                    ($seat['reservationId'] ?? null) !==
                        $order['reservationId'] ||
                    ($seat['reservedUntil'] ?? null) !== null ||
                    !is_string($seat['seatKey'] ?? null) ||
                    'seat_' . hash(
                        'sha256',
                        $seat['seatKey']
                    ) !== $seatId ||
                    !in_array(
                        $seat['elementId'] ?? null,
                        $link['elementIds'] ?? [],
                        true
                    )
                ) {
                    $this->reject();
                }

                foreach (
                    [
                        'seatKey',
                        'elementId',
                        'sectionName',
                        'row',
                        'label',
                    ] as $field
                ) {
                    if (!is_string($seat[$field] ?? null)) {
                        $this->reject();
                    }
                }

                if (
                    !is_int($seat['number'] ?? null) ||
                    $seat['number'] < 1
                ) {
                    $this->reject();
                }

                $plan[] = [
                    'ticketTypeId' => $typeId,
                    'accessKind' => 'numbered',
                    'seat' => [
                        'seatId' => $seatId,
                        'seatKey' => $seat['seatKey'],
                        'elementId' => $seat['elementId'],
                        'sectionName' => $seat['sectionName'],
                        'row' => $seat['row'],
                        'number' => $seat['number'],
                        'label' => $seat['label'],
                    ],
                ];
            }

            for (
                $i = 0;
                $i < $item['generalQuantity'];
                $i++
            ) {
                $plan[] = [
                    'ticketTypeId' => $typeId,
                    'accessKind' => 'general',
                    'seat' => null,
                ];
            }
        }

        if (count($plan) !== $order['quantity']) {
            $this->reject();
        }

        return $plan;
    }

    public function validateTicket(
        array $ticket,
        array $expected,
        int $revision
    ): array {
        if (
            ($ticket['schemaVersion'] ?? null) !== 1 ||
            ($ticket['source'] ?? null) !== 'seat_map' ||
            ($ticket['mapRevision'] ?? null) !== $revision ||
            ($ticket['ticketTypeId'] ?? null) !==
                $expected['ticketTypeId'] ||
            ($ticket['accessKind'] ?? null) !==
                $expected['accessKind'] ||
            !array_key_exists('seat', $ticket)
        ) {
            $this->reject();
        }

        if ($expected['seat'] === null) {
            if ($ticket['seat'] !== null) {
                $this->reject();
            }

            return [
                'accessKind' => 'general',
                'seat' => null,
            ];
        }

        if (!is_array($ticket['seat'])) {
            $this->reject();
        }

        foreach ($expected['seat'] as $field => $value) {
            if (
                !array_key_exists($field, $ticket['seat']) ||
                $ticket['seat'][$field] !== $value
            ) {
                $this->reject();
            }
        }

        return [
            'accessKind' => 'numbered',
            'seat' => $expected['seat'],
        ];
    }

    private function read(
        Transaction $tx,
        \Google\Cloud\Firestore\DocumentReference $reference
    ): array {
        $snapshot = $tx->snapshot($reference);

        if (!$snapshot->exists()) {
            $this->reject();
        }

        $data = $snapshot->data();

        if (!is_array($data)) {
            $this->reject();
        }

        return $data;
    }

    private function validId(mixed $value): bool
    {
        return is_string($value) &&
            preg_match(
                '/^[A-Za-z0-9_-]{1,128}$/D',
                $value
            ) === 1;
    }

    private function reject(): never
    {
        throw new DomainException(
            'Los asientos o el inventario vendido son inconsistentes.',
            409
        );
    }
}