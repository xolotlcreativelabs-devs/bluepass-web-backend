<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use Google\Cloud\Core\Timestamp;
use Illuminate\Validation\ValidationException;

final class SeatMapCommercialService
{
    public function __construct(
        private readonly SeatMapCommercialValidator $validator
    ) {
    }

    public function show(
        FirestoreClient $firestore,
        string $uid,
        string $eventId
    ): array {
        $userRef = $firestore
            ->collection('users')
            ->document($uid);

        $eventRef = $firestore
            ->collection('events')
            ->document($eventId);

        $mapRef = $eventRef
            ->collection('seatMaps')
            ->document('draft');

        $configRef = $eventRef
            ->collection('accessConfigurations')
            ->document('draft');

        return \App\Services\FirestoreProtectedTransactionRunner::run($firestore,
            function (Transaction $transaction) use (
                $userRef,
                $eventRef,
                $mapRef,
                $configRef,
                $uid,
                $eventId
            ): array {
                $user = $transaction->snapshot($userRef);

                if (
                    !$user->exists() ||
                    !$this->authorized($user->data(), $uid)
                ) {
                    return $this->failure(
                        403,
                        'Acceso no autorizado.'
                    );
                }

                $event = $transaction->snapshot($eventRef);

                if (
                    !$event->exists() ||
                    ($event->data()['sellerId'] ?? null) !== $uid
                ) {
                    return $this->failure(
                        404,
                        'Evento no encontrado.'
                    );
                }

                $map = $transaction->snapshot($mapRef);

                $config = $transaction->snapshot($configRef);

                $mapRevision = $map->exists()
                    ? ($map->data()['revision'] ?? null)
                    : null;

                if (!$config->exists()) {
                    return [
                        'code' => 200,
                        'eventId' => $eventId,
                        'exists' => false,
                        'mapRevision' => $mapRevision,
                        'stale' => false,
                        'configuration' => null,
                    ];
                }

                $data = $config->data();

                if (!$this->validConfiguration(
                    $data,
                    $uid,
                    $eventId
                )) {
                    return $this->failure(
                        409,
                        'Configuracion comercial inconsistente.'
                    );
                }

                return [
                    'code' => 200,
                    'eventId' => $eventId,
                    'exists' => true,
                    'mapRevision' => $mapRevision,

                    'stale' => (
                        $data['mapRevision'] !== $mapRevision
                    ),

                    'configuration' => $this->format($data),
                ];
            }
        );
    }

    public function save(
        FirestoreClient $firestore,
        string $uid,
        string $eventId,
        array $input
    ): array {
        $userRef = $firestore
            ->collection('users')
            ->document($uid);

        $eventRef = $firestore
            ->collection('events')
            ->document($eventId);

        $mapRef = $eventRef
            ->collection('seatMaps')
            ->document('draft');

        $configRef = $eventRef
            ->collection('accessConfigurations')
            ->document('draft');

        $auditRef = $firestore
            ->collection('audit_logs')
            ->newDocument();

        return \App\Services\FirestoreProtectedTransactionRunner::run($firestore,
            function (Transaction $transaction) use (
                $userRef,
                $eventRef,
                $mapRef,
                $configRef,
                $auditRef,
                $uid,
                $eventId,
                $input
            ): array {
                $user = $transaction->snapshot($userRef);

                if (
                    !$user->exists() ||
                    !$this->authorized($user->data(), $uid)
                ) {
                    return $this->failure(
                        403,
                        'Acceso no autorizado.'
                    );
                }

                $event = $transaction->snapshot($eventRef);

                if (
                    !$event->exists() ||
                    ($event->data()['sellerId'] ?? null) !== $uid
                ) {
                    return $this->failure(
                        404,
                        'Evento no encontrado.'
                    );
                }

                $eventData = $event->data();

                // Durante esta fase solo se permite configurar
                // comercialmente eventos que siguen en borrador.

                if (($eventData['status'] ?? null) !== 'draft') {
                    return $this->failure(
                        409,
                        'Solo pueden configurarse eventos en borrador.'
                    );
                }

                $map = $transaction->snapshot($mapRef);

                $current = $transaction->snapshot($configRef);

                if (!$map->exists()) {
                    return $this->failure(
                        409,
                        'Primero debes guardar el croquis.'
                    );
                }

                $mapData = $map->data();

                if (
                    ($mapData['sellerId'] ?? null) !== $uid ||
                    ($mapData['eventId'] ?? null) !== $eventId ||
                    ($mapData['status'] ?? null) !== 'draft' ||
                    ($mapData['schemaVersion'] ?? null) !== 1 ||
                    !is_int($mapData['revision'] ?? null) ||
                    !is_string($mapData['documentJson'] ?? null)
                ) {
                    return $this->failure(
                        409,
                        'El croquis guardado es inconsistente.'
                    );
                }

                $document = json_decode(
                    $mapData['documentJson'],
                    true
                );

                if (
                    json_last_error() !== JSON_ERROR_NONE ||
                    !is_array($document)
                ) {
                    return $this->failure(
                        409,
                        'No fue posible recuperar el croquis.'
                    );
                }

                $validated = $this->validator->validate(
                    $input,
                    $document,
                    $eventData
                );

                if (
                    $validated['mapRevision']
                    !== $mapData['revision']
                ) {
                    return $this->failure(
                        409,
                        'El croquis cambio. Actualiza su configuracion.'
                    );
                }

                $previous = $current->exists()
                    ? $current->data()
                    : null;

                if (
                    $previous !== null &&
                    !$this->validConfiguration(
                        $previous,
                        $uid,
                        $eventId
                    )
                ) {
                    return $this->failure(
                        409,
                        'Configuracion existente inconsistente.'
                    );
                }

                if (($previous['inventoryGenerated'] ?? false) === true) {
    return $this->updateGeneratedPeriods(
        $transaction,
        $eventRef,
        $configRef,
        $auditRef,
        $previous,
        $validated,
        $uid,
        $eventId
    );
}

                $revision = $previous['revision'] ?? 0;

                if ($validated['revision'] !== $revision) {
                    return $this->failure(
                        409,
                        'La configuracion fue modificada. Recarga antes de guardar.'
                    );
                }

                if ($revision >= 2147483647) {
                    return $this->failure(
                        409,
                        'Se alcanzo el limite de revisiones.'
                    );
                }

                $now = new Timestamp(
                    new DateTimeImmutable()
                );

                $data = [
                    'schemaVersion' => 1,

                    'eventId' => $eventId,

                    'sellerId' => $uid,

                    'status' => 'draft',

                    'revision' => $revision + 1,

                    'mapRevision' => $validated['mapRevision'],

                    'mode' => $validated['mode'],

                    'categories' => $validated['categories'],

                    'capacity' => $validated['capacity'],

                    'currency' => 'MXN',

                    'inventoryGenerated' => false,

                    'createdAt' => $previous['createdAt'] ?? $now,

                    'updatedAt' => $now,

                    'updatedBy' => $uid,
                ];

                // Solo se escribe la configuracion privada.
                // No se crean tipos de boletos, reservas ni asientos.

                if ($current->exists()) {
                    $transaction->set(
                        $configRef,
                        $data
                    );
                } else {
                    $transaction->create(
                        $configRef,
                        $data
                    );
                }

                $transaction->create(
                    $auditRef,
                    [
                        'schemaVersion' => 1,

                        'actorId' => $uid,

                        'actorRole' => 'seller',

                        'action' => 'seat_map_commercial_saved',

                        'resourceType' => 'accessConfigurations',

                        'resourceId' => $eventId,

                        'eventId' => $eventId,

                        'result' => 'success',

                        'previousRevision' => $revision,

                        'newRevision' => $revision + 1,

                        'mapRevision' => $validated['mapRevision'],

                        'createdAt' => $now,
                    ]
                );

                return [
                    'code' => 200,

                    'eventId' => $eventId,

                    'exists' => true,

                    'mapRevision' => $validated['mapRevision'],

                    'stale' => false,

                    'configuration' => $this->format($data),
                ];
            }
        );
    }

    private function updateGeneratedPeriods(
        Transaction $transaction,
        $eventRef,
        $configRef,
        $auditRef,
        array $previous,
        array $validated,
        string $uid,
        string $eventId
    ): array {
        $reject = fn () => $this->failure(
            409,
            'Solo pueden actualizarse los periodos de venta de inventario sin ventas ni reservas.'
        );

        $revision = $previous['revision'];

        if (
            $validated['revision'] !== $revision ||
            $revision >= 2147483647 ||
            $validated['mapRevision'] !== $previous['mapRevision'] ||
            $validated['mode'] !== $previous['mode'] ||
            $validated['capacity'] !== $previous['capacity']
        ) {
            return $reject();
        }

        $withoutPeriods = static function (array $categories): array {
            $result = [];

            foreach ($categories as $category) {
                unset($category['saleStartAt'], $category['saleEndAt']);
                ksort($category);
                $result[$category['categoryId']] = $category;
            }

            ksort($result);

            return $result;
        };

        if (
            $withoutPeriods($previous['categories']) !==
            $withoutPeriods($validated['categories'])
        ) {
            return $reject();
        }

        $manifestRef = $eventRef
            ->collection('accessInventory')
            ->document('current');

        $manifestSnapshot = $transaction->snapshot($manifestRef);

        if (!$manifestSnapshot->exists()) {
            return $reject();
        }

        $manifest = $manifestSnapshot->data();

        if (
            ($manifest['eventId'] ?? null) !== $eventId ||
            ($manifest['sellerId'] ?? null) !== $uid ||
            ($manifest['status'] ?? null) !== 'ready' ||
            ($manifest['salesEnabled'] ?? null) !== false ||
            ($manifest['seatsGenerated'] ?? null) !== true ||
            ($manifest['configurationRevision'] ?? null) !== $revision ||
            ($manifest['mapRevision'] ?? null) !== $previous['mapRevision'] ||
            ($manifest['mode'] ?? null) !== $previous['mode'] ||
            ($manifest['capacity'] ?? null) !== $previous['capacity']
        ) {
            return $reject();
        }

        $published = $transaction->snapshot(
            $eventRef->collection('seatMaps')->document('published')
        );

        if ($published->exists()) {
            return $reject();
        }

        $categories = array_column(
            $validated['categories'],
            null,
            'categoryId'
        );

        $links = $manifest['ticketTypes'] ?? [];

        if (count($links) !== count($categories)) {
            return $reject();
        }

        $now = new Timestamp(new DateTimeImmutable());
        $pending = [];
        $seen = [];

        foreach ($links as $link) {
            $id = $link['categoryId'] ?? '';
            $category = $categories[$id] ?? null;
            $ticketId = 'map_' . hash('sha256', $id);

            if (
                !$category ||
                isset($seen[$id]) ||
                ($link['ticketTypeId'] ?? null) !== $ticketId ||
                ($link['status'] ?? null) !== 'inactive'
            ) {
                return $reject();
            }

            $seen[$id] = true;

            foreach (['name', 'capacity', 'general', 'numbered', 'elementIds', 'price', 'currency'] as $field) {
                if (($link[$field] ?? null) !== $category[$field]) {
                    return $reject();
                }
            }

            if (
                empty($category['saleStartAt']) ||
                empty($category['saleEndAt'])
            ) {
                return $reject();
            }

            $start = new DateTimeImmutable($category['saleStartAt']);
            $end = new DateTimeImmutable($category['saleEndAt']);

            if ($start >= $end || $end <= $now->get()) {
                return $reject();
            }

            $ref = $eventRef->collection('ticketTypes')->document($ticketId);
            $snapshot = $transaction->snapshot($ref);

            if (!$snapshot->exists()) {
                return $reject();
            }

            $ticket = $snapshot->data();

            if (
                ($ticket['eventId'] ?? null) !== $eventId ||
                ($ticket['sellerId'] ?? null) !== $uid ||
                ($ticket['source'] ?? null) !== 'seat_map' ||
                ($ticket['accessCategoryId'] ?? null) !== $id ||
                ($ticket['status'] ?? null) !== 'inactive' ||
                ($ticket['sold'] ?? null) !== 0 ||
                ($ticket['reserved'] ?? null) !== 0 ||
                ($ticket['price'] ?? null) !== $category['price'] ||
                ($ticket['capacity'] ?? null) !== $category['capacity']
            ) {
                return $reject();
            }

            $pending[$ticketId] = [
                'reference' => $ref,
                'start' => new Timestamp($start),
                'end' => new Timestamp($end),
            ];
        }

        $found = 0;

        foreach ($transaction->runQuery(
            $eventRef->collection('ticketTypes')->limit(count($pending) + 1)
        ) as $snapshot) {
            if (!$snapshot->exists()) {
                continue;
            }

            if (!isset($pending[$snapshot->id()])) {
                return $reject();
            }

            $found++;
        }

        if ($found !== count($pending)) {
            return $reject();
        }

        $seatCount = 0;
        $expectedSeats = $previous['capacity']['numbered'];

        foreach ($transaction->runQuery(
            $eventRef->collection('seats')->limit($expectedSeats + 1)
        ) as $snapshot) {
            if (!$snapshot->exists()) {
                continue;
            }

            $seat = $snapshot->data();

            if (
                ($seat['eventId'] ?? null) !== $eventId ||
                ($seat['status'] ?? null) !== 'available' ||
                ($seat['reservationId'] ?? null) !== null ||
                ($seat['orderId'] ?? null) !== null ||
                ($seat['reservedUntil'] ?? null) !== null
            ) {
                return $reject();
            }

            $seatCount++;
        }

        if ($seatCount !== $expectedSeats) {
            return $reject();
        }

        // Todas las lecturas terminan antes de escribir.

        $data = $previous;
        $data['categories'] = $validated['categories'];
        $data['revision'] = $revision + 1;
        $data['updatedAt'] = $now;
        $data['updatedBy'] = $uid;

        foreach ($pending as $ticket) {
            $transaction->update($ticket['reference'], [
                ['path' => 'saleStartAt', 'value' => $ticket['start']],
                ['path' => 'saleEndAt', 'value' => $ticket['end']],
                ['path' => 'updatedAt', 'value' => $now],
            ]);
        }

        $transaction->update($manifestRef, [
            ['path' => 'configurationRevision', 'value' => $revision + 1],
            ['path' => 'updatedAt', 'value' => $now],
        ]);

        $transaction->set($configRef, $data);

        $transaction->create($auditRef, [
            'schemaVersion' => 1,
            'actorId' => $uid,
            'actorRole' => 'seller',
            'action' => 'seat_map_sale_periods_updated',
            'resourceType' => 'accessConfigurations',
            'resourceId' => $eventId,
            'eventId' => $eventId,
            'result' => 'success',
            'previousRevision' => $revision,
            'newRevision' => $revision + 1,
            'createdAt' => $now,
        ]);

        return [
            'code' => 200,
            'eventId' => $eventId,
            'exists' => true,
            'mapRevision' => $data['mapRevision'],
            'stale' => false,
            'configuration' => $this->format($data),
        ];
    }

    private function authorized(
        array $user,
        string $uid
    ): bool {
        return (
            ($user['authSubject'] ?? null) === $uid &&
            ($user['role'] ?? null) === 'seller' &&
            ($user['status'] ?? null) === 'active'
        );
    }

    private function validConfiguration(
        array $data,
        string $uid,
        string $eventId
    ): bool {
        return (
            ($data['sellerId'] ?? null) === $uid &&
            ($data['eventId'] ?? null) === $eventId &&
            ($data['schemaVersion'] ?? null) === 1 &&
            ($data['status'] ?? null) === 'draft' &&
            is_int($data['revision'] ?? null) &&
            $data['revision'] > 0 &&
            is_int($data['mapRevision'] ?? null) &&
            $data['mapRevision'] > 0 &&
            is_array($data['categories'] ?? null) &&
            is_array($data['capacity'] ?? null) &&
            in_array(
                $data['mode'] ?? null,
                ['zones', 'numbered', 'mixed'],
                true
            ) &&
            ($data['currency'] ?? null) === 'MXN' &&
            is_bool($data['inventoryGenerated'] ?? null)
        );
    }

    private function format(array $data): array
    {
        return [
            'schemaVersion' => 1,

            'eventId' => $data['eventId'],

            'status' => 'draft',

            'revision' => $data['revision'],

            'mapRevision' => $data['mapRevision'],

            'mode' => $data['mode'],

            'categories' => $data['categories'],

            'capacity' => $data['capacity'],

            'currency' => 'MXN',

            'inventoryGenerated' => $data['inventoryGenerated'],

            'createdAt' => $this->formatDate(
                $data['createdAt'] ?? null
            ),

            'updatedAt' => $this->formatDate(
                $data['updatedAt'] ?? null
            ),
        ];
    }

    private function formatDate(mixed $value): ?string
    {
        if ($value instanceof Timestamp) {
            return $value->get()->format(DATE_ATOM);
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }

        return null;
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