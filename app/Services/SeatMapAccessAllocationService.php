<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;

final class SeatMapAccessAllocationService
{
    private const CATEGORIES = [
        'general',
        'vip',
        'preferente',
        'custom',
    ];

    public function calculate(array $document): array
    {
        $elements = $document['elements'] ?? null;

        if (!is_array($elements) || !array_is_list($elements)) {
            $this->invalid('Croquis invalido.');
        }

        if (count($elements) > 100) {
            $this->invalid('Demasiados elementos.');
        }

        $allocations = [];

        $unassigned = [];

        $ids = [];

        $total = 0;

        $general = 0;

        $numbered = 0;

        foreach ($elements as $element) {
            if (!is_array($element)) {
                $this->invalid('Elemento invalido.');
            }

            $kind = $element['kind'] ?? null;

            $id = $element['id'] ?? null;

            if (
                !is_string($id) ||
                $id === '' ||
                isset($ids[$id])
            ) {
                $this->invalid('Identificador invalido o duplicado.');
            }

            $ids[$id] = true;

            if (!in_array(
                $kind,
                [
                    'stage',
                    'general',
                    'numbered',
                    'aisle',
                    'entrance',
                ],
                true
            )) {
                $this->invalid('Tipo de elemento no admitido.');
            }

            if (!in_array(
                $kind,
                ['general', 'numbered'],
                true
            )) {
                continue;
            }

            $capacity = $this->capacity($element);

            if ($capacity <= 0) {
                continue;
            }

            $total += $capacity;

            if ($kind === 'general') {
                $general += $capacity;
            } else {
                $numbered += $capacity;
            }

            if ($numbered > 10000) {
                $this->invalid('Se excede el limite de asientos.');
            }

            $category = $element['accessCategory'] ?? null;

            if (!in_array(
                $category,
                self::CATEGORIES,
                true
            )) {
                $unassigned[] = $id;

                continue;
            }

            $name = match ($category) {
                'general' => 'General',
                'vip' => 'VIP',
                'preferente' => 'Preferente',
                default => $this->customName($element),
            };

            if ($name === '') {
                $unassigned[] = $id;

                continue;
            }

            $key = $category === 'custom'
                ? 'custom:' . $this->normalizeName($name)
                : $category;

            if ($key === 'custom:') {
                $unassigned[] = $id;

                continue;
            }

            if (!isset($allocations[$key])) {
                $allocations[$key] = [
                    'categoryId' => $key,
                    'category' => $category === 'custom'
                        ? 'otro'
                        : $category,
                    'name' => $name,
                    'capacity' => 0,
                    'general' => 0,
                    'numbered' => 0,
                    'elementIds' => [],
                ];
            }

            $allocations[$key]['capacity'] += $capacity;

            $allocations[$key][$kind] += $capacity;

            $allocations[$key]['elementIds'][] = $id;
        }

        return [
            'allocations' => array_values($allocations),
            'unassigned' => $unassigned,
            'total' => $total,
            'general' => $general,
            'numbered' => $numbered,
        ];
    }

    private function capacity(array $element): int
    {
        if ($element['kind'] === 'general') {
            $capacity = $element['capacity'] ?? null;

            if (
                !is_int($capacity) ||
                $capacity < 0 ||
                $capacity > 100000
            ) {
                $this->invalid('Capacidad general invalida.');
            }

            return $capacity;
        }

        $rows = $element['rows'] ?? null;

        $columns = $element['columns'] ?? null;

        if (
            !is_int($rows) ||
            !is_int($columns) ||
            $rows < 1 ||
            $rows > 30 ||
            $columns < 1 ||
            $columns > 40
        ) {
            $this->invalid('Distribucion numerada invalida.');
        }

        return $rows * $columns;
    }

    private function customName(array $element): string
    {
        $name = $element['accessName'] ?? '';

        if (!is_string($name)) {
            $this->invalid('Nombre de categoria invalido.');
        }

        $name = preg_replace('/\s+/u', ' ', trim($name));

        if (!is_string($name) || mb_strlen($name) > 80) {
            $this->invalid('Nombre de categoria invalido.');
        }

        return $name;
    }

    private function normalizeName(string $name): string
    {
        return mb_strtolower(
            Str::ascii($name),
            'UTF-8'
        );
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages([
            'document' => [$message],
        ]);
    }
}