<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\DocumentReference;
use Google\Cloud\Firestore\Transaction;
use Illuminate\Validation\ValidationException;

final class SeatMapPublicationService
{
    public function __construct(
        private readonly SeatMapCommercialValidator $commercial,
        private readonly SeatMapSeatIdentityService $identities,
        private readonly SeatMapCapacityService $capacity
    ) {
    }

    public function preparePublication(
        Transaction $tx,
        DocumentReference $eventRef,
        array $event,
        DateTimeImmutable $now
    ): array {
        $eventId = $eventRef->id();
        $sellerId = $event['sellerId'] ?? null;
        $currentStatus = $event['status'] ?? null;

        if (
            !$this->validId($sellerId) ||
            !in_array(
                $currentStatus,
                ['draft', 'unpublished'],
                true
            )
        ) {
            $this->reject('Invalid event publication state.');
        }

        $firstPublication = $currentStatus === 'draft';

        $start = $this->date($event['date'] ?? null);
        $end = $this->date($event['endAt'] ?? null);

        if (
            $start === null ||
            $end === null ||
            $start <= $now ||
            $end <= $start
        ) {
            $this->reject('Invalid event dates.');
        }

        foreach ([
            'name' => [3, 150],
            'description' => [10, 5000],
            'category' => [2, 80],
            'venue' => [3, 250],
        ] as $field => [$min, $max]) {
            $value = $event[$field] ?? null;

            if (
                !is_string($value) ||
                mb_strlen(trim($value)) < $min ||
                mb_strlen(trim($value)) > $max
            ) {
                $this->reject(
                    'Incomplete event information: ' . $field
                );
            }
        }

        if (
            !is_string($event['imageUrl'] ?? null) ||
            trim($event['imageUrl']) === ''
        ) {
            $this->reject('Event cover is required.');
        }

        if (
            ($event['isPrivate'] ?? false) === true ||
            ($event['visibility'] ?? 'public') !== 'public'
        ) {
            $this->reject(
                'Private commercial events are not supported yet.'
            );
        }

        $setupRef = $eventRef
            ->collection('setup')
            ->document('draft');

        $mapRef = $eventRef
            ->collection('seatMaps')
            ->document('draft');

        $publishedRef = $eventRef
            ->collection('seatMaps')
            ->document('published');

        $configRef = $eventRef
            ->collection('accessConfigurations')
            ->document('draft');

        $manifestRef = $eventRef
            ->collection('accessInventory')
            ->document('current');

        $progressRef = $eventRef
            ->collection('seatGeneration')
            ->document('current');

        $setup = $this->read($tx, $setupRef);
        $map = $this->read($tx, $mapRef);
        $configuration = $this->read($tx, $configRef);
        $manifest = $this->read($tx, $manifestRef);
        $progress = $this->read($tx, $progressRef);

        $publishedSnapshot = $tx->snapshot($publishedRef);

        foreach (
            [$setup, $map, $configuration, $manifest, $progress]
            as $document
        ) {
            if (
                ($document['schemaVersion'] ?? null) !== 1 ||
                ($document['eventId'] ?? null) !== $eventId ||
                ($document['sellerId'] ?? null) !== $sellerId
            ) {
                $this->reject(
                    'Commercial document ownership mismatch.'
                );
            }
        }

        $mode = $setup['mode'] ?? null;
        $revision = $map['revision'] ?? null;

        if (
            !in_array(
                $mode,
                ['zones', 'numbered', 'mixed'],
                true
            ) ||
            ($setup['layout'] ?? null) !== 'map' ||
            ($setup['status'] ?? null) !== 'draft' ||
            ($map['status'] ?? null) !== 'draft' ||
            ($configuration['status'] ?? null) !== 'draft' ||
            ($configuration['mode'] ?? null) !== $mode ||
            ($manifest['mode'] ?? null) !== $mode ||
            !is_int($revision) ||
            $revision < 1 ||
            !is_int($setup['revision'] ?? null) ||
            $setup['revision'] < 1 ||
            !is_int($configuration['revision'] ?? null) ||
            $configuration['revision'] < 1 ||
            ($setup['mapRevision'] ?? null) !== $revision ||
            ($configuration['mapRevision'] ?? null) !== $revision ||
            ($manifest['mapRevision'] ?? null) !== $revision ||
            ($progress['mapRevision'] ?? null) !== $revision ||
            ($manifest['setupRevision'] ?? null) !==
                $setup['revision'] ||
            ($manifest['configurationRevision'] ?? null) !==
                $configuration['revision'] ||
            ($configuration['inventoryGenerated'] ?? null) !== true ||
            ($configuration['currency'] ?? null) !== 'MXN' ||
            ($manifest['seatsGenerated'] ?? null) !== true ||
            ($manifest['salesEnabled'] ?? null) !== false ||
            ($progress['status'] ?? null) !== 'completed'
        ) {
            $this->reject(
                'Commercial inventory is incomplete or outdated.'
            );
        }

        $expectedManifestStatus = $firstPublication
            ? 'ready'
            : 'published';

        if (
            ($manifest['status'] ?? null) !==
                $expectedManifestStatus
        ) {
            $this->reject('Invalid commercial inventory state.');
        }

        if (!is_string($map['documentJson'] ?? null)) {
            $this->reject('Invalid saved seat map.');
        }

        $geometry = json_decode(
            $map['documentJson'],
            true
        );

        if (
            !is_array($geometry) ||
            json_last_error() !== JSON_ERROR_NONE
        ) {
            $this->reject('Invalid saved seat map.');
        }

        if (
            !is_array($geometry['elements'] ?? null) ||
            ($map['elementCount'] ?? null) !==
                count($geometry['elements'])
        ) {
            $this->reject('Invalid map element count.');
        }

        $categories = $configuration['categories'] ?? null;

        if (
            !is_array($categories) ||
            !array_is_list($categories) ||
            count($categories) < 1 ||
            count($categories) > 100
        ) {
            $this->reject('Invalid commercial categories.');
        }

        $prices = [];

        foreach ($categories as $category) {
            if (
                !is_array($category) ||
                !is_string($category['categoryId'] ?? null) ||
                !is_int($category['price'] ?? null) ||
                !is_string($category['saleStartAt'] ?? null) ||
                !is_string($category['saleEndAt'] ?? null)
            ) {
                $this->reject(
                    'Incomplete commercial price configuration.'
                );
            }

            $prices[] = [
                'categoryId' => $category['categoryId'],
                'price' => $category['price'],
                'description' => $category['description'] ?? '',
                'saleStartAt' => $category['saleStartAt'],
                'saleEndAt' => $category['saleEndAt'],
            ];
        }

        try {
            $validated = $this->commercial->validate(
                [
                    'revision' => 0,
                    'mapRevision' => $revision,
                    'mode' => $mode,
                    'prices' => $prices,
                ],
                $geometry,
                $event
            );
        } catch (ValidationException $exception) {
            throw new DomainException(
                'Commercial configuration is invalid.',
                409,
                $exception
            );
        }

        $capacityLimit = $setup['capacityLimit'] ?? null;

        if (
            $capacityLimit !== null &&
            (
                !is_int($capacityLimit) ||
                $capacityLimit < 1 ||
                $capacityLimit > 1000000 ||
                $validated['capacity']['total'] !== $capacityLimit
            )
        ) {
            $this->reject(
                'Event capacity does not match commercial inventory.'
            );
        }

        if (
            ($manifest['capacity'] ?? null) !=
                $validated['capacity'] ||
            ($configuration['capacity'] ?? null) !=
                $validated['capacity']
        ) {
            $this->reject('Commercial capacity mismatch.');
        }

        $links = $manifest['ticketTypes'] ?? null;

        if (
            !is_array($links) ||
            !array_is_list($links) ||
            count($links) !== count($validated['categories'])
        ) {
            $this->reject('Invalid commercial ticket links.');
        }

        $categoriesById = [];

        foreach ($validated['categories'] as $category) {
            $categoriesById[$category['categoryId']] =
                $category;
        }

        $ticketUpdates = [];
        $publishedLinks = [];
        $usedTypes = [];
        $usedCategories = [];
        $inventoryCounters = [];

        foreach ($links as $link) {
            $categoryId = $link['categoryId'] ?? null;
            $typeId = $link['ticketTypeId'] ?? null;

            if (
                !is_string($categoryId) ||
                !$this->validId($typeId) ||
                !isset($categoriesById[$categoryId]) ||
                isset($usedTypes[$typeId]) ||
                isset($usedCategories[$categoryId]) ||
                $typeId !== 'map_' . hash(
                    'sha256',
                    $categoryId
                )
            ) {
                $this->reject('Invalid commercial association.');
            }

            $usedTypes[$typeId] = true;
            $usedCategories[$categoryId] = true;

            $category = $categoriesById[$categoryId];

            foreach (
                [
                    'name',
                    'capacity',
                    'general',
                    'numbered',
                    'elementIds',
                    'price',
                ] as $field
            ) {
                if (
                    ($link[$field] ?? null) !==
                        $category[$field]
                ) {
                    $this->reject(
                        'Commercial category mismatch.'
                    );
                }
            }

            if (
                ($link['currency'] ?? null) !== 'MXN' ||
                ($link['status'] ?? null) !== 'inactive'
            ) {
                $this->reject(
                    'Invalid commercial ticket link status.'
                );
            }

            $ticketRef = $eventRef
                ->collection('ticketTypes')
                ->document($typeId);

            $ticket = $this->read($tx, $ticketRef);

            if (
                ($ticket['eventId'] ?? null) !== $eventId ||
                ($ticket['sellerId'] ?? null) !== $sellerId ||
                ($ticket['source'] ?? null) !== 'seat_map' ||
                ($ticket['accessMode'] ?? null) !== $mode ||
                ($ticket['mapRevision'] ?? null) !== $revision ||
                ($ticket['accessCategoryId'] ?? null) !== $categoryId ||
                ($ticket['status'] ?? null) !== 'inactive' ||
                ($ticket['currency'] ?? null) !== 'MXN' ||
                ($ticket['price'] ?? null) !== $category['price'] ||
                ($ticket['name'] ?? null) !== $category['name'] ||
                ($ticket['category'] ?? null) !== $category['category'] ||
                ($ticket['description'] ?? null) !==
                    $category['description'] ||
                ($ticket['capacity'] ?? null) !==
                    $category['capacity'] ||
                ($ticket['generalCapacity'] ?? null) !==
                    $category['general'] ||
                ($ticket['numberedCapacity'] ?? null) !==
                    $category['numbered']
            ) {
                $this->reject(
                    'Commercial ticket inventory mismatch.'
                );
            }

            $saleStart = $this->date(
                $ticket['saleStartAt'] ?? null
            );

            $saleEnd = $this->date(
                $ticket['saleEndAt'] ?? null
            );

            if (
                $saleStart === null ||
                $saleEnd === null ||
                $saleStart != new DateTimeImmutable(
                    $category['saleStartAt']
                ) ||
                $saleEnd != new DateTimeImmutable(
                    $category['saleEndAt']
                ) ||
                $saleEnd <= $now ||
                $saleStart >= $saleEnd ||
                $saleEnd > $start
            ) {
                $this->reject('Invalid commercial sale period.');
            }

            try {
                $counters = $this->capacity->counters(
                    $ticket
                );
            } catch (\InvalidArgumentException $exception) {
                throw new DomainException(
                    'Invalid commercial inventory counters.',
                    409,
                    $exception
                );
            }

            if (
                $firstPublication &&
                (
                    $counters['sold'] !== 0 ||
                    $counters['reserved'] !== 0
                )
            ) {
                $this->reject(
                    'Draft inventory already contains sales.'
                );
            }

            $inventoryCounters[$typeId] = $counters;

            $ticketUpdates[] = $ticketRef;

            $link['status'] = 'active';

            $publishedLinks[] = $link;
        }

        // Reject ticket types outside the generated manifest.

        $foundTypes = [];

        foreach (
            $tx->runQuery(
                $eventRef
                    ->collection('ticketTypes')
                    ->limit(101)
            ) as $snapshot
        ) {
            if (!$snapshot->exists()) {
                continue;
            }

            if (!isset($usedTypes[$snapshot->id()])) {
                $this->reject(
                    'Unexpected ticket type in commercial event.'
                );
            }

            $foundTypes[$snapshot->id()] = true;
        }

        if (count($foundTypes) !== count($usedTypes)) {
            $this->reject('Commercial ticket inventory incomplete.');
        }

        try {
            $expectedSeats = $this->identities->generate(
                $geometry,
                $links
            );
        } catch (ValidationException $exception) {
            throw new DomainException(
                'Invalid commercial seat geometry.',
                409,
                $exception
            );
        }

        $totalSeats = count($expectedSeats);

        if (
            $totalSeats !== $manifest['capacity']['numbered'] ||
            ($progress['total'] ?? null) !== $totalSeats ||
            ($progress['processed'] ?? null) !== $totalSeats
        ) {
            $this->reject('Seat generation is incomplete.');
        }

        $expectedById = [];

        foreach ($expectedSeats as $seat) {
            $expectedById[$seat['id']] = $seat;
        }

        $seatCounts = [];

        foreach (
            $tx->runQuery(
                $eventRef
                    ->collection('seats')
                    ->limit($totalSeats + 1)
            ) as $snapshot
        ) {
            if (!$snapshot->exists()) {
                continue;
            }

            $seatId = $snapshot->id();

            if (!isset($expectedById[$seatId])) {
                $this->reject('Unexpected commercial seat.');
            }

            $expected = $expectedById[$seatId];
            $seat = $snapshot->data();

            foreach ($expected as $field => $value) {
                if (($seat[$field] ?? null) !== $value) {
                    $this->reject('Seat identity mismatch.');
                }
            }

            $status = $seat['status'] ?? null;

            if (
                ($seat['schemaVersion'] ?? null) !== 1 ||
                ($seat['eventId'] ?? null) !== $eventId ||
                ($seat['mapRevision'] ?? null) !== $revision ||
                !in_array(
                    $status,
                    ['available', 'reserved', 'sold'],
                    true
                ) ||
                ($firstPublication && $status !== 'available')
            ) {
                $this->reject('Invalid commercial seat state.');
            }

            if ($status === 'available') {
                if (
                    ($seat['reservationId'] ?? null) !== null ||
                    ($seat['orderId'] ?? null) !== null ||
                    ($seat['reservedUntil'] ?? null) !== null
                ) {
                    $this->reject(
                        'Available seat has commercial references.'
                    );
                }
            } elseif ($status === 'reserved') {
                if (
                    !$this->validId(
                        $seat['reservationId'] ?? null
                    ) ||
                    ($seat['orderId'] ?? null) !== null ||
                    $this->date(
                        $seat['reservedUntil'] ?? null
                    ) === null
                ) {
                    $this->reject('Invalid reserved seat.');
                }
            } elseif ($status === 'sold') {
                if (
                    !$this->validId(
                        $seat['reservationId'] ?? null
                    ) ||
                    !$this->validId(
                        $seat['orderId'] ?? null
                    ) ||
                    ($seat['reservedUntil'] ?? null) !== null
                ) {
                    $this->reject('Invalid sold seat.');
                }
            }

            $typeId = $seat['ticketTypeId'];

            $seatCounts[$typeId][$status] =
                ($seatCounts[$typeId][$status] ?? 0) + 1;

            unset($expectedById[$seatId]);
        }

        if ($expectedById !== []) {
            $this->reject('Missing generated seats.');
        }

        foreach ($inventoryCounters as $typeId => $counters) {
            $counts = $seatCounts[$typeId] ?? [];

            if (
                ($counts['sold'] ?? 0) !==
                    $counters['numberedSold'] ||
                ($counts['reserved'] ?? 0) !==
                    $counters['numberedReserved'] ||
                ($counts['available'] ?? 0) !==
                    $counters['numberedCapacity'] -
                    $counters['numberedSold'] -
                    $counters['numberedReserved']
            ) {
                $this->reject(
                    'Seat availability and inventory mismatch.'
                );
            }
        }

        if ($firstPublication) {
            if ($publishedSnapshot->exists()) {
                $this->reject(
                    'Unexpected published seat map.'
                );
            }
        } else {
            if (!$publishedSnapshot->exists()) {
                $this->reject(
                    'Published seat map is missing.'
                );
            }

            $published = $publishedSnapshot->data();

            foreach ([
                'schemaVersion',
                'eventId',
                'sellerId',
                'revision',
                'documentJson',
                'elementCount',
            ] as $field) {
                if (
                    ($published[$field] ?? null) !==
                        ($map[$field] ?? null)
                ) {
                    $this->reject(
                        'Published seat map was modified.'
                    );
                }
            }

            if (($published['status'] ?? null) !== 'published') {
                $this->reject('Invalid published map status.');
            }
        }

        // No writes have been performed.

        $publishedMap = [
            'schemaVersion' => 1,
            'eventId' => $eventId,
            'sellerId' => $sellerId,
            'status' => 'published',
            'revision' => $revision,
            'documentJson' => $map['documentJson'],
            'elementCount' => $map['elementCount'],
            'createdAt' => new Timestamp($now),
            'updatedAt' => new Timestamp($now),
        ];

        return [
            'eventId' => $eventId,
            'mapRevision' => $revision,
            'firstPublication' => $firstPublication,
            'publishedReference' => $publishedRef,
            'publishedMap' => $publishedMap,
            'manifestReference' => $manifestRef,
            'ticketReferences' => $ticketUpdates,
            'ticketTypes' => $publishedLinks,
            'capacity' => $manifest['capacity'],
        ];
    }

    public function applyPublication(
        Transaction $tx,
        array $prepared,
        DateTimeImmutable $now
    ): void {
        $timestamp = new Timestamp($now);

        if ($prepared['firstPublication']) {
            $tx->create(
                $prepared['publishedReference'],
                $prepared['publishedMap']
            );
        }

        foreach ($prepared['ticketReferences'] as $reference) {
            $tx->update($reference, [
                [
                    'path' => 'status',
                    'value' => 'active',
                ],
                [
                    'path' => 'updatedAt',
                    'value' => $timestamp,
                ],
            ]);
        }

        $tx->update(
            $prepared['manifestReference'],
            [
                [
                    'path' => 'status',
                    'value' => 'published',
                ],
                [
                    'path' => 'salesEnabled',
                    'value' => true,
                ],
                [
                    'path' => 'ticketTypes',
                    'value' => $prepared['ticketTypes'],
                ],
                [
                    'path' => 'updatedAt',
                    'value' => $timestamp,
                ],
            ]
        );
    }

    public function prepareSuspension(
        Transaction $tx,
        DocumentReference $eventRef,
        array $event,
        string $targetStatus = 'unpublished'
    ): array {

        // BLUEPASS_ACTIVE_RESERVATION_PROTECTION

        if (!in_array(
            $targetStatus,
            ['unpublished', 'cancelled'],
            true
        )) {
            $this->reject('Invalid commercial suspension target.');
        }
        $manifestRef = $eventRef
            ->collection('accessInventory')
            ->document('current');

        $manifest = $this->read(
            $tx,
            $manifestRef
        );

        if (
            ($event['status'] ?? null) !== 'published' ||
            ($manifest['schemaVersion'] ?? null) !== 1 ||
            ($manifest['eventId'] ?? null) !== $eventRef->id() ||
            ($manifest['sellerId'] ?? null) !==
                ($event['sellerId'] ?? null) ||
            ($manifest['status'] ?? null) !== 'published' ||
            ($manifest['salesEnabled'] ?? null) !== true ||
            ($manifest['seatsGenerated'] ?? null) !== true ||
            !is_int($manifest['mapRevision'] ?? null) ||
            !is_array($manifest['ticketTypes'] ?? null) ||
            count($manifest['ticketTypes']) < 1 ||
            count($manifest['ticketTypes']) > 100
        ) {
            $this->reject(
                'Invalid commercial suspension state.'
            );
        }

        $references = [];
        $links = [];
        $used = [];

        foreach ($manifest['ticketTypes'] as $link) {
            $id = $link['ticketTypeId'] ?? null;

            if (
                !$this->validId($id) ||
                isset($used[$id]) ||
                ($link['status'] ?? null) !== 'active'
            ) {
                $this->reject('Invalid commercial ticket link.');
            }

            $used[$id] = true;

            $reference = $eventRef
                ->collection('ticketTypes')
                ->document($id);

            $ticket = $this->read($tx, $reference);

            if (
                ($ticket['source'] ?? null) !== 'seat_map' ||
                ($ticket['eventId'] ?? null) !== $eventRef->id() ||
                ($ticket['sellerId'] ?? null) !==
                    $event['sellerId'] ||
                ($ticket['mapRevision'] ?? null) !==
                    $manifest['mapRevision'] ||
                ($ticket['status'] ?? null) !== 'active' ||
                ($ticket['accessCategoryId'] ?? null) !==
                    ($link['categoryId'] ?? null)
            ) {
                $this->reject(
                    'Invalid commercial ticket inventory.'
                );
            }

            try {
                $counters = $this->capacity->counters(
                    $ticket
                );
            } catch (\InvalidArgumentException $exception) {
                throw new DomainException(
                    'Invalid commercial inventory counters.',
                    409,
                    $exception
                );
            }

            if ($counters['reserved'] > 0) {
                $this->reject(
                    'Commercial inventory contains active or unreleased reservations.'
                );
            }

            if (
                $targetStatus === 'cancelled' &&
                $counters['sold'] > 0
            ) {
                $this->reject(
                    'Paid commercial orders require reconciliation before cancellation.'
                );
            }

            $references[] = $reference;

            $link['status'] = 'inactive';

            $links[] = $link;
        }

        return [
            'manifestReference' => $manifestRef,
            'ticketReferences' => $references,
            'ticketTypes' => $links,
        ];
    }

    public function applySuspension(
        Transaction $tx,
        array $prepared,
        DateTimeImmutable $now
    ): void {
        $timestamp = new Timestamp($now);

        foreach ($prepared['ticketReferences'] as $reference) {
            $tx->update($reference, [
                [
                    'path' => 'status',
                    'value' => 'inactive',
                ],
                [
                    'path' => 'updatedAt',
                    'value' => $timestamp,
                ],
            ]);
        }

        $tx->update(
            $prepared['manifestReference'],
            [
                [
                    'path' => 'salesEnabled',
                    'value' => false,
                ],
                [
                    'path' => 'ticketTypes',
                    'value' => $prepared['ticketTypes'],
                ],
                [
                    'path' => 'updatedAt',
                    'value' => $timestamp,
                ],
            ]
        );

        // Do not delete the published map.
        // Do not modify seats or inventory counters.
        // Do not cancel paid orders or issued tickets.
    }

    private function read(
        Transaction $tx,
        DocumentReference $reference
    ): array {
        $snapshot = $tx->snapshot($reference);

        if (!$snapshot->exists()) {
            $this->reject(
                'Required commercial document is missing.'
            );
        }

        $data = $snapshot->data();

        if (!is_array($data)) {
            $this->reject('Invalid commercial document.');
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

    private function date(mixed $value): ?DateTimeImmutable
    {
        if ($value instanceof Timestamp) {
            $value = $value->get();
        }

        return $value instanceof DateTimeInterface
            ? DateTimeImmutable::createFromInterface($value)
            : null;
    }

    private function reject(string $message): never
    {
        throw new DomainException($message, 409);
    }
}