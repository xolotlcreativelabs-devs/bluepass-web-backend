<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Google\Cloud\Core\Timestamp;
use InvalidArgumentException;

final class SeatMapOrderValidator
{
    public function __construct(
        private readonly SeatReservationValidator $validator
    ) {
    }

    public function validate(
        array $reservation,
        string $uid,
        string $eventId,
        array $input,
        DateTimeImmutable $now
    ): array {
        if (
            ($reservation['schemaVersion'] ?? null) !== 1 ||
            ($reservation['source'] ?? null) !== 'seat_map'
        ) {
            throw new DomainException(
                'Invalid commercial reservation.',
                409
            );
        }

        if (($reservation['userId'] ?? null) !== $uid) {
            throw new DomainException(
                'Reservation not authorized.',
                403
            );
        }

        if (
            ($reservation['eventId'] ?? null) !== $eventId ||
            ($reservation['status'] ?? null) !== 'active' ||
            ($reservation['currency'] ?? null) !== 'MXN' ||
            !is_int($reservation['mapRevision'] ?? null) ||
            $reservation['mapRevision'] < 1
        ) {
            throw new DomainException(
                'Reservation is not available.',
                409
            );
        }

        $expiration = $this->readDate(
            $reservation['expiresAt'] ?? null
        );

        if ($expiration === null || $now >= $expiration) {
            throw new DomainException(
                'Reservation has expired.',
                409
            );
        }

        try {
            $selection = $this->validator->normalize(
                $input['items'] ?? null
            );
        } catch (InvalidArgumentException $exception) {
            throw new DomainException(
                'Invalid ticket selection.',
                422,
                $exception
            );
        }

        $storedItems = [];
        $prices = [];

        foreach ($reservation['items'] ?? [] as $item) {
            if (
                !is_array($item) ||
                !is_string($item['ticketTypeId'] ?? null) ||
                !is_int($item['quantity'] ?? null) ||
                !is_array($item['seatIds'] ?? null) ||
                !is_int($item['generalQuantity'] ?? null) ||
                $item['generalQuantity'] !==
                    $item['quantity'] - count($item['seatIds']) ||
                !is_int($item['unitPrice'] ?? null) ||
                $item['unitPrice'] < 0 ||
                $item['unitPrice'] > 10000000 ||
                ($item['currency'] ?? null) !== 'MXN'
            ) {
                throw new DomainException(
                    'Invalid reservation items.',
                    409
                );
            }

            $typeId = $item['ticketTypeId'];

            if (isset($prices[$typeId])) {
                throw new DomainException(
                    'Duplicated reservation ticket type.',
                    409
                );
            }

            $prices[$typeId] = $item['unitPrice'];

            $storedItems[] = [
                'ticketTypeId' => $typeId,
                'quantity' => $item['quantity'],
                'seatIds' => $item['seatIds'],
            ];
        }

        try {
            $stored = $this->validator->normalize(
                $storedItems
            );
        } catch (InvalidArgumentException $exception) {
            throw new DomainException(
                'Reservation selection is inconsistent.',
                409,
                $exception
            );
        }

        if ($selection !== $stored) {
            throw new DomainException(
                'Selection does not match reservation.',
                409
            );
        }

        foreach (
            ['quantity', 'generalQuantity', 'numberedQuantity']
            as $field
        ) {
            if (
                ($reservation[$field] ?? null) !==
                $stored[$field]
            ) {
                throw new DomainException(
                    'Reservation totals are inconsistent.',
                    409
                );
            }
        }

        $items = [];

        foreach ($stored['items'] as $item) {
            $items[] = array_merge(
                $item,
                [
                    'unitPrice' =>
                        $prices[$item['ticketTypeId']],
                    'currency' => 'MXN',
                ]
            );
        }

        return [
            'items' => $items,
            'quantity' => $stored['quantity'],
            'generalQuantity' => $stored['generalQuantity'],
            'numberedQuantity' => $stored['numberedQuantity'],
            'mapRevision' => $reservation['mapRevision'],
            'currency' => 'MXN',
            'expiresAt' => $expiration,
        ];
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