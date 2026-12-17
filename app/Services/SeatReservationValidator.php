<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;

final class SeatReservationValidator
{
    public const MAX_TICKETS = 10;

    public function normalize(
        mixed $items
    ): array {
        if (
            !is_array($items) ||
            !array_is_list($items) ||
            count($items) < 1 ||
            count($items) > self::MAX_TICKETS
        ) {
            throw new InvalidArgumentException(
                'Invalid ticket selection.'
            );
        }

        $normalized = [];
        $ticketTypes = [];
        $seatIds = [];
        $total = 0;

        foreach ($items as $item) {
            if (
                !is_array($item) ||
                array_diff(
                    array_keys($item),
                    [
                        'ticketTypeId',
                        'quantity',
                        'seatIds',
                    ]
                ) !== []
            ) {
                throw new InvalidArgumentException(
                    'Invalid selection fields.'
                );
            }

            $typeId = $item['ticketTypeId'] ?? null;
            $quantity = $item['quantity'] ?? null;
            $seats = $item['seatIds'] ?? [];

            if (
                !is_string($typeId) ||
                !preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $typeId) ||
                isset($ticketTypes[$typeId]) ||
                !is_int($quantity) ||
                $quantity < 1 ||
                $quantity > self::MAX_TICKETS ||
                !is_array($seats) ||
                !array_is_list($seats) ||
                count($seats) > $quantity
            ) {
                throw new InvalidArgumentException(
                    'Invalid ticket selection.'
                );
            }

            $ticketTypes[$typeId] = true;

            foreach ($seats as $seatId) {
                if (
                    !is_string($seatId) ||
                    !preg_match('/^seat_[a-f0-9]{64}$/D', $seatId) ||
                    isset($seatIds[$seatId])
                ) {
                    throw new InvalidArgumentException(
                        'Invalid or duplicated seat.'
                    );
                }

                $seatIds[$seatId] = true;
            }

            $total += $quantity;

            if ($total > self::MAX_TICKETS) {
                throw new InvalidArgumentException(
                    'Ticket selection limit exceeded.'
                );
            }

            sort($seats, SORT_STRING);

            $normalized[] = [
                'ticketTypeId' => $typeId,
                'quantity' => $quantity,
                'seatIds' => $seats,
                'generalQuantity' =>
                    $quantity - count($seats),
            ];
        }

        usort(
            $normalized,
            static fn (array $a, array $b): int =>
                strcmp(
                    $a['ticketTypeId'],
                    $b['ticketTypeId']
                )
        );

        return [
            'items' => $normalized,
            'quantity' => $total,
            'numberedQuantity' => count($seatIds),
            'generalQuantity' => $total - count($seatIds),
        ];
    }
}