<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;

final class CommercialInventoryPresenter
{
    public function format(array $ticket): array
    {
        if (($ticket['source'] ?? null) !== 'seat_map') {
            return [];
        }

        $revision = $ticket['mapRevision'] ?? null;

        if (
            ($ticket['schemaVersion'] ?? null) !== 1 ||
            !is_int($revision) ||
            $revision < 1
        ) {
            throw new DomainException(
                'Commercial inventory metadata is inconsistent.'
            );
        }

        $result = [
            'source' => 'seat_map',
            'mapRevision' => $revision,
        ];

        foreach (
            [
                'capacity',
                'sold',
                'reserved',
                'generalCapacity',
                'generalSold',
                'generalReserved',
                'numberedCapacity',
                'numberedSold',
                'numberedReserved',
            ] as $field
        ) {
            $value = $ticket[$field] ?? null;

            if (!is_int($value) || $value < 0) {
                throw new DomainException(
                    'Invalid commercial inventory counter.'
                );
            }

            $result[$field] = $value;
        }

        foreach (['general', 'numbered'] as $kind) {
            $capacity = $result[$kind . 'Capacity'];
            $sold = $result[$kind . 'Sold'];
            $reserved = $result[$kind . 'Reserved'];

            if (
                $sold > $capacity ||
                $reserved > $capacity - $sold
            ) {
                throw new DomainException(
                    'Commercial inventory exceeds capacity.'
                );
            }

            $result[$kind . 'Available'] =
                $capacity - $sold - $reserved;
        }

        foreach (['Capacity', 'Sold', 'Reserved'] as $field) {
            $total = $result[lcfirst($field)];

            $general = $result['general' . $field];
            $numbered = $result['numbered' . $field];

            if (
                $general > $total ||
                $numbered !== $total - $general
            ) {
                throw new DomainException(
                    'Commercial inventory totals do not match.'
                );
            }
        }

        unset(
            $result['capacity'],
            $result['sold'],
            $result['reserved']
        );

        return $result;
    }
}