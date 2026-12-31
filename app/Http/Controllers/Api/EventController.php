<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use DateTimeImmutable;
use DateTimeInterface;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FieldValue;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Throwable;

class EventController extends Controller
{
    /**
     * Registrar un evento como borrador.
     */
    public function store(
        Request $request,
        FirestoreClient $firestore,
        AuditLogger $auditLogger
    ): JsonResponse {
        // Obtener la identidad del usuario.
        $uid = $request->attributes->get('firebase_uid');
        $role = $request->attributes->get('firebase_role');

        if (!is_string($uid) || $uid === '') {
            return response()->json([
                'message' => 'No fue posible verificar la identidad.',
            ], 401);
        }

        if (!in_array($role, ['seller', 'admin'], true)) {
            return response()->json([
                'message' => 'No tienes permisos para crear eventos.',
            ], 403);
        }

        // Comprobar los campos permitidos.
        $allowedFields = [
            'name',
            'description',
            'category',
            'venue',
            'location',
            'date',
            'endAt',
            'timezone',
        ];

        $unauthorizedFields = array_diff(
            array_keys($request->all()),
            $allowedFields
        );

        if (!empty($unauthorizedFields)) {
            return response()->json([
                'message' => 'Se enviaron campos no autorizados.',
            ], 422);
        }

        // Validar los datos del evento.
        $validator = Validator::make($request->all(), [
            'location' => ['sometimes', 'nullable', 'array:address,placeId'],
            'location.address' => ['nullable', 'string', 'max:500'],
            'location.placeId' => ['nullable', 'string', 'max:512'],
            'name' => ['required', 'string', 'min:3', 'max:150'],
            'description' => ['required', 'string', 'min:10', 'max:5000'],
            'category' => ['required', 'string', 'min:2', 'max:80'],
            'venue' => ['required', 'string', 'min:3', 'max:250'],
            'timezone' => ['required', 'timezone'],
            'date' => [
                'nullable',
                'required_with:endAt',
                'date_format:Y-m-d\TH:i:sP',
            ],
            'endAt' => [
                'nullable',
                'required_with:date',
                'date_format:Y-m-d\TH:i:sP',
                'after:date',
            ],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Los datos del evento no son válidos.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();

        if (isset($data['location'])) {
            $address = trim($data['location']['address'] ?? '');
            $placeId = trim($data['location']['placeId'] ?? '');

            $data['location'] = [
                'address' => $address !== '' ? $address : null,
                'placeId' => $placeId !== '' ? $placeId : null,
            ];

            if ($address === '' && $placeId === '') {
                return response()->json([
                    'message' => 'Debes proporcionar una ubicacion valida.',
                ], 422);
            }
        }

        // Limpiar los campos de texto.
        foreach (['name', 'description', 'category', 'venue'] as $field) {
            $data[$field] = trim($data[$field]);

            if ($data[$field] === '') {
                return response()->json([
                    'message' => 'Los datos del evento no son válidos.',
                    'errors' => [
                        $field => ['Este campo no puede estar vacío.'],
                    ],
                ], 422);
            }
        }

        try {
            // Preparar las referencias antes de la transacción.
            $document = $firestore
                ->collection('events')
                ->newDocument();

            $auditDocument = $firestore
                ->collection('audit_logs')
                ->newDocument();

            // Preparar los datos del evento.
            $event = [
                'sellerId' => $uid,
                'name' => $data['name'],
                'description' => $data['description'],
                'category' => $data['category'],
                'venue' => $data['venue'],
                'location' => $data['location'] ?? null,
                'timezone' => $data['timezone'],
                'imageUrl' => null,
                'date' => isset($data['date'])
                    ? new Timestamp(new DateTimeImmutable($data['date']))
                    : null,
                'endAt' => isset($data['endAt'])
                    ? new Timestamp(new DateTimeImmutable($data['endAt']))
                    : null,
                'status' => 'draft',
                'createdAt' => FieldValue::serverTimestamp(),
                'updatedAt' => FieldValue::serverTimestamp(),
            ];

            $eventId = $document->id();

            // Preparar la auditoría con el servicio centralizado.
            $auditData = $auditLogger->prepare(
                'created',
                'events',
                $eventId,
                $uid,
                $role,
                array_keys($data)
            );

            if ($auditData === null) {
                throw new RuntimeException(
                    'No fue posible preparar la auditoría.'
                );
            }

            // Guardar el evento y la auditoría en una transacción.
            \App\Services\FirestoreProtectedTransactionRunner::run($firestore,
                function (Transaction $transaction) use (
                    $document,
                    $auditDocument,
                    $event,
                    $auditData
                ): void {
                    $transaction->create($document, $event);

                    $transaction->create(
                        $auditDocument,
                        $auditData
                    );
                }
            );

            return response()->json([
                'message' => 'Evento registrado como borrador.',
                'event' => [
                    'id' => $eventId,
                    'sellerId' => $uid,
                    'name' => $event['name'],
                    'description' => $event['description'],
                    'category' => $event['category'],
                    'venue' => $event['venue'],
                    'location' => $event['location'] ?? null,
                    'timezone' => $event['timezone'],
                    'date' => $data['date'] ?? null,
                    'endAt' => $data['endAt'] ?? null,
                    'status' => 'draft',
                ],
            ], 201);

        } catch (Throwable $e) {
            (new \App\Services\AuditErrorService())->record(
                $firestore,
                'event_management',
                'events',
                $eventId ?? null,
                $uid,
                $role,
                $e,
                $eventId ?? null
            );

            Log::error('Error al registrar evento BluePass', [
                'exception' => get_class($e),
            ]);

            return response()->json([
                'message' => 'No fue posible registrar el evento.',
            ], 500);
        }
    }

    /**
     * Editar un evento existente.
     */
    public function update(
        Request $request,
        string $id,
        FirestoreClient $firestore,
        AuditLogger $auditLogger
    ): JsonResponse {
        // Obtener la identidad del usuario.
        $uid = $request->attributes->get('firebase_uid');
        $role = $request->attributes->get('firebase_role');

        if (!is_string($uid) || $uid === '') {
            return response()->json([
                'message' => 'No fue posible verificar la identidad.',
            ], 401);
        }

        if (!in_array($role, ['seller', 'admin'], true)) {
            return response()->json([
                'message' => 'No tienes permisos para editar eventos.',
            ], 403);
        }

        // Comprobar los campos permitidos.
        $allowedFields = [
            'name',
            'description',
            'category',
            'venue',
            'location',
            'date',
            'endAt',
            'timezone',
        ];

        $unauthorizedFields = array_diff(
            array_keys($request->all()),
            $allowedFields
        );

        if (!empty($unauthorizedFields)) {
            return response()->json([
                'message' => 'Se enviaron campos no autorizados.',
            ], 422);
        }

        if (empty($request->all())) {
            return response()->json([
                'message' => 'Debes proporcionar datos para actualizar.',
            ], 422);
        }

        // Validar únicamente los campos enviados.
        $validator = Validator::make($request->all(), [
            'location' => ['sometimes', 'nullable', 'array:address,placeId'],
            'location.address' => ['nullable', 'string', 'max:500'],
            'location.placeId' => ['nullable', 'string', 'max:512'],
            'name' => [
                'sometimes', 'required', 'string', 'min:3', 'max:150',
            ],
            'description' => [
                'sometimes', 'required', 'string', 'min:10', 'max:5000',
            ],
            'category' => [
                'sometimes', 'required', 'string', 'min:2', 'max:80',
            ],
            'venue' => [
                'sometimes', 'required', 'string', 'min:3', 'max:250',
            ],
            'timezone' => ['sometimes', 'required', 'timezone'],
            'date' => [
                'sometimes', 'required', 'date_format:Y-m-d\TH:i:sP',
            ],
            'endAt' => [
                'sometimes', 'required', 'date_format:Y-m-d\TH:i:sP',
            ],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Los datos del evento no son válidos.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();

        if (isset($data['location'])) {
            $address = trim($data['location']['address'] ?? '');
            $placeId = trim($data['location']['placeId'] ?? '');

            $data['location'] = [
                'address' => $address !== '' ? $address : null,
                'placeId' => $placeId !== '' ? $placeId : null,
            ];

            if ($address === '' && $placeId === '') {
                return response()->json([
                    'message' => 'Debes proporcionar una ubicacion valida.',
                ], 422);
            }
        }

        // Limpiar los campos de texto enviados.
        foreach (['name', 'description', 'category', 'venue'] as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = trim($data[$field]);

                if ($data[$field] === '') {
                    return response()->json([
                        'message' => 'Los datos del evento no son válidos.',
                        'errors' => [
                            $field => ['Este campo no puede estar vacío.'],
                        ],
                    ], 422);
                }
            }
        }

        try {
            // Buscar el documento del evento.
            $document = $firestore
                ->collection('events')
                ->document($id);

            // Comprobar permisos y fechas con los datos actuales.
            $result = \App\Services\FirestoreProtectedTransactionRunner::run($firestore,
                function (Transaction $transaction) use (
                    $firestore,
                    $document,
                    $id,
                    $uid,
                    $role,
                    $data,
                    $auditLogger
                ): array {
                    $snapshot = $transaction->snapshot($document);

                    if (!$snapshot->exists()) {
                        return [
                            'code' => 404,
                            'message' => 'El evento no existe.',
                        ];
                    }

                    $event = $snapshot->data();

                    if (!is_array($event)) {
                        return [
                            'code' => 500,
                            'message' => 'No fue posible obtener el evento.',
                        ];
                    }

                    // Comprobar la propiedad del evento.
                    if (
                        $role === 'seller' &&
                        ($event['sellerId'] ?? null) !== $uid
                    ) {
                        return [
                            'code' => 403,
                            'message' =>
                                'No tienes permisos para editar este evento.',
                        ];
                    }

                    // Obtener las fechas nuevas o existentes.
                    // BLUEPASS_COMMERCIAL_DATE_LOCK

                    if (
                        array_key_exists('date', $data) ||
                        array_key_exists('endAt', $data) ||
                        array_key_exists('timezone', $data)
                    ) {
                        $inventory = $transaction->snapshot(
                            $document
                                ->collection('accessInventory')
                                ->document('current')
                        );

                        if ($inventory->exists()) {
                            $manifest = $inventory->data();

                            $conflict = [
                                'code' => 409,
                                'message' =>
                                    'Solo puedes cambiar las fechas de un evento en borrador con inventario listo y sin ventas habilitadas.',
                            ];

                            if (
                                ($event['status'] ?? null) !== 'draft' ||
                                ($manifest['status'] ?? null) !== 'ready' ||
                                ($manifest['salesEnabled'] ?? null) !== false ||
                                ($manifest['seatsGenerated'] ?? null) !== true
                            ) {
                                return $conflict;
                            }

                            if (
                                array_key_exists('timezone', $data) &&
                                $data['timezone'] !== ($event['timezone'] ?? null)
                            ) {
                                return [
                                    'code' => 409,
                                    'message' =>
                                        'La zona horaria permanece protegida.',
                                ];
                            }

                            $configuration = $transaction->snapshot(
                                $document
                                    ->collection('accessConfigurations')
                                    ->document('draft')
                            );

                            if (!$configuration->exists()) {
                                return $conflict;
                            }

                            $commercial = $configuration->data();

                            if (
                                ($commercial['inventoryGenerated'] ?? null) !== true ||
                                ($commercial['revision'] ?? null) !==
                                    ($manifest['configurationRevision'] ?? null) ||
                                empty($commercial['categories']) ||
                                empty($manifest['ticketTypes'])
                            ) {
                                return $conflict;
                            }

                            $published = $transaction->snapshot(
                                $document
                                    ->collection('seatMaps')
                                    ->document('published')
                            );

                            if ($published->exists()) {
                                return $conflict;
                            }

                            $newStart = $data['date'] ?? ($event['date'] ?? null);
                            $newEnd = $data['endAt'] ?? ($event['endAt'] ?? null);

                            if ($newStart instanceof Timestamp) {
                                $newStart = $newStart->get();
                            }

                            if ($newEnd instanceof Timestamp) {
                                $newEnd = $newEnd->get();
                            }

                            if ($newStart instanceof DateTimeInterface) {
                                $newStart = $newStart->format(DateTimeInterface::ATOM);
                            }

                            if ($newEnd instanceof DateTimeInterface) {
                                $newEnd = $newEnd->format(DateTimeInterface::ATOM);
                            }

                            if (
                                !is_string($newStart) ||
                                !is_string($newEnd) ||
                                trim($newStart) === '' ||
                                trim($newEnd) === ''
                            ) {
                                return $conflict;
                            }

                            $eventStart = new DateTimeImmutable($newStart);
                            $eventEnd = new DateTimeImmutable($newEnd);

                            if (
                                $eventEnd <= $eventStart ||
                                $eventStart <= new DateTimeImmutable('now')
                            ) {
                                return [
                                    'code' => 422,
                                    'message' =>
                                        'El evento debe comenzar en el futuro y finalizar despues de su inicio.',
                                ];
                            }

                            foreach ($commercial['categories'] as $category) {
                                $saleStart = $category['saleStartAt'] ?? null;
                                $saleEnd = $category['saleEndAt'] ?? null;

                                if (
                                    !is_string($saleStart) ||
                                    !is_string($saleEnd) ||
                                    trim($saleStart) === '' ||
                                    trim($saleEnd) === ''
                                ) {
                                    return $conflict;
                                }

                                $saleStartDate = new DateTimeImmutable($saleStart);
                                $saleEndDate = new DateTimeImmutable($saleEnd);

                                if (
                                    $saleEndDate <= $saleStartDate ||
                                    $saleEndDate > $eventStart
                                ) {
                                    return [
                                        'code' => 422,
                                        'message' =>
                                            'Ajusta primero los periodos de venta en el paso 4. Deben finalizar antes del inicio del evento.',
                                    ];
                                }
                            }

                            foreach ($manifest['ticketTypes'] as $link) {
                                $ticketId = $link['ticketTypeId'] ?? null;

                                if (!is_string($ticketId) || $ticketId === '') {
                                    return $conflict;
                                }

                                $ticket = $transaction->snapshot(
                                    $document
                                        ->collection('ticketTypes')
                                        ->document($ticketId)
                                );

                                if (!$ticket->exists()) {
                                    return $conflict;
                                }

                                $ticketData = $ticket->data();

                                if (
                                    ($ticketData['status'] ?? null) !== 'inactive' ||
                                    ($ticketData['sold'] ?? null) !== 0 ||
                                    ($ticketData['reserved'] ?? null) !== 0
                                ) {
                                    return $conflict;
                                }
                            }
                        }
                    }

                    $start = $data['date'] ?? ($event['date'] ?? null);
                    $end = $data['endAt'] ?? ($event['endAt'] ?? null);

                    if ($start instanceof Timestamp) {
                        $start = $start->get();
                    }

                    if ($end instanceof Timestamp) {
                        $end = $end->get();
                    }

                    if ($start instanceof DateTimeInterface) {
                        $start = $start->format(DateTimeInterface::ATOM);
                    }

                    if ($end instanceof DateTimeInterface) {
                        $end = $end->format(DateTimeInterface::ATOM);
                    }

                    // Evitar una finalización anterior al inicio.
                    if (
                        $start !== null &&
                        $end !== null &&
                        new DateTimeImmutable($end)
                            <= new DateTimeImmutable($start)
                    ) {
                        return [
                            'code' => 422,
                            'message' => 'Los datos del evento no son válidos.',
                            'errors' => [
                                'endAt' => [
                                    'La finalización debe ser posterior al inicio.',
                                ],
                            ],
                        ];
                    }

                    // Preparar únicamente los campos modificados.
                    $updates = [];

                    foreach ($data as $field => $value) {
                        if (in_array($field, ['date', 'endAt'], true)) {
                            $value = new Timestamp(
                                new DateTimeImmutable($value)
                            );
                        }

                        $updates[] = [
                            'path' => $field,
                            'value' => $value,
                        ];
                    }

                    // Registrar la última modificación.
                    $updates[] = [
                        'path' => 'updatedAt',
                        'value' => FieldValue::serverTimestamp(),
                    ];

                    // Preparar la auditoría con el servicio centralizado.
                    $auditData = $auditLogger->prepare(
                        'updated',
                        'events',
                        $id,
                        $uid,
                        $role,
                        array_keys($data)
                    );

                    if ($auditData === null) {
                        throw new RuntimeException(
                            'No fue posible preparar la auditoría.'
                        );
                    }

                    $auditDocument = $firestore
                        ->collection('audit_logs')
                        ->newDocument();

                    // Actualizar el evento.
                    $transaction->update($document, $updates);

                    // Guardar la auditoría en la misma transacción.
                    $transaction->create(
                        $auditDocument,
                        $auditData
                    );

                    return [
                        'code' => 200,
                        'message' => 'Evento actualizado correctamente.',
                        'event' => array_merge(
                            [
                                'id' => $id,
                                'sellerId' => $event['sellerId'] ?? null,
                                'status' => $event['status'] ?? null,
                            ],
                            $data
                        ),
                    ];
                }
            );

            $statusCode = $result['code'] ?? 500;

            unset($result['code']);

            return response()->json(
                $result,
                $statusCode
            );

        } catch (Throwable $e) {
            (new \App\Services\AuditErrorService())->record(
                $firestore,
                'event_management',
                'events',
                $id,
                $uid,
                $role,
                $e,
                $id
            );

            Log::error('Error al actualizar evento BluePass', [
                'exception' => get_class($e),
            ]);

            return response()->json([
                'message' => 'No fue posible actualizar el evento.',
            ], 500);
        }
    }
}
