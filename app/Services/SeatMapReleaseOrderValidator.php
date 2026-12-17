<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Google\Cloud\Core\Timestamp;

final class SeatMapReleaseOrderValidator
{
    public function __construct(
        private readonly SeatReservationValidator $validator
    ) {
    }

    public function validate(
        array $reservation,
        array $order
    ): void {
        foreach (
            [
                'schemaVersion',
                'source',
                'eventId',
                'sellerId',
                'userId',
                'mapRevision',
                'currency',
                'quantity',
                'generalQuantity',
                'numberedQuantity',
            ] as $field
        ) {
            if (
                !array_key_exists($field, $reservation) ||
                !array_key_exists($field, $order) ||
                $reservation[$field] !== $order[$field]
            ) {
                throw new DomainException(
                    'Commercial order does not match reservation.',
                    409
                );
            }
        }

        if (
            ($reservation['schemaVersion'] ?? null) !== 1 ||
            ($reservation['source'] ?? null) !== 'seat_map' ||
            ($reservation['currency'] ?? null) !== 'MXN'
        ) {
            throw new DomainException(
                'Invalid commercial order.',
                409
            );
        }

        $reservationItems = $this->normalize(
            $reservation['items'] ?? null,
            $reservation['currency'],
            true
        );

        $orderItems = $this->normalize(
            $order['items'] ?? null,
            $order['currency'],
            false
        );

        if ($reservationItems !== $orderItems) {
            throw new DomainException(
                'Order seat selection does not match reservation.',
                409
            );
        }

        $reservationExpiration = $this->date(
            $reservation['expiresAt'] ?? null
        );

        $orderExpiration = $this->date(
            $order['expiresAt'] ?? null
        );

        if (
            $reservationExpiration === null ||
            $orderExpiration === null ||
            $reservationExpiration != $orderExpiration
        ) {
            throw new DomainException(
                'Order expiration does not match reservation.',
                409
            );
        }
    }

    private function normalize(
        mixed $items,
        string $currency,
        bool $requireItemCurrency
    ): array {
        if (
            !is_array($items) ||
            !array_is_list($items) ||
            $items === []
        ) {
            throw new DomainException(
                'Invalid commercial items.',
                409
            );
        }

        $selection = [];
        $prices = [];

        foreach ($items as $item) {
            if (
                !is_array($item) ||
                !is_string($item['ticketTypeId'] ?? null) ||
                !is_int($item['quantity'] ?? null) ||
                !is_array($item['seatIds'] ?? null) ||
                !is_int($item['generalQuantity'] ?? null) ||
                !is_int($item['unitPrice'] ?? null) ||
                $item['unitPrice'] < 0 ||
                $item['unitPrice'] > 10000000 ||
                (
                    $requireItemCurrency &&
                    !array_key_exists('currency', $item)
                ) ||
                (
                    array_key_exists('currency', $item) &&
                    $item['currency'] !== $currency
                ) ||
                $item['generalQuantity'] !==
                    $item['quantity'] - count($item['seatIds'])
            ) {
                throw new DomainException(
                    'Invalid commercial item.',
                    409
                );
            }

            $selection[] = [
                'ticketTypeId' => $item['ticketTypeId'],
                'quantity' => $item['quantity'],
                'seatIds' => $item['seatIds'],
            ];

            $prices[$item['ticketTypeId']] =
                $item['unitPrice'];
        }

        try {
            $normalized = $this->validator->normalize(
                $selection
            );
        } catch (\InvalidArgumentException $exception) {
            throw new DomainException(
                'Invalid commercial selection.',
                409,
                $exception
            );
        }

        ksort($prices);

        return [
            'selection' => $normalized,
            'prices' => $prices,
        ];
    }

    private function date(mixed $value): ?DateTimeImmutable
    {
        if ($value instanceof Timestamp) {
            $value = $value->get();
        }

        return $value instanceof DateTimeInterface
            ? DateTimeImmutable::createFromInterface($value)
            : null;
    }
}