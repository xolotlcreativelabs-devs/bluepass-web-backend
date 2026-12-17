<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Validation\ValidationException;

final class SeatMapSeatIdentityService
{
    public function generate(
        array $document,
        array $ticketTypes
    ): array {
        $elements = $document['elements'] ?? null;

        if (!is_array($elements) || !array_is_list($elements)) {
            $this->invalid('Invalid seat map.');
        }

        $links = [];

        foreach ($ticketTypes as $ticket) {
            $ticketTypeId = $ticket['ticketTypeId'] ?? null;
            $categoryId = $ticket['categoryId'] ?? null;
            $elementIds = $ticket['elementIds'] ?? null;

            if (
                !is_string($ticketTypeId) ||
                !is_string($categoryId) ||
                !is_array($elementIds)
            ) {
                $this->invalid('Invalid ticket association.');
            }

            foreach ($elementIds as $elementId) {
                if (
                    !is_string($elementId) ||
                    isset($links[$elementId])
                ) {
                    $this->invalid('Duplicated element association.');
                }

                $links[$elementId] = [
                    'ticketTypeId' => $ticketTypeId,
                    'categoryId' => $categoryId,
                ];
            }
        }

        $seats = [];
        $used = [];
        $elementIds = [];

        foreach ($elements as $element) {
            $id = $element['id'] ?? null;

            if (
                !is_string($id) ||
                $id === '' ||
                isset($elementIds[$id])
            ) {
                $this->invalid('Invalid or duplicated element.');
            }

            $elementIds[$id] = true;

            if (($element['kind'] ?? null) !== 'numbered') {
                continue;
            }

            if (!isset($links[$id])) {
                $this->invalid('Numbered section without ticket type.');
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
                $this->invalid('Invalid seat distribution.');
            }

            if (count($seats) + ($rows * $columns) > 10000) {
                $this->invalid('Seat limit exceeded.');
            }

            for ($row = 0; $row < $rows; $row++) {
                $rowLabel = $this->rowLabel($row);

                for ($column = 1; $column <= $columns; $column++) {
                    $seatKey = $id . ':' . $rowLabel . ':' . $column;

                    $seatId = 'seat_' . hash(
                        'sha256',
                        $seatKey
                    );

                    if (isset($used[$seatId])) {
                        $this->invalid('Duplicated seat identity.');
                    }

                    $used[$seatId] = true;

                    $seats[] = [
                        'id' => $seatId,
                        'seatKey' => $seatKey,
                        'elementId' => $id,
                        'sectionName' => $element['name'] ?? '',
                        'row' => $rowLabel,
                        'number' => $column,
                        'label' => $rowLabel . $column,
                        'ticketTypeId' => $links[$id]['ticketTypeId'],
                        'categoryId' => $links[$id]['categoryId'],
                    ];
                }
            }
        }

        return $seats;
    }

    private function rowLabel(int $index): string
    {
        $label = '';

        do {
            $label = chr(65 + ($index % 26)) . $label;

            $index = intdiv($index, 26) - 1;

        } while ($index >= 0);

        return $label;
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages([
            'seats' => [$message],
        ]);
    }
}