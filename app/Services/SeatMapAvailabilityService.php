<?php

declare(strict_types=1);

namespace App\Services;

use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use RuntimeException;

final class SeatMapAvailabilityService
{
    public function __construct(
        private readonly FirestoreTransactionService $transactions
    ) {
    }

    public function seller(
        FirestoreClient $firestore,
        string $uid,
        string $eventId,
        string $elementId
    ): array {
        return $this->transactions->run(
            $firestore,
            function (Transaction $tx) use (
                $firestore,
                $uid,
                $eventId,
                $elementId
            ): array {
                $user = $tx->snapshot(
                    $firestore
                        ->collection('users')
                        ->document($uid)
                );

                if (
                    !$user->exists() ||
                    ($user->data()['authSubject'] ?? null) !== $uid ||
                    ($user->data()['role'] ?? null) !== 'seller' ||
                    ($user->data()['status'] ?? null) !== 'active'
                ) {
                    return $this->failure(403, 'Access denied.');
                }

                $eventRef = $firestore
                    ->collection('events')
                    ->document($eventId);

                $event = $tx->snapshot($eventRef);

                if (
                    !$event->exists() ||
                    ($event->data()['sellerId'] ?? null) !== $uid
                ) {
                    return $this->failure(404, 'Event not found.');
                }

                $inventory = $tx->snapshot(
                    $eventRef
                        ->collection('accessInventory')
                        ->document('current')
                );

                if (!$inventory->exists()) {
                    return $this->failure(
                        409,
                        'Commercial inventory is not generated.'
                    );
                }

                $data = $inventory->data();

                if (
                    ($data['schemaVersion'] ?? null) !== 1 ||
                    ($data['eventId'] ?? null) !== $eventId ||
                    ($data['sellerId'] ?? null) !== $uid ||
                    ($data['seatsGenerated'] ?? null) !== true
                ) {
                    return $this->failure(
                        409,
                        'Seat inventory is not ready.'
                    );
                }

                $revision = $data['mapRevision'] ?? null;

                if (!is_int($revision) || $revision < 1) {
                    return $this->failure(
                        409,
                        'Invalid map revision.'
                    );
                }

                $map = $tx->snapshot(
                    $eventRef
                        ->collection('seatMaps')
                        ->document('draft')
                );

                if (
                    !$map->exists() ||
                    ($map->data()['eventId'] ?? null) !== $eventId ||
                    ($map->data()['sellerId'] ?? null) !== $uid ||
                    ($map->data()['revision'] ?? null) !== $revision
                ) {
                    return $this->failure(
                        409,
                        'Map revision mismatch.'
                    );
                }

                $geometry = json_decode(
                    $map->data()['documentJson'] ?? '',
                    true
                );

                if (!is_array($geometry)) {
                    return $this->failure(409, 'Invalid seat map.');
                }

                $section = null;

                foreach ($geometry['elements'] ?? [] as $element) {
                    if (
                        ($element['id'] ?? null) === $elementId &&
                        ($element['kind'] ?? null) === 'numbered'
                    ) {
                        $section = $element;
                        break;
                    }
                }

                if ($section === null) {
                    return $this->failure(
                        404,
                        'Numbered section not found.'
                    );
                }

                $rows = $section['rows'] ?? null;
                $columns = $section['columns'] ?? null;

                if (
                    !is_int($rows) ||
                    !is_int($columns) ||
                    $rows < 1 ||
                    $rows > 30 ||
                    $columns < 1 ||
                    $columns > 40
                ) {
                    return $this->failure(
                        409,
                        'Invalid section capacity.'
                    );
                }

                $expected = $rows * $columns;

                $ticketTypeId = null;
                $categoryId = null;

                foreach ($data['ticketTypes'] ?? [] as $link) {
                    if (
                        in_array(
                            $elementId,
                            $link['elementIds'] ?? [],
                            true
                        )
                    ) {
                        if ($ticketTypeId !== null) {
                            return $this->failure(
                                409,
                                'Duplicated section association.'
                            );
                        }

                        $ticketTypeId = $link['ticketTypeId'] ?? null;
                        $categoryId = $link['categoryId'] ?? null;
                    }
                }

                if (
                    !is_string($ticketTypeId) ||
                    !is_string($categoryId)
                ) {
                    return $this->failure(
                        409,
                        'Section ticket association is missing.'
                    );
                }

                $ticket = $tx->snapshot(
                    $eventRef
                        ->collection('ticketTypes')
                        ->document($ticketTypeId)
                );

                if (
                    !$ticket->exists() ||
                    ($ticket->data()['source'] ?? null) !== 'seat_map' ||
                    ($ticket->data()['mapRevision'] ?? null) !== $revision ||
                    ($ticket->data()['accessCategoryId'] ?? null) !== $categoryId
                ) {
                    return $this->failure(
                        409,
                        'Section ticket inventory is inconsistent.'
                    );
                }

                $query = $eventRef
                    ->collection('seats')
                    ->where('elementId', '=', $elementId)
                    ->limit($expected + 1);

                $seats = [];

                $counts = [
                    'available' => 0,
                    'reserved' => 0,
                    'sold' => 0,
                    'blocked' => 0,
                ];

                $usedKeys = [];

                foreach ($tx->runQuery($query) as $snapshot) {
                    if (!$snapshot->exists()) {
                        continue;
                    }

                    $seat = $snapshot->data();

                    $status = $seat['status'] ?? null;
                    $seatKey = $seat['seatKey'] ?? null;
                    $row = $seat['row'] ?? null;
                    $number = $seat['number'] ?? null;

                    if (
                        ($seat['eventId'] ?? null) !== $eventId ||
                        ($seat['elementId'] ?? null) !== $elementId ||
                        ($seat['mapRevision'] ?? null) !== $revision ||
                        ($seat['ticketTypeId'] ?? null) !== $ticketTypeId ||
                        ($seat['categoryId'] ?? null) !== $categoryId ||
                        !is_string($status) ||
                        !array_key_exists($status, $counts) ||
                        !is_string($seatKey) ||
                        isset($usedKeys[$seatKey]) ||
                        !is_string($row) ||
                        !preg_match('/^[A-Z]{1,2}$/D', $row) ||
                        !is_int($number) ||
                        $number < 1 ||
                        $number > $columns ||
                        $seatKey !== $elementId . ':' . $row . ':' . $number ||
                        $snapshot->id() !== 'seat_' . hash('sha256', $seatKey)
                    ) {
                        throw new RuntimeException(
                            'Invalid seat inventory.'
                        );
                    }

                    $rowIndex = 0;

                    foreach (str_split($row) as $letter) {
                        $rowIndex =
                            $rowIndex * 26 +
                            ord($letter) - 64;
                    }

                    if ($rowIndex < 1 || $rowIndex > $rows) {
                        throw new RuntimeException(
                            'Invalid seat row.'
                        );
                    }

                    $usedKeys[$seatKey] = true;

                    $counts[$status]++;

                    // Never expose reservation or buyer identifiers.
                    $seats[] = [
                        'id' => $snapshot->id(),
                        'seatKey' => $seatKey,
                        'elementId' => $elementId,
                        'row' => $row,
                        'number' => $number,
                        'label' => $row . $number,
                        'ticketTypeId' => $ticketTypeId,
                        'categoryId' => $categoryId,
                        'status' => $status,
                    ];
                }

                if (count($seats) !== $expected) {
                    return $this->failure(
                        409,
                        'Section inventory is incomplete.'
                    );
                }

                usort(
                    $seats,
                    static function (array $a, array $b): int {
                        $rowLength = strlen($a['row'])
                            <=> strlen($b['row']);

                        if ($rowLength !== 0) {
                            return $rowLength;
                        }

                        $rowComparison = strcmp(
                            $a['row'],
                            $b['row']
                        );

                        return $rowComparison !== 0
                            ? $rowComparison
                            : $a['number'] <=> $b['number'];
                    }
                );

                return [
                    'code' => 200,
                    'eventId' => $eventId,
                    'elementId' => $elementId,
                    'mapRevision' => $revision,
                    'sectionName' => $section['name'] ?? '',
                    'rows' => $rows,
                    'columns' => $columns,
                    'capacity' => $expected,
                    'counts' => $counts,
                    'salesEnabled' =>
                        ($data['salesEnabled'] ?? false) === true &&
                        ($event->data()['status'] ?? null) === 'published',
                    'seats' => $seats,
                ];
            }
        );
    }

    private function failure(
        int $code,
        string $message
    ): array {
        return [
            'code' => $code,
            'message' => $message,
        ];
    }
}