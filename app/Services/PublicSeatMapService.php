<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;

final class PublicSeatMapService
{
    public function __construct(
        private readonly FirestoreTransactionService $transactions,
        private readonly SeatMapCapacityService $capacity,
        private readonly SeatMapSeatIdentityService $identities
    ) {
    }

    public function read(
        FirestoreClient $firestore,
        string $eventId,
        string $resource,
        ?string $elementId = null
    ): array {
        try {
            return $this->transactions->run(
                $firestore,
                function (Transaction $tx) use (
                    $firestore,
                    $eventId,
                    $resource,
                    $elementId
                ): array {
                    $eventRef = $firestore
                        ->collection('events')
                        ->document($eventId);

                    $snapshot = $tx->snapshot($eventRef);

                    if (!$snapshot->exists()) {
                        $this->reject(404);
                    }

                    $event = $snapshot->data();

                    if (
                        ($event['status'] ?? null) !== 'published' ||
                        ($event['visibility'] ?? 'public') !== 'public' ||
                        ($event['isPrivate'] ?? false) !== false
                    ) {
                        $this->reject(404);
                    }

                    $sellerId = $event['sellerId'] ?? null;

                    if (
                        !is_string($sellerId) ||
                        $sellerId === ''
                    ) {
                        $this->reject(409);
                    }

                    $manifestSnapshot = $tx->snapshot(
                        $eventRef
                            ->collection('accessInventory')
                            ->document('current')
                    );

                    if (!$manifestSnapshot->exists()) {
                        $this->reject(404);
                    }

                    $manifest = $manifestSnapshot->data();

                    $revision = $manifest['mapRevision'] ?? null;

                    if (
                        ($manifest['schemaVersion'] ?? null) !== 1 ||
                        ($manifest['eventId'] ?? null) !== $eventId ||
                        ($manifest['sellerId'] ?? null) !== $sellerId ||
                        ($manifest['status'] ?? null) !== 'published' ||
                        ($manifest['salesEnabled'] ?? null) !== true ||
                        ($manifest['seatsGenerated'] ?? null) !== true ||
                        !is_int($revision) ||
                        $revision < 1 ||
                        !in_array(
                            $manifest['mode'] ?? null,
                            ['zones', 'numbered', 'mixed'],
                            true
                        )
                    ) {
                        $this->reject(404);
                    }

                    $mapSnapshot = $tx->snapshot(
                        $eventRef
                            ->collection('seatMaps')
                            ->document('published')
                    );

                    if (!$mapSnapshot->exists()) {
                        $this->reject(409);
                    }

                    $map = $mapSnapshot->data();

                    if (
                        ($map['schemaVersion'] ?? null) !== 1 ||
                        ($map['eventId'] ?? null) !== $eventId ||
                        ($map['sellerId'] ?? null) !== $sellerId ||
                        ($map['status'] ?? null) !== 'published' ||
                        ($map['revision'] ?? null) !== $revision ||
                        !is_string($map['documentJson'] ?? null)
                    ) {
                        $this->reject(409);
                    }

                    $geometry = json_decode(
                        $map['documentJson'],
                        true
                    );

                    if (
                        !is_array($geometry) ||
                        !is_array($geometry['elements'] ?? null) ||
                        !array_is_list($geometry['elements']) ||
                        ($map['elementCount'] ?? null) !==
                            count($geometry['elements'])
                    ) {
                        $this->reject(409);
                    }

                    $now = new DateTimeImmutable();

                    $eventStart = $this->date(
                        $event['date'] ?? null
                    );

                    $links = $manifest['ticketTypes'] ?? null;

                    if (
                        !is_array($links) ||
                        !array_is_list($links) ||
                        count($links) < 1 ||
                        count($links) > 100
                    ) {
                        $this->reject(409);
                    }

                    $types = [];
                    $elementsToType = [];
                    $usedCategories = [];

                    $totals = [
                        'total' => 0,
                        'general' => 0,
                        'numbered' => 0,
                    ];

                    foreach ($links as $link) {
                        if (!is_array($link)) {
                            $this->reject(409);
                        }

                        $typeId = $link['ticketTypeId'] ?? null;
                        $categoryId = $link['categoryId'] ?? null;

                        if (
                            !is_string($typeId) ||
                            !is_string($categoryId) ||
                            $typeId !== 'map_' . hash(
                                'sha256',
                                $categoryId
                            ) ||
                            isset($types[$typeId]) ||
                            isset($usedCategories[$categoryId]) ||
                            ($link['status'] ?? null) !== 'active' ||
                            ($link['currency'] ?? null) !== 'MXN' ||
                            !is_array($link['elementIds'] ?? null)
                        ) {
                            $this->reject(409);
                        }

                        $usedCategories[$categoryId] = true;

                        $ticketSnapshot = $tx->snapshot(
                            $eventRef
                                ->collection('ticketTypes')
                                ->document($typeId)
                        );

                        if (!$ticketSnapshot->exists()) {
                            $this->reject(409);
                        }

                        $ticket = $ticketSnapshot->data();

                        if (
                            ($ticket['source'] ?? null) !== 'seat_map' ||
                            ($ticket['eventId'] ?? null) !== $eventId ||
                            ($ticket['sellerId'] ?? null) !== $sellerId ||
                            ($ticket['mapRevision'] ?? null) !== $revision ||
                            ($ticket['accessCategoryId'] ?? null) !== $categoryId ||
                            ($ticket['status'] ?? null) !== 'active' ||
                            ($ticket['currency'] ?? null) !== 'MXN' ||
                            ($ticket['price'] ?? null) !==
                                ($link['price'] ?? null) ||
                            !is_int($ticket['price'] ?? null) ||
                            $ticket['price'] < 0 ||
                            $ticket['price'] > 10000000
                        ) {
                            $this->reject(409);
                        }

                        $counters = $this->capacity->counters(
                            $ticket
                        );

                        if (
                            $counters['capacity'] !==
                                ($link['capacity'] ?? null) ||
                            $counters['generalCapacity'] !==
                                ($link['general'] ?? null) ||
                            $counters['numberedCapacity'] !==
                                ($link['numbered'] ?? null)
                        ) {
                            $this->reject(409);
                        }

                        foreach ($link['elementIds'] as $id) {
                            if (
                                !is_string($id) ||
                                isset($elementsToType[$id])
                            ) {
                                $this->reject(409);
                            }

                            $elementsToType[$id] = $typeId;
                        }

                        $saleStart = $this->date(
                            $ticket['saleStartAt'] ?? null
                        );

                        $saleEnd = $this->date(
                            $ticket['saleEndAt'] ?? null
                        );

                        if (
                            $eventStart === null ||
                            $saleStart === null ||
                            $saleEnd === null ||
                            $saleStart >= $saleEnd ||
                            $saleEnd > $eventStart
                        ) {
                            $this->reject(409);
                        }

                        $generalAvailable =
                            $counters['generalCapacity'] -
                            $counters['generalSold'] -
                            $counters['generalReserved'];

                        $numberedAvailable =
                            $counters['numberedCapacity'] -
                            $counters['numberedSold'] -
                            $counters['numberedReserved'];

                        $saleStatus = match (true) {
                            $now >= $eventStart ||
                            $now >= $saleEnd => 'ended',

                            $now < $saleStart => 'upcoming',

                            $generalAvailable +
                            $numberedAvailable === 0 => 'sold_out',

                            default => 'available',
                        };

                        $types[$typeId] = [
                            'ticketTypeId' => $typeId,
                            'categoryId' => $categoryId,
                            'name' => $ticket['name'] ?? '',
                            'description' => $ticket['description'] ?? '',
                            'price' => $ticket['price'],
                            'currency' => 'MXN',
                            'capacity' => $counters['capacity'],

                            'generalCapacity' =>
                                $counters['generalCapacity'],

                            'numberedCapacity' =>
                                $counters['numberedCapacity'],

                            'generalAvailable' => $generalAvailable,

                            'numberedAvailable' => $numberedAvailable,

                            'available' =>
                                $generalAvailable +
                                $numberedAvailable,

                            'elementIds' => array_values(
                                $link['elementIds']
                            ),

                            'saleStartAt' => $saleStart->format(
                                DateTimeInterface::ATOM
                            ),

                            'saleEndAt' => $saleEnd->format(
                                DateTimeInterface::ATOM
                            ),

                            'saleStatus' => $saleStatus,

                            'canPurchase' =>
                                $saleStatus === 'available',
                        ];

                        $totals['total'] += $counters['capacity'];

                        $totals['general'] +=
                            $counters['generalCapacity'];

                        $totals['numbered'] +=
                            $counters['numberedCapacity'];
                    }

                    foreach ($totals as $key => $value) {
                        if (
                            ($manifest['capacity'][$key] ?? null)
                                !== $value
                        ) {
                            $this->reject(409);
                        }
                    }

                    $result = [
                        'code' => 200,
                        'eventId' => $eventId,
                        'source' => 'seat_map',
                        'mode' => $manifest['mode'],
                        'mapRevision' => $revision,
                        'salesEnabled' => true,
                        'capacity' => $totals,
                        'currency' => 'MXN',
                        'maxTickets' => 10,
                    ];

                    if ($resource === 'inventory') {
                        return array_merge($result, [
                            'ticketTypes' => array_values($types),
                        ]);
                    }

                    if ($resource === 'map') {
                        $publicElements = [];
                        $seen = [];

                        $allowedFields = array_flip([
                            'id',
                            'kind',
                            'name',
                            'x',
                            'y',
                            'width',
                            'height',
                            'rotation',
                            'color',
                            'capacity',
                            'rows',
                            'columns',
                            'accessCategory',
                            'shape',
                            'text',
                            'fontSize',
                            'curve',
                            'spacing',
                            'rowSpacing',
                            'seatSpacing',
                        ]);

                        foreach ($geometry['elements'] as $element) {
                            if (
                                !is_array($element) ||
                                !is_string($element['id'] ?? null) ||
                                isset($seen[$element['id']])
                            ) {
                                $this->reject(409);
                            }

                            $id = $element['id'];

                            $seen[$id] = true;

                            $public = array_intersect_key(
                                $element,
                                $allowedFields
                            );

                            foreach ($public as $field => $value) {
                                if (
                                    !is_scalar($value) &&
                                    $value !== null
                                ) {
                                    unset($public[$field]);
                                }
                            }

                            $public['ticketTypeId'] =
                                $elementsToType[$id] ?? null;

                            $publicElements[] = $public;
                        }

                        foreach (
                            array_keys($elementsToType) as $id
                        ) {
                            if (!isset($seen[$id])) {
                                $this->reject(409);
                            }
                        }

                        return array_merge($result, [
                            'map' => [
                                'width' => $geometry['width'],
                                'height' => $geometry['height'],
                                'elements' => $publicElements,
                            ],

                            'ticketTypes' => array_values($types),
                        ]);
                    }

                    if ($resource !== 'seats') {
                        $this->reject(404);
                    }

                    $section = null;

                    foreach ($geometry['elements'] as $element) {
                        if (
                            ($element['id'] ?? null) === $elementId &&
                            ($element['kind'] ?? null) === 'numbered'
                        ) {
                            $section = $element;
                            break;
                        }
                    }

                    if ($section === null) {
                        $this->reject(404);
                    }

                    $typeId = $elementsToType[$elementId] ?? null;

                    if (
                        $typeId === null ||
                        !isset($types[$typeId])
                    ) {
                        $this->reject(409);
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
                        $this->reject(409);
                    }

                    $expected = $rows * $columns;

                    $expectedSeats = [];

                    foreach (
                        $this->identities->generate(
                            $geometry,
                            $links
                        ) as $seat
                    ) {
                        if ($seat['elementId'] === $elementId) {
                            $expectedSeats[$seat['id']] = $seat;
                        }
                    }

                    if (count($expectedSeats) !== $expected) {
                        $this->reject(409);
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

                    foreach ($tx->runQuery($query) as $snapshot) {
                        if (!$snapshot->exists()) {
                            continue;
                        }

                        $id = $snapshot->id();

                        $seat = $snapshot->data();

                        if (!isset($expectedSeats[$id])) {
                            $this->reject(409);
                        }

                        $identity = $expectedSeats[$id];

                        foreach ($identity as $field => $value) {
                            if (($seat[$field] ?? null) !== $value) {
                                $this->reject(409);
                            }
                        }

                        $status = $seat['status'] ?? null;

                        if (
                            ($seat['schemaVersion'] ?? null) !== 1 ||
                            ($seat['eventId'] ?? null) !== $eventId ||
                            ($seat['mapRevision'] ?? null) !== $revision ||
                            ($seat['ticketTypeId'] ?? null) !== $typeId ||
                            !is_string($status) ||
                            !array_key_exists($status, $counts)
                        ) {
                            $this->reject(409);
                        }

                        $counts[$status]++;

                        $seats[] = [
                            'id' => $id,
                            'seatKey' => $identity['seatKey'],
                            'elementId' => $elementId,
                            'row' => $identity['row'],
                            'number' => $identity['number'],
                            'label' => $identity['label'],
                            'ticketTypeId' => $typeId,
                            'categoryId' => $identity['categoryId'],
                            'status' => $status,

                            'canSelect' =>
                                $status === 'available' &&
                                $types[$typeId]['canPurchase'],
                        ];

                        unset($expectedSeats[$id]);
                    }

                    if (
                        $expectedSeats !== [] ||
                        count($seats) !== $expected
                    ) {
                        $this->reject(409);
                    }

                    usort(
                        $seats,
                        static function (array $a, array $b): int {
                            return
                                strlen($a['row']) <=>
                                    strlen($b['row'])
                                ?: strcmp($a['row'], $b['row'])
                                ?: $a['number'] <=> $b['number'];
                        }
                    );

                    return array_merge($result, [
                        'elementId' => $elementId,
                        'sectionName' => $section['name'] ?? '',
                        'rows' => $rows,
                        'columns' => $columns,
                        'capacity' => $expected,
                        'counts' => $counts,
                        'ticketType' => $types[$typeId],
                        'seats' => $seats,
                    ]);
                }
            );
        } catch (DomainException $exception) {
            $code = $exception->getCode() === 404
                ? 404
                : 409;

            return [
                'code' => $code,
                'message' => $code === 404
                    ? 'Commercial event not available.'
                    : 'Commercial inventory is inconsistent.',
            ];
        }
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

    private function reject(int $code): never
    {
        throw new DomainException(
            'Commercial inventory not available.',
            $code
        );
    }
}