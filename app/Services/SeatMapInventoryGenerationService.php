<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use Illuminate\Validation\ValidationException;

final class SeatMapInventoryGenerationService
{
    public function __construct(
        private readonly FirestoreTransactionService $transactions,
        private readonly SeatMapCommercialValidator $validator
    ) {
    }

    public function generate(
        FirestoreClient $firestore,
        string $uid,
        string $eventId,
        array $input
    ): array {
        $this->validateInput($input);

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

        $configRef = $eventRef
            ->collection('accessConfigurations')
            ->document('draft');

        $manifestRef = $eventRef
            ->collection('accessInventory')
            ->document('current');

        $tickets = $eventRef
            ->collection('ticketTypes');

        $auditRef = $firestore
            ->collection('audit_logs')
            ->newDocument();

        return $this->transactions->run(
            $firestore,
            function (Transaction $transaction) use (
                $uid,
                $eventId,
                $input,
                $userRef,
                $eventRef,
                $setupRef,
                $mapRef,
                $configRef,
                $manifestRef,
                $tickets,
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

                $eventData = $event->data();

                if (($eventData['status'] ?? null) !== 'draft') {
                    return $this->failure(
                        409,
                        'Solo se permite generar inventario en borradores.'
                    );
                }

                $setup = $transaction->snapshot($setupRef);

                $map = $transaction->snapshot($mapRef);

                $configuration = $transaction->snapshot(
                    $configRef
                );

                $manifest = $transaction->snapshot(
                    $manifestRef
                );

                if (
                    !$setup->exists() ||
                    !$map->exists() ||
                    !$configuration->exists()
                ) {
                    return $this->failure(
                        409,
                        'Completa la modalidad, el croquis y los precios.'
                    );
                }

                $setupData = $setup->data();

                $mapData = $map->data();

                $configData = $configuration->data();

                foreach (
                    [$setupData, $mapData, $configData] as $data
                ) {
                    if (
                        ($data['schemaVersion'] ?? null) !== 1 ||
                        ($data['sellerId'] ?? null) !== $uid ||
                        ($data['eventId'] ?? null) !== $eventId ||
                        ($data['status'] ?? null) !== 'draft'
                    ) {
                        return $this->failure(
                            409,
                            'Configuracion del evento inconsistente.'
                        );
                    }
                }

                $mode = $setupData['mode'] ?? null;

                if (
                    !in_array(
                        $mode,
                        ['zones', 'numbered', 'mixed'],
                        true
                    ) ||
                    ($setupData['layout'] ?? null) !== 'map' ||
                    ($configData['mode'] ?? null) !== $mode
                ) {
                    return $this->failure(
                        409,
                        'La modalidad comercial no coincide.'
                    );
                }

                if (
                    ($setupData['revision'] ?? null)
                        !== $input['setupRevision'] ||
                    ($mapData['revision'] ?? null)
                        !== $input['mapRevision'] ||
                    ($setupData['mapRevision'] ?? null)
                        !== $input['mapRevision'] ||
                    ($configData['mapRevision'] ?? null)
                        !== $input['mapRevision'] ||
                    ($configData['revision'] ?? null)
                        !== $input['configurationRevision']
                ) {
                    return $this->failure(
                        409,
                        'Las revisiones cambiaron. Recarga el evento.'
                    );
                }

                $generated =
                    $configData['inventoryGenerated'] ?? null;

                // Una repeticion de la misma operacion no
                // debe generar nuevos tipos ni reiniciar cupos.

                if ($manifest->exists()) {
                    $existing = $manifest->data();

                    if (
                        $generated === true &&
                        ($existing['eventId'] ?? null) === $eventId &&
                        ($existing['sellerId'] ?? null) === $uid &&
                        ($existing['setupRevision'] ?? null)
                            === $input['setupRevision'] &&
                        ($existing['mapRevision'] ?? null)
                            === $input['mapRevision'] &&
                        ($existing['configurationRevision'] ?? null)
                            === $input['configurationRevision']
                    ) {
                        return [
                            'code' => 200,

                            'eventId' => $eventId,

                            'generated' => true,

                            'changed' => false,

                            'inventory' => $this->format(
                                $existing
                            ),
                        ];
                    }

                    return $this->failure(
                        409,
                        'Ya existe un inventario asociado al evento.'
                    );
                }

                if ($generated !== false) {
                    return $this->failure(
                        409,
                        'Estado comercial inconsistente.'
                    );
                }

                if (!is_string(
                    $mapData['documentJson'] ?? null
                )) {
                    return $this->failure(
                        409,
                        'Croquis inconsistente.'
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

                $categories = $configData['categories'] ?? null;

                if (
                    !is_array($categories) ||
                    !array_is_list($categories) ||
                    count($categories) < 1 ||
                    count($categories) > 100
                ) {
                    return $this->failure(
                        409,
                        'Categorias comerciales invalidas.'
                    );
                }

                $prices = [];

                foreach ($categories as $category) {
                    if (
                        !is_array($category) ||
                        !is_string(
                            $category['categoryId'] ?? null
                        ) ||
                        !is_int($category['price'] ?? null) ||
                        empty($category['saleStartAt']) ||
                        empty($category['saleEndAt'])
                    ) {
                        throw ValidationException::withMessages([
                            'categories' => [
                                'Completa precios y periodos de venta.',
                            ],
                        ]);
                    }

                    $prices[] = [
                        'categoryId' =>
                            $category['categoryId'],

                        'price' =>
                            $category['price'],

                        'description' =>
                            $category['description'] ?? '',

                        'saleStartAt' =>
                            $category['saleStartAt'],

                        'saleEndAt' =>
                            $category['saleEndAt'],
                    ];
                }

                // Recalcular capacidad y validar nuevamente
                // los precios y fechas desde el croquis real.

                $validated = $this->validator->validate(
                    [
                        'revision' => 0,

                        'mapRevision' =>
                            $input['mapRevision'],

                        'mode' => $mode,

                        'prices' => $prices,
                    ],
                    $document,
                    $eventData
                );

                $capacityLimit = $setupData['capacityLimit'] ?? null;

                if (
                    $capacityLimit !== null &&
                    (
                        !is_int($capacityLimit) ||
                        $capacityLimit < 1 ||
                        $capacityLimit > 1000000 ||
                        $validated['capacity']['total'] !== $capacityLimit
                    )
                ) {
                    return $this->failure(
                        422,
                        'El inventario no coincide con la capacidad configurada.'
                    );
                }

                // No sustituir tipos manuales ni inventarios
                // que puedan tener pedidos asociados.

                foreach (
                    $transaction->runQuery(
                        $tickets->limit(1)
                    ) as $existingTicket
                ) {
                    if ($existingTicket->exists()) {
                        return $this->failure(
                            409,
                            'El evento ya tiene tipos de boletos. No se sobrescribiran.'
                        );
                    }
                }

                $now = new Timestamp(
                    new DateTimeImmutable()
                );

                $pendingTickets = [];

                $links = [];

                foreach (
                    $validated['categories'] as $category
                ) {
                    $capacity = $category['capacity'];

                    if (
                        !is_int($capacity) ||
                        $capacity < 1 ||
                        $capacity > 1000000
                    ) {
                        throw ValidationException::withMessages([
                            'capacity' => [
                                'Capacidad comercial fuera del limite permitido.',
                            ],
                        ]);
                    }

                    $categoryId = $category['categoryId'];

                    $ticketTypeId = 'map_' . hash(
                        'sha256',
                        $categoryId
                    );

                    $pendingTickets[] = [
                        'reference' =>
                            $tickets->document(
                                $ticketTypeId
                            ),

                        'data' => [
                            'eventId' => $eventId,

                            'sellerId' => $uid,

                            'name' => $category['name'],

                            'description' =>
                                $category['description'],

                            'category' =>
                                $category['category'],

                            'price' => $category['price'],

                            'currency' => 'MXN',

                            'capacity' => $capacity,

                            'sold' => 0,

                            'reserved' => 0,

                            // No habilitar ventas hasta completar
                            // publicacion y reservas individuales.

                            'status' => 'inactive',

                            'saleStartAt' => new Timestamp(
                                new DateTimeImmutable(
                                    $category['saleStartAt']
                                )
                            ),

                            'saleEndAt' => new Timestamp(
                                new DateTimeImmutable(
                                    $category['saleEndAt']
                                )
                            ),

                            'source' => 'seat_map',

                            'accessCategoryId' =>
                                $categoryId,

                            'accessMode' => $mode,

                            'generalCapacity' =>
                                $category['general'],

                            'numberedCapacity' =>
                                $category['numbered'],

                            'mapRevision' =>
                                $input['mapRevision'],

                            'createdAt' => $now,

                            'updatedAt' => $now,
                        ],
                    ];

                    $links[] = [
                        'categoryId' => $categoryId,

                        'ticketTypeId' => $ticketTypeId,

                        'name' => $category['name'],

                        'capacity' => $capacity,

                        'general' => $category['general'],

                        'numbered' => $category['numbered'],

                        'elementIds' =>
                            $category['elementIds'],

                        'price' => $category['price'],

                        'currency' => 'MXN',

                        'status' => 'inactive',
                    ];
                }

                $inventory = [
                    'schemaVersion' => 1,

                    'eventId' => $eventId,

                    'sellerId' => $uid,

                    'mode' => $mode,

                    'status' => 'prepared',

                    'setupRevision' =>
                        $input['setupRevision'],

                    'mapRevision' =>
                        $input['mapRevision'],

                    'configurationRevision' =>
                        $input['configurationRevision'],

                    'capacity' =>
                        $validated['capacity'],

                    'ticketTypes' => $links,

                    'seatsGenerated' => false,

                    'salesEnabled' => false,

                    'createdAt' => $now,

                    'updatedAt' => $now,
                ];

                // Todas las validaciones y lecturas anteriores
                // terminan antes de comenzar las escrituras.

                foreach ($pendingTickets as $ticket) {
                    $transaction->create(
                        $ticket['reference'],
                        $ticket['data']
                    );
                }

                $transaction->create(
                    $manifestRef,
                    $inventory
                );

                $transaction->update(
                    $configRef,
                    [
                        [
                            'path' => 'inventoryGenerated',

                            'value' => true,
                        ],
                        [
                            'path' => 'updatedAt',

                            'value' => $now,
                        ],
                    ]
                );

                $transaction->create(
                    $auditRef,
                    [
                        'schemaVersion' => 1,

                        'actorId' => $uid,

                        'actorRole' => 'seller',

                        'eventId' => $eventId,

                        'sellerId' => $uid,

                        'action' => 'seat_map_inventory_generated',

                        'resourceType' => 'accessInventory',

                        'resourceId' => $eventId,

                        'result' => 'success',

                        'ticketTypeCount' => count($links),

                        'capacity' =>
                            $validated['capacity']['total'],

                        'createdAt' => $now,
                    ]
                );

                return [
                    'code' => 200,

                    'eventId' => $eventId,

                    'generated' => true,

                    'changed' => true,

                    'inventory' =>
                        $this->format($inventory),
                ];
            }
        );
    }

    public function show(
        FirestoreClient $firestore,
        string $uid,
        string $eventId
    ): array {
        return $this->transactions->run(
            $firestore,
            function (Transaction $transaction) use (
                $firestore,
                $uid,
                $eventId
            ): array {
                $user = $transaction->snapshot(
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
                    return $this->failure(
                        403,
                        'Acceso no autorizado.'
                    );
                }

                $eventRef = $firestore
                    ->collection('events')
                    ->document($eventId);

                $event = $transaction->snapshot(
                    $eventRef
                );

                if (
                    !$event->exists() ||
                    ($event->data()['sellerId'] ?? null) !== $uid
                ) {
                    return $this->failure(
                        404,
                        'Evento no encontrado.'
                    );
                }

                $manifest = $transaction->snapshot(
                    $eventRef
                        ->collection('accessInventory')
                        ->document('current')
                );

                if (!$manifest->exists()) {
                    return [
                        'code' => 200,

                        'eventId' => $eventId,

                        'generated' => false,

                        'inventory' => null,
                    ];
                }

                $data = $manifest->data();

                if (
                    ($data['eventId'] ?? null) !== $eventId ||
                    ($data['sellerId'] ?? null) !== $uid
                ) {
                    return $this->failure(
                        409,
                        'Inventario inconsistente.'
                    );
                }

                return [
                    'code' => 200,

                    'eventId' => $eventId,

                    'generated' => true,

                    'inventory' =>
                        $this->format($data),
                ];
            }
        );
    }

    private function validateInput(array $input): void
    {
        $fields = [
            'setupRevision',
            'mapRevision',
            'configurationRevision',
        ];

        if (
            count($input) !== count($fields) ||
            array_diff(
                array_keys($input),
                $fields
            )
        ) {
            throw ValidationException::withMessages([
                'inventory' => [
                    'Campos no autorizados.',
                ],
            ]);
        }

        foreach ($fields as $field) {
            $value = $input[$field] ?? null;

            if (
                !is_int($value) ||
                $value < 1 ||
                $value > 2147483647
            ) {
                throw ValidationException::withMessages([
                    $field => [
                        'Revision invalida.',
                    ],
                ]);
            }
        }
    }

    private function format(array $inventory): array
    {
        unset($inventory['sellerId']);

        foreach (
            ['createdAt', 'updatedAt'] as $field
        ) {
            $value = $inventory[$field] ?? null;

            $inventory[$field] =
                $value instanceof Timestamp
                    ? $value->get()->format(DATE_ATOM)
                    : null;
        }

        return $inventory;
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