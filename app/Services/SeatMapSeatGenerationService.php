<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use Illuminate\Validation\ValidationException;

final class SeatMapSeatGenerationService
{
    private const BATCH_SIZE = 10;

    public function __construct(
        private readonly FirestoreTransactionService $transactions,
        private readonly SeatMapSeatIdentityService $identities
    ) {
    }

    public function generate(
        FirestoreClient $firestore,
        string $uid,
        string $eventId,
        array $input
    ): array {
        if (
            count($input) !== 1 ||
            !is_int($input['mapRevision'] ?? null) ||
            $input['mapRevision'] < 1
        ) {
            throw ValidationException::withMessages([
                'mapRevision' => ['Invalid map revision.'],
            ]);
        }

        $eventRef = $firestore
            ->collection('events')
            ->document($eventId);

        $userRef = $firestore
            ->collection('users')
            ->document($uid);

        $mapRef = $eventRef
            ->collection('seatMaps')
            ->document('draft');

        $setupRef = $eventRef
            ->collection('setup')
            ->document('draft');

        $configRef = $eventRef
            ->collection('accessConfigurations')
            ->document('draft');

        $inventoryRef = $eventRef
            ->collection('accessInventory')
            ->document('current');

        $progressRef = $eventRef
            ->collection('seatGeneration')
            ->document('current');

        $auditRef = $firestore
            ->collection('audit_logs')
            ->newDocument();

        return $this->transactions->run(
            $firestore,
            function (Transaction $tx) use (
                $uid,
                $eventId,
                $input,
                $eventRef,
                $userRef,
                $mapRef,
                $setupRef,
                $configRef,
                $inventoryRef,
                $progressRef,
                $auditRef
            ): array {
                $user = $tx->snapshot($userRef);

                if (
                    !$user->exists() ||
                    ($user->data()['authSubject'] ?? null) !== $uid ||
                    ($user->data()['role'] ?? null) !== 'seller' ||
                    ($user->data()['status'] ?? null) !== 'active'
                ) {
                    return $this->failure(403, 'Access denied.');
                }

                $event = $tx->snapshot($eventRef);

                if (
                    !$event->exists() ||
                    ($event->data()['sellerId'] ?? null) !== $uid
                ) {
                    return $this->failure(404, 'Event not found.');
                }

                if (($event->data()['status'] ?? null) !== 'draft') {
                    return $this->failure(409, 'Draft event required.');
                }

                $map = $tx->snapshot($mapRef);
                $setup = $tx->snapshot($setupRef);
                $config = $tx->snapshot($configRef);
                $inventory = $tx->snapshot($inventoryRef);
                $progress = $tx->snapshot($progressRef);

                if (
                    !$map->exists() ||
                    !$setup->exists() ||
                    !$config->exists() ||
                    !$inventory->exists()
                ) {
                    return $this->failure(
                        409,
                        'Generate commercial inventory first.'
                    );
                }

                $mapData = $map->data();
                $setupData = $setup->data();
                $configData = $config->data();
                $inventoryData = $inventory->data();

                foreach (
                    [$mapData, $setupData, $configData, $inventoryData]
                    as $data
                ) {
                    if (
                        ($data['eventId'] ?? null) !== $eventId ||
                        ($data['sellerId'] ?? null) !== $uid ||
                        ($data['schemaVersion'] ?? null) !== 1
                    ) {
                        return $this->failure(
                            409,
                            'Inconsistent event configuration.'
                        );
                    }
                }

                $revision = $input['mapRevision'];

                if (
                    ($mapData['revision'] ?? null) !== $revision ||
                    ($setupData['mapRevision'] ?? null) !== $revision ||
                    ($configData['mapRevision'] ?? null) !== $revision ||
                    ($inventoryData['mapRevision'] ?? null) !== $revision ||
                    ($inventoryData['setupRevision'] ?? null)
                        !== ($setupData['revision'] ?? null) ||
                    ($inventoryData['configurationRevision'] ?? null)
                        !== ($configData['revision'] ?? null) ||
                    ($configData['inventoryGenerated'] ?? null) !== true ||
                    ($inventoryData['salesEnabled'] ?? null) !== false ||
                    ($setupData['layout'] ?? null) !== 'map' ||
                    ($setupData['mode'] ?? null)
                        !== ($configData['mode'] ?? null) ||
                    ($setupData['mode'] ?? null)
                        !== ($inventoryData['mode'] ?? null)
                ) {
                    return $this->failure(
                        409,
                        'Inventory or layout revision changed.'
                    );
                }

                $document = json_decode(
                    $mapData['documentJson'] ?? '',
                    true
                );

                if (!is_array($document)) {
                    return $this->failure(409, 'Invalid saved map.');
                }

                $ticketTypes = $inventoryData['ticketTypes'] ?? null;

                if (!is_array($ticketTypes)) {
                    return $this->failure(409, 'Invalid ticket links.');
                }

                $seats = $this->identities->generate(
                    $document,
                    $ticketTypes
                );

                $total = count($seats);

                if (
                    $total !==
                    ($inventoryData['capacity']['numbered'] ?? null)
                ) {
                    return $this->failure(
                        409,
                        'Numbered capacity mismatch.'
                    );
                }

                $counts = [];

                foreach ($seats as $seat) {
                    $id = $seat['ticketTypeId'];

                    $counts[$id] = ($counts[$id] ?? 0) + 1;
                }

                // Verify every linked ticket before any writes.

                foreach ($ticketTypes as $link) {
                    $id = $link['ticketTypeId'];

                    $ticket = $tx->snapshot(
                        $eventRef
                            ->collection('ticketTypes')
                            ->document($id)
                    );

                    $data = $ticket->exists()
                        ? $ticket->data()
                        : [];

                    if (
                        ($data['source'] ?? null) !== 'seat_map' ||
                        ($data['mapRevision'] ?? null) !== $revision ||
                        ($data['status'] ?? null) !== 'inactive' ||
                        ($data['sold'] ?? null) !== 0 ||
                        ($data['reserved'] ?? null) !== 0 ||
                        ($data['capacity'] ?? null)
                            !== ($link['capacity'] ?? null) ||
                        ($counts[$id] ?? 0)
                            !== ($link['numbered'] ?? null)
                    ) {
                        return $this->failure(
                            409,
                            'Inconsistent linked ticket inventory.'
                        );
                    }
                }

                $previous = $progress->exists()
                    ? $progress->data()
                    : null;

                if (
                    $previous !== null &&
                    (
                        ($previous['eventId'] ?? null) !== $eventId ||
                        ($previous['sellerId'] ?? null) !== $uid ||
                        ($previous['mapRevision'] ?? null) !== $revision ||
                        ($previous['total'] ?? null) !== $total ||
                        !is_int($previous['processed'] ?? null) ||
                        $previous['processed'] < 0 ||
                        $previous['processed'] > $total
                    )
                ) {
                    return $this->failure(
                        409,
                        'Inconsistent seat generation progress.'
                    );
                }

                $processed = $previous['processed'] ?? 0;

                if (
                    ($previous['status'] ?? null) === 'completed' &&
                    $processed === $total &&
                    ($inventoryData['seatsGenerated'] ?? null) === true
                ) {
                    return $this->result(
                        $eventId,
                        $revision,
                        $total,
                        $processed,
                        true
                    );
                }

                if (
                    ($inventoryData['status'] ?? null) !== 'prepared' ||
                    ($inventoryData['seatsGenerated'] ?? null) !== false
                ) {
                    return $this->failure(
                        409,
                        'Invalid inventory generation state.'
                    );
                }

                $batch = array_slice(
                    $seats,
                    $processed,
                    self::BATCH_SIZE
                );

                $now = new Timestamp(new DateTimeImmutable());

                foreach ($batch as $seat) {
                    $ref = $eventRef
                        ->collection('seats')
                        ->document($seat['id']);

                    // Create, never overwrite an existing seat.

                    $tx->create($ref, [
                        ...$seat,
                        'schemaVersion' => 1,
                        'eventId' => $eventId,
                        'mapRevision' => $revision,
                        'status' => 'available',
                        'reservationId' => null,
                        'reservedUntil' => null,
                        'orderId' => null,
                        'createdAt' => $now,
                        'updatedAt' => $now,
                    ]);
                }

                $processed += count($batch);

                $completed = $processed === $total;

                $data = [
                    'schemaVersion' => 1,
                    'eventId' => $eventId,
                    'sellerId' => $uid,
                    'mapRevision' => $revision,
                    'total' => $total,
                    'processed' => $processed,
                    'status' => $completed
                        ? 'completed'
                        : 'generating',
                    'createdAt' => $previous['createdAt'] ?? $now,
                    'updatedAt' => $now,
                ];

                if ($progress->exists()) {
                    $tx->set($progressRef, $data);
                } else {
                    $tx->create($progressRef, $data);
                }

                if ($completed) {
                    $tx->update($inventoryRef, [
                        [
                            'path' => 'seatsGenerated',
                            'value' => true,
                        ],
                        [
                            'path' => 'status',
                            'value' => 'ready',
                        ],
                        [
                            'path' => 'updatedAt',
                            'value' => $now,
                        ],
                    ]);

                    $tx->create($auditRef, [
                        'schemaVersion' => 1,
                        'actorId' => $uid,
                        'actorRole' => 'seller',
                        'action' => 'seat_map_seats_generated',
                        'resourceType' => 'seats',
                        'resourceId' => $eventId,
                        'eventId' => $eventId,
                        'result' => 'success',
                        'seatCount' => $total,
                        'mapRevision' => $revision,
                        'createdAt' => $now,
                    ]);
                }

                return $this->result(
                    $eventId,
                    $revision,
                    $total,
                    $processed,
                    $completed
                );
            }
        );
    }

    private function result(
        string $eventId,
        int $revision,
        int $total,
        int $processed,
        bool $completed
    ): array {
        return [
            'code' => 200,
            'eventId' => $eventId,
            'mapRevision' => $revision,
            'total' => $total,
            'processed' => $processed,
            'remaining' => $total - $processed,
            'completed' => $completed,
        ];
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