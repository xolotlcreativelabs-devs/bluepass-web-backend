<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class EventAccessSetupService
{
    public function show(
        FirestoreClient $firestore,
        string $uid,
        string $eventId
    ): array {
        return $this->execute(
            $firestore,
            $uid,
            $eventId,
            null
        );
    }

    public function save(
        FirestoreClient $firestore,
        string $uid,
        string $eventId,
        array $input
    ): array {
        return $this->execute(
            $firestore,
            $uid,
            $eventId,
            $input
        );
    }

    private function execute(
        FirestoreClient $firestore,
        string $uid,
        string $eventId,
        ?array $input
    ): array {
        $userRef = $firestore
            ->collection('users')
            ->document($uid);

        $eventRef = $firestore
            ->collection('events')
            ->document($eventId);

        $setupRef = $eventRef
            ->collection('setup')
            ->document('draft');

        $mapRef = $eventRef
            ->collection('seatMaps')
            ->document('draft');

        $commercialRef = $eventRef
            ->collection('accessConfigurations')
            ->document('draft');

        $auditRef = $firestore
            ->collection('audit_logs')
            ->newDocument();

        return \App\Services\FirestoreProtectedTransactionRunner::run($firestore,
            function (Transaction $transaction) use (
                $uid,
                $eventId,
                $input,
                $userRef,
                $eventRef,
                $setupRef,
                $mapRef,
                $commercialRef,
                $auditRef
            ): array {
                $user = $transaction->snapshot($userRef);

                if (
                    !$user->exists() ||
                    ($user->data()['authSubject'] ?? null) !== $uid ||
                    ($user->data()['role'] ?? null) !== 'seller' ||
                    ($user->data()['status'] ?? null) !== 'active'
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

                $setup = $transaction->snapshot($setupRef);

                $map = $transaction->snapshot($mapRef);

                $commercial = $transaction->snapshot(
                    $commercialRef
                );

                $previous = $setup->exists()
                    ? $setup->data()
                    : null;

                if (
                    $previous !== null &&
                    !$this->validStored(
                        $previous,
                        $uid,
                        $eventId
                    )
                ) {
                    return $this->failure(
                        409,
                        'Configuracion de acceso inconsistente.'
                    );
                }

                $mapRevision = $map->exists()
                    ? ($map->data()['revision'] ?? null)
                    : null;

                if ($input === null) {
                    return $this->result(
                        $eventId,
                        $previous,
                        $mapRevision,
                        $commercial->exists()
                            ? $commercial->data()
                            : null
                    );
                }

                if (($event->data()['status'] ?? null) !== 'draft') {
                    return $this->failure(
                        409,
                        'Solo se pueden configurar eventos en borrador.'
                    );
                }

                $validated = $this->validate($input);

                $revision = $previous['revision'] ?? 0;

                if ($validated['revision'] !== $revision) {
                    return $this->failure(
                        409,
                        'La configuracion cambio. Recarga el evento.'
                    );
                }

                if ($revision >= 2147483647) {
                    return $this->failure(
                        409,
                        'Limite de revisiones alcanzado.'
                    );
                }

                $mode = $validated['mode'];

                $layout = $validated['layout'];

                if (
                    $layout === 'none' &&
                    $mode !== 'general'
                ) {
                    throw ValidationException::withMessages([
                        'layout' => [
                            'Esta modalidad requiere un croquis.',
                        ],
                    ]);
                }

                if (
                    $layout === 'map' &&
                    (
                        !$map->exists() ||
                        ($map->data()['sellerId'] ?? null) !== $uid ||
                        ($map->data()['eventId'] ?? null) !== $eventId ||
                        ($map->data()['status'] ?? null) !== 'draft' ||
                        !is_int($mapRevision) ||
                        $mapRevision < 1
                    )
                ) {
                    return $this->failure(
                        409,
                        'Primero debes guardar un croquis valido.'
                    );
                }

                if (
                    $layout === 'map' &&
                    $validated['mapRevision'] !== $mapRevision
                ) {
                    return $this->failure(
                        409,
                        'La revision del croquis cambio.'
                    );
                }

                if (
                    $layout !== 'map' &&
                    $validated['mapRevision'] !== null
                ) {
                    throw ValidationException::withMessages([
                        'mapRevision' => [
                            'No corresponde una revision de croquis.',
                        ],
                    ]);
                }

                $capacityLimit = $validated['capacityLimit']
                    ?? $previous['capacityLimit']
                    ?? null;

                if ($layout === 'map' && $capacityLimit !== null) {
                    $document = json_decode(
                        $map->data()['documentJson'] ?? '',
                        true
                    );

                    if (!is_array($document)) {
                        return $this->failure(
                            409,
                            'No fue posible recuperar la distribucion.'
                        );
                    }

                    $allocation = (new SeatMapAccessAllocationService())
                        ->calculate($document);

                    if ($allocation['total'] !== $capacityLimit) {
                        return $this->failure(
                            422,
                            sprintf(
                                'La distribucion contiene %d lugares y debe completar %d.',
                                $allocation['total'],
                                $capacityLimit
                            )
                        );
                    }

                    $general = $allocation['general'];
                    $numbered = $allocation['numbered'];

                    $validMode = match ($mode) {
                        'general', 'zones' =>
                            $general > 0 && $numbered === 0,
                        'numbered' =>
                            $numbered > 0 && $general === 0,
                        'mixed' =>
                            $general > 0 && $numbered > 0,
                        default => false,
                    };

                    if (!$validMode) {
                        return $this->failure(
                            422,
                            'La distribucion no corresponde a la modalidad seleccionada.'
                        );
                    }

                    if (
                        $mode !== 'general' &&
                        count($allocation['unassigned']) > 0
                    ) {
                        return $this->failure(
                            422,
                            'Existen zonas pendientes de clasificar.'
                        );
                    }
                }

                $commercialData = $commercial->exists()
                    ? $commercial->data()
                    : null;

                // No eliminar ni sustituir precios existentes
                // al cambiar la modalidad.

                if (
                    $commercialData !== null &&
                    ($commercialData['inventoryGenerated'] ?? null)
                        !== false
                ) {
                    return $this->failure(
                        409,
                        'Existe inventario comercial asociado.'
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

                    'mode' => $mode,

                    'layout' => $layout,

                    'mapRevision' =>
                        $validated['mapRevision'],

                    'capacityLimit' => $capacityLimit,

                    'createdAt' =>
                        $previous['createdAt'] ?? $now,

                    'updatedAt' => $now,

                    'updatedBy' => $uid,
                ];

                if ($setup->exists()) {
                    $transaction->set(
                        $setupRef,
                        $data
                    );
                } else {
                    $transaction->create(
                        $setupRef,
                        $data
                    );
                }

                $transaction->create(
                    $auditRef,
                    [
                        'schemaVersion' => 1,

                        'actorId' => $uid,

                        'actorRole' => 'seller',

                        'action' => 'event_access_setup_saved',

                        'resourceType' => 'eventSetup',

                        'resourceId' => $eventId,

                        'eventId' => $eventId,

                        'result' => 'success',

                        'previousRevision' => $revision,

                        'newRevision' => $revision + 1,

                        'mode' => $mode,

                        'layout' => $layout,

                        'createdAt' => $now,
                    ]
                );

                return $this->result(
                    $eventId,
                    $data,
                    $mapRevision,
                    $commercialData
                );
            }
        );
    }

    private function validate(array $input): array
    {
        $allowed = [
            'revision',
            'mode',
            'layout',
            'mapRevision',
            'capacityLimit',
        ];

        if (array_diff(
            array_keys($input),
            $allowed
        )) {
            throw ValidationException::withMessages([
                'setup' => [
                    'Campos no autorizados.',
                ],
            ]);
        }

        $validated = Validator::make(
            $input,
            [
                'revision' => [
                    'required',
                    'integer',
                    'min:0',
                    'max:2147483646',
                ],

                'mode' => [
                    'required',
                    'string',
                    'in:general,zones,numbered,mixed',
                ],

                'layout' => [
                    'present',
                    'nullable',
                    'string',
                    'in:map,none',
                ],

                'capacityLimit' => [
                    'sometimes',
                    'required',
                    'integer',
                    'min:1',
                    'max:1000000',
                ],

                'mapRevision' => [
                    'present',
                    'nullable',
                    'integer',
                    'min:1',
                    'max:2147483647',
                ],
            ]
        )->validate();

        return [
            'revision' => (int) $validated['revision'],

            'mode' => $validated['mode'],

            'layout' => $validated['layout'],

            'capacityLimit' =>
                isset($validated['capacityLimit'])
                    ? (int) $validated['capacityLimit']
                    : null,

            'mapRevision' =>
                $validated['mapRevision'] !== null
                    ? (int) $validated['mapRevision']
                    : null,
        ];
    }

    private function validStored(
        array $data,
        string $uid,
        string $eventId
    ): bool {
        return (
            ($data['schemaVersion'] ?? null) === 1 &&
            ($data['sellerId'] ?? null) === $uid &&
            ($data['eventId'] ?? null) === $eventId &&
            ($data['status'] ?? null) === 'draft' &&
            is_int($data['revision'] ?? null) &&
            $data['revision'] > 0 &&
            in_array(
                $data['mode'] ?? null,
                ['general', 'zones', 'numbered', 'mixed'],
                true
            ) &&
            (
                !isset($data['capacityLimit']) ||
                (
                    is_int($data['capacityLimit']) &&
                    $data['capacityLimit'] >= 1 &&
                    $data['capacityLimit'] <= 1000000
                )
            ) &&
            array_key_exists('layout', $data) &&
            array_key_exists('mapRevision', $data) &&
            in_array(
                $data['layout'],
                [null, 'map', 'none'],
                true
            ) &&
            (
                $data['layout'] !== 'none' ||
                $data['mode'] === 'general'
            ) &&
            (
                $data['layout'] === 'map'
                    ? is_int($data['mapRevision']) &&
                        $data['mapRevision'] > 0
                    : $data['mapRevision'] === null
            )
        );
    }

    private function result(
        string $eventId,
        ?array $data,
        mixed $mapRevision,
        ?array $commercial
    ): array {
        $layoutStale = (
            $data !== null &&
            $data['layout'] === 'map' &&
            $data['mapRevision'] !== $mapRevision
        );

        $commercialStale = (
            $data !== null &&
            $commercial !== null &&
            (
                ($commercial['mode'] ?? null)
                    !== $data['mode'] ||
                ($commercial['mapRevision'] ?? null)
                    !== $mapRevision ||
                $data['layout'] !== 'map'
            )
        );

        return [
            'code' => 200,

            'eventId' => $eventId,

            'exists' => $data !== null,

            'mapRevision' => $mapRevision,

            'layoutStale' => $layoutStale,

            'commercialStale' => $commercialStale,

            'setup' => $data === null
                ? null
                : [
                    'schemaVersion' => 1,

                    'eventId' => $eventId,

                    'status' => 'draft',

                    'revision' => $data['revision'],

                    'mode' => $data['mode'],

                    'layout' => $data['layout'],

                    'mapRevision' => $data['mapRevision'],

                    'capacityLimit' => $data['capacityLimit'] ?? null,

                    'createdAt' => $this->formatDate(
                        $data['createdAt'] ?? null
                    ),

                    'updatedAt' => $this->formatDate(
                        $data['updatedAt'] ?? null
                    ),
                ],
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