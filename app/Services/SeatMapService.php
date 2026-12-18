<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use RuntimeException;

class SeatMapService
{
    public function __construct(
        private FirestoreTransactionService $transactions,
        private SeatMapDraftValidator $validator,
    ) {
    }

    public function show(
        FirestoreClient $firestore,
        string $uid,
        string $eventId
    ): array {
        return $this->execute(
            $firestore,
            $uid,
            $eventId
        );
    }

    public function save(
        FirestoreClient $firestore,
        string $uid,
        string $eventId,
        array $input
    ): array {
        $validated = $this->validator->validate($input);

        return $this->execute(
            $firestore,
            $uid,
            $eventId,
            $validated
        );
    }

    private function execute(
        FirestoreClient $firestore,
        string $uid,
        string $eventId,
        ?array $input = null
    ): array {
        $userRef = $firestore
            ->collection('users')
            ->document($uid);

        $eventRef = $firestore
            ->collection('events')
            ->document($eventId);

        $draftRef = $eventRef
            ->collection('seatMaps')
            ->document('draft');

        $auditRef = $firestore
            ->collection('audit_logs')
            ->newDocument();

        return $this->transactions->run(
            $firestore,
            function (Transaction $transaction) use (
                $userRef,
                $eventRef,
                $draftRef,
                $auditRef,
                $uid,
                $eventId,
                $input
            ): array {
                $userSnapshot = $transaction->snapshot(
                    $userRef
                );

                $user = $userSnapshot->exists()
                    ? $userSnapshot->data()
                    : [];

                if (
                    ($user['authSubject'] ?? null) !== $uid ||
                    ($user['role'] ?? null) !== 'seller' ||
                    ($user['status'] ?? null) !== 'active'
                ) {
                    return [
                        'code' => 403,
                        'message' => 'Vendedor no autorizado.',
                    ];
                }

                $eventSnapshot = $transaction->snapshot(
                    $eventRef
                );

                if (!$eventSnapshot->exists()) {
                    return [
                        'code' => 404,
                        'message' => 'El evento no existe.',
                    ];
                }

                $event = $eventSnapshot->data();

                if (($event['sellerId'] ?? null) !== $uid) {
                    return [
                        'code' => 404,
                        'message' => 'El evento no existe.',
                    ];
                }

                $draftSnapshot = $transaction->snapshot(
                    $draftRef
                );

                $draft = $draftSnapshot->exists()
                    ? $draftSnapshot->data()
                    : null;

                if ($draft !== null) {
                    if (
                        ($draft['eventId'] ?? null) !== $eventId ||
                        ($draft['sellerId'] ?? null) !== $uid ||
                        ($draft['status'] ?? null) !== 'draft' ||
                        !is_int($draft['revision'] ?? null) ||
                        $draft['revision'] < 1 ||
                        !is_string($draft['documentJson'] ?? null)
                    ) {
                        throw new RuntimeException(
                            'El croquis almacenado es inconsistente.'
                        );
                    }
                }

                if ($input === null) {
                    return [
                        'code' => 200,
                        'eventId' => $eventId,
                        'exists' => $draft !== null,
                        'seatMap' => $draft === null
                            ? null
                            : $this->format($draft),
                    ];
                }

                if (!in_array(
                    $event['status'] ?? null,
                    ['draft', 'published', 'unpublished'],
                    true
                )) {
                    return [
                        'code' => 409,
                        'message' =>
                            'El evento no admite modificaciones del croquis.',
                    ];
                }

                // BLUEPASS_GENERATED_MAP_LOCK

                $inventory = $transaction->snapshot(
                    $eventRef
                        ->collection('accessInventory')
                        ->document('current')
                );

                $configuration = $transaction->snapshot(
                    $eventRef
                        ->collection('accessConfigurations')
                        ->document('draft')
                );

                if (
                    $inventory->exists() ||
                    (
                        $configuration->exists() &&
                        ($configuration->data()['inventoryGenerated'] ?? false) === true
                    )
                ) {
                    return [
                        'code' => 409,
                        'message' =>
                            'El croquis tiene inventario generado y no puede modificarse directamente.',
                    ];
                }

                $currentRevision = $draft['revision'] ?? 0;

                if ($input['revision'] !== $currentRevision) {
                    return [
                        'code' => 409,
                        'message' =>
                            'Existe una version mas reciente del croquis.',
                        'currentRevision' => $currentRevision,
                    ];
                }

                $setup = $transaction->snapshot(
                    $eventRef
                        ->collection('setup')
                        ->document('draft')
                );

                if ($setup->exists()) {
                    $setupData = $setup->data();
                    $capacityLimit = $setupData['capacityLimit'] ?? null;

                    if ($capacityLimit !== null) {
                        if (
                            ($setupData['sellerId'] ?? null) !== $uid ||
                            ($setupData['eventId'] ?? null) !== $eventId ||
                            !is_int($capacityLimit) ||
                            $capacityLimit < 1 ||
                            $capacityLimit > 1000000
                        ) {
                            return [
                                'code' => 409,
                                'message' => 'Capacidad del evento inconsistente.',
                            ];
                        }

                        $allocation = (new SeatMapAccessAllocationService())
                            ->calculate($input['document']);

                        if ($allocation['total'] > $capacityLimit) {
                            return [
                                'code' => 422,
                                'message' => sprintf(
                                    'La distribucion excede la capacidad por %d lugares.',
                                    $allocation['total'] - $capacityLimit
                                ),
                            ];
                        }
                    }
                }

                // Verificar que los tipos asociados pertenezcan
                // al mismo evento antes de realizar escrituras.
                $ticketTypeIds = [];

                foreach ($input['document']['elements'] as $element) {
                    $ticketTypeId = $element['ticketTypeId'] ?? null;

                    if ($ticketTypeId !== null) {
                        $ticketTypeIds[$ticketTypeId] = true;
                    }
                }

                foreach (array_keys($ticketTypeIds) as $ticketTypeId) {
                    $ticketType = $transaction->snapshot(
                        $eventRef
                            ->collection('ticketTypes')
                            ->document((string) $ticketTypeId)
                    );

                    if (!$ticketType->exists()) {
                        return [
                            'code' => 422,
                            'message' =>
                                'El croquis contiene un tipo de boleto inexistente.',
                        ];
                    }
                }

                $now = new Timestamp(
                    new DateTimeImmutable()
                );

                $revision = $currentRevision + 1;

                $data = [
                    'schemaVersion' => 1,
                    'eventId' => $eventId,
                    'sellerId' => $uid,
                    'status' => 'draft',
                    'revision' => $revision,

                    'documentJson' => json_encode(
                        $input['document'],
                        JSON_THROW_ON_ERROR |
                        JSON_UNESCAPED_UNICODE
                    ),

                    'elementCount' => count(
                        $input['document']['elements']
                    ),

                    'createdAt' => $draft['createdAt'] ?? $now,
                    'updatedAt' => $now,
                    'updatedBy' => $uid,
                ];

                if ($draft === null) {
                    $transaction->create(
                        $draftRef,
                        $data
                    );
                } else {
                    $transaction->set(
                        $draftRef,
                        $data
                    );
                }

                $transaction->create(
                    $auditRef,
                    [
                        'schemaVersion' => 1,
                        'action' => $draft === null
                            ? 'created'
                            : 'updated',
                        'resourceType' => 'seatMaps',
                        'resourceId' => $eventId . ':draft',
                        'eventId' => $eventId,
                        'actorId' => $uid,
                        'actorRole' => 'seller',
                        'result' => 'success',
                        'previousRevision' => $currentRevision,
                        'newRevision' => $revision,
                        'createdAt' => $now,
                    ]
                );

                return [
                    'code' => 200,
                    'message' => 'Croquis guardado correctamente.',
                    'eventId' => $eventId,
                    'exists' => true,
                    'seatMap' => $this->format($data),
                ];
            }
        );
    }

    private function format(array $data): array
    {
        $updatedAt = $data['updatedAt'] ?? null;

        return [
            'schemaVersion' => $data['schemaVersion'],
            'eventId' => $data['eventId'],
            'status' => 'draft',
            'revision' => $data['revision'],

            'document' => json_decode(
                $data['documentJson'],
                true,
                512,
                JSON_THROW_ON_ERROR
            ),

            'elementCount' => $data['elementCount'],

            'updatedAt' => $updatedAt instanceof Timestamp
                ? $updatedAt->get()->format(DATE_ATOM)
                : null,
        ];
    }
}