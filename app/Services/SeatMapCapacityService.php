<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;

final class SeatMapCapacityService
{
    public function counters(array $ticket): array
    {
        $fields = [
            'capacity',
            'sold',
            'reserved',
            'generalCapacity',
            'numberedCapacity',
            'generalSold',
            'generalReserved',
            'numberedSold',
            'numberedReserved',
        ];

        $values = [];

        foreach ($fields as $field) {
            $value = $ticket[$field] ?? null;

            // Prepared inventory may not yet contain
            // the new detailed counters.

            if (
                $value === null &&
                in_array(
                    $field,
                    [
                        'generalSold',
                        'generalReserved',
                        'numberedSold',
                        'numberedReserved',
                    ],
                    true
                ) &&
                ($ticket['sold'] ?? null) === 0 &&
                ($ticket['reserved'] ?? null) === 0
            ) {
                $value = 0;
            }

            if (!is_int($value) || $value < 0) {
                throw new DomainException(
                    'Invalid commercial inventory counters.',
                    409
                );
            }

            $values[$field] = $value;
        }

        if (
            $values['capacity'] < 1 ||
            $values['capacity'] !==
                $values['generalCapacity'] +
                $values['numberedCapacity'] ||
            $values['sold'] !==
                $values['generalSold'] +
                $values['numberedSold'] ||
            $values['reserved'] !==
                $values['generalReserved'] +
                $values['numberedReserved'] ||
            $values['generalSold'] +
                $values['generalReserved'] >
                $values['generalCapacity'] ||
            $values['numberedSold'] +
                $values['numberedReserved'] >
                $values['numberedCapacity']
        ) {
            throw new DomainException(
                'Commercial inventory counters are inconsistent.',
                409
            );
        }

        return $values;
    }

    public function reserve(
        array $ticket,
        int $general,
        int $numbered
    ): array {
        $this->validateQuantity($general, $numbered);

        $values = $this->counters($ticket);

        $generalAvailable =
            $values['generalCapacity'] -
            $values['generalSold'] -
            $values['generalReserved'];

        $numberedAvailable =
            $values['numberedCapacity'] -
            $values['numberedSold'] -
            $values['numberedReserved'];

        if (
            $general > $generalAvailable ||
            $numbered > $numberedAvailable
        ) {
            throw new DomainException(
                'Insufficient inventory.',
                409
            );
        }

        $values['generalReserved'] += $general;
        $values['numberedReserved'] += $numbered;

        return $this->updates($values);
    }

    public function release(
        array $ticket,
        int $general,
        int $numbered
    ): array {
        $this->validateQuantity($general, $numbered);

        $values = $this->counters($ticket);

        if (
            $general > $values['generalReserved'] ||
            $numbered > $values['numberedReserved']
        ) {
            throw new DomainException(
                'Reserved inventory is insufficient.',
                409
            );
        }

        $values['generalReserved'] -= $general;
        $values['numberedReserved'] -= $numbered;

        return $this->updates($values);
    }

    public function sell(
        array $ticket,
        int $general,
        int $numbered
    ): array {
        $this->validateQuantity($general, $numbered);

        $values = $this->counters($ticket);

        if (
            $general > $values['generalReserved'] ||
            $numbered > $values['numberedReserved']
        ) {
            throw new DomainException(
                'Reserved inventory is insufficient.',
                409
            );
        }

        $values['generalReserved'] -= $general;
        $values['numberedReserved'] -= $numbered;

        $values['generalSold'] += $general;
        $values['numberedSold'] += $numbered;

        return $this->updates($values);
    }

    private function validateQuantity(
        int $general,
        int $numbered
    ): void {
        if (
            $general < 0 ||
            $numbered < 0 ||
            $general + $numbered < 1 ||
            $general + $numbered > 10
        ) {
            throw new DomainException(
                'Invalid ticket quantity.',
                422
            );
        }
    }

    private function updates(array $values): array
    {
        return [
            'generalReserved' => $values['generalReserved'],
            'numberedReserved' => $values['numberedReserved'],
            'generalSold' => $values['generalSold'],
            'numberedSold' => $values['numberedSold'],
            'reserved' =>
                $values['generalReserved'] +
                $values['numberedReserved'],
            'sold' =>
                $values['generalSold'] +
                $values['numberedSold'],
        ];
    }
}