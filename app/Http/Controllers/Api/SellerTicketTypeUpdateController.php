<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\FirestoreTransactionService;
use DateTimeImmutable;
use Google\Cloud\Core\Exception\AbortedException;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

class SellerTicketTypeUpdateController extends Controller
{
    private const ALLOWED_FIELDS = [
        'currency',
        'capacity',
        'status',
        'price',
        'saleStartAt',
        'saleEndAt',
    ];

    private const EDITABLE_EVENT_STATUSES = [
        'draft',
        'published',
        'unpublished',
    ];

    private const TICKET_STATUSES = [
        'active',
        'inactive',
    ];

    public function update(
        Request $request,
        string $id,
        string $ticketTypeId,
        FirestoreClient $firestore
    ): JsonResponse {
        $uid = $request->attributes->get('firebase_uid');
        $role = $request->attributes->get('firebase_role');

        if (!$this->validId($uid)) {
            return $this->respond([
                'message' => 'Debes iniciar sesión.',
            ], 401);
        }

        if ($role !== 'seller') {
            return $this->respond([
                'message' => 'No tienes permisos para modificar tipos de boletos.',
            ], 403);
        }

        if (
            !$this->validId($id) ||
            !$this->validId($ticketTypeId)
        ) {
            return $this->respond([
                'message' => 'El evento o tipo de boleto no existe.',
            ], 404);
        }

        if (
            $request->query() !== [] ||
            $request->files->count() > 0
        ) {
            return $this->respond([
                'message' => 'Parámetros no permitidos.',
            ], 422);
        }

        $input = $request->all();

        $unexpectedFields = array_values(
            array_diff(
                array_keys($input),
                self::ALLOWED_FIELDS
            )
        );

        if ($unexpectedFields !== []) {
            return $this->respond([
                'message' => 'Se enviaron campos no autorizados.',
                'errors' => [
                    'fields' => $unexpectedFields,
                ],
            ], 422);
        }

        if ($input === []) {
            return $this->respond([
                'message' => 'Debes proporcionar al menos un campo para actualizar.',
            ], 422);
        }

        $validator = Validator::make($input, [
            'price' => [
                'sometimes',
                'required',
                'integer',
                'min:0',
                'max:10000000',
            ],
            'saleStartAt' => [
                'sometimes',
                'required',
                'string',
                'max:35',
            ],
            'saleEndAt' => [
                'sometimes',
                'required',
                'string',
                'max:35',
            ],
            'currency' => [
                'sometimes',
                'required',
                'string',
                'in:MXN',
            ],
            'capacity' => [
                'sometimes',
                'required',
                'integer',
                'min:1',
                'max:1000000',
            ],
            'status' => [
                'sometimes',
                'required',
                'string',
                'in:active,inactive',
            ],
        ]);

        if ($validator->fails()) {
            return $this->respond([
                'message' => 'Los datos del tipo de boleto no son válidos.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $changes = $validator->validated();

        if (array_key_exists('price', $changes)) {
            $changes['price'] = (int) $changes['price'];
        }

        $hasStart = array_key_exists('saleStartAt', $changes);
        $hasEnd = array_key_exists('saleEndAt', $changes);

        if ($hasStart !== $hasEnd) {
            return $this->respond([
                'message' =>
                    'Debes enviar el inicio y fin de venta juntos.',
            ], 422);
        }

        if (array_key_exists('capacity', $changes)) {
            $changes['capacity'] = (int) $changes['capacity'];
        }

        try {
            $userDocument = $firestore
                ->collection('users')
                ->document($uid);

            $eventDocument = $firestore
                ->collection('events')
                ->document($id);

            $ticketCollection = $eventDocument
                ->collection('ticketTypes');

            $ticketDocument = $ticketCollection
                ->document($ticketTypeId);

            $auditDocument = $firestore
                ->collection('audit_logs')
                ->newDocument();

            $result = app(FirestoreTransactionService::class)->run(
                $firestore,
                function (Transaction $transaction) use (
                    $userDocument,
                    $eventDocument,
                    $ticketCollection,
                    $ticketDocument,
                    $auditDocument,
                    $uid,
                    $id,
                    $ticketTypeId,
                    $changes
                ): array {
                    // Todas las lecturas antes de las escrituras.
                    $userSnapshot = $transaction->snapshot(
                        $userDocument
                    );

                    $user = $userSnapshot->exists()
                        ? $userSnapshot->data()
                        : null;

                    if (
                        !is_array($user) ||
                        ($user['authSubject'] ?? null) !== $uid ||
                        ($user['role'] ?? null) !== 'seller' ||
                        ($user['status'] ?? null) !== 'active'
                    ) {
                        return $this->failure(
                            403,
                            'El vendedor no está autorizado.'
                        );
                    }

                    $eventSnapshot = $transaction->snapshot(
                        $eventDocument
                    );

                    $event = $eventSnapshot->exists()
                        ? $eventSnapshot->data()
                        : null;

                    // No revelar eventos de otros vendedores.
                    if (
                        !is_array($event) ||
                        ($event['sellerId'] ?? null) !== $uid
                    ) {
                        return $this->failure(
                            404,
                            'El evento no existe.'
                        );
                    }

                    if (!in_array(
                        $event['status'] ?? null,
                        self::EDITABLE_EVENT_STATUSES,
                        true
                    )) {
                        return $this->failure(
                            409,
                            'El estado del evento no permite modificar sus boletos.'
                        );
                    }

                    $ticketSnapshot = $transaction->snapshot(
                        $ticketDocument
                    );

                    if (!$ticketSnapshot->exists()) {
                        return $this->failure(
                            404,
                            'El tipo de boleto no existe.'
                        );
                    }

                    $ticket = $ticketSnapshot->data();

                    if (!is_array($ticket)) {
                        return $this->failure(
                            409,
                            'Los datos del tipo de boleto son inconsistentes.'
                        );
                    }

                    // SEAT_MAP_MANAGED_TICKET_LOCK

                    if (
                        ($ticket['source'] ?? null)
                            === 'seat_map'
                    ) {
                        return $this->failure(
                            409,
                            'Este boleto se administra desde el croquis del evento.'
                        );
                    }

                    $capacity = $ticket['capacity'] ?? null;
                    $sold = $ticket['sold'] ?? null;
                    $reserved = $ticket['reserved'] ?? null;
                    $currentStatus = $ticket['status'] ?? null;

                    // No operar sobre inventarios inconsistentes.
                    if (
                        !is_int($capacity) ||
                        !is_int($sold) ||
                        !is_int($reserved) ||
                        $capacity < 1 ||
                        $sold < 0 ||
                        $reserved < 0 ||
                        $sold > $capacity ||
                        $reserved > ($capacity - $sold) ||
                        !in_array(
                            $currentStatus,
                            self::TICKET_STATUSES,
                            true
                        )
                    ) {
                        return $this->failure(
                            409,
                            'El inventario actual es inconsistente.'
                        );
                    }

                    $changingPrice =
                        array_key_exists('price', $changes);

                    $changingPeriod =
                        array_key_exists('saleStartAt', $changes);

                    if ($changingPrice || $changingPeriod) {
                        if (
                            ($event['status'] ?? null) !== 'draft' ||
                            $sold > 0 ||
                            $reserved > 0
                        ) {
                            return $this->failure(
                                409,
                                'Solo puedes modificar precios y periodos en borradores sin ventas ni reservas.'
                            );
                        }

                        if ($changingPeriod) {
                            try {
                                $period = app(
                                    \App\Services\SeatMapSalePeriodValidator::class
                                )->validate(
                                    $changes['saleStartAt'],
                                    $changes['saleEndAt'],
                                    $event
                                );

                            } catch (
                                \Illuminate\Validation\ValidationException $exception
                            ) {
                                return $this->failure(
                                    422,
                                    $exception->errors()['salePeriod'][0]
                                        ?? 'El periodo de venta no es valido.'
                                );
                            }

                            $changes['saleStartAt'] = new Timestamp(
                                new DateTimeImmutable(
                                    $period['saleStartAt']
                                )
                            );

                            $changes['saleEndAt'] = new Timestamp(
                                new DateTimeImmutable(
                                    $period['saleEndAt']
                                )
                            );
                        }
                    }

                    $newCapacity = $changes['capacity']
                        ?? $capacity;

                    $newStatus = $changes['status']
                        ?? $currentStatus;

                    $newCurrency = $changes['currency']
                        ?? ($ticket['currency'] ?? null);

                    $minimumCapacity = $sold + $reserved;

                    // Respetar boletos vendidos y reservados.
                    if ($newCapacity < $minimumCapacity) {
                        return [
                            'code' => 409,
                            'message' =>
                                'El cupo no puede ser inferior a los boletos vendidos y reservados.',
                            'errors' => [
                                'capacity' => [
                                    'La capacidad mínima permitida es '
                                    . $minimumCapacity . '.',
                                ],
                            ],
                            'inventory' => [
                                'capacity' => $capacity,
                                'sold' => $sold,
                                'reserved' => $reserved,
                                'minimumCapacity' => $minimumCapacity,
                                'available' =>
                                    $capacity - $minimumCapacity,
                            ],
                        ];
                    }

                    if ($newCurrency !== 'MXN') {
                        return $this->failure(
                            409,
                            'La moneda del tipo de boleto debe ser MXN.'
                        );
                    }

                    $deactivating =
                        $currentStatus === 'active' &&
                        $newStatus === 'inactive';

                    // Proteger las reservas que todavía
                    // comprometen inventario.
                    if ($deactivating && $reserved > 0) {
                        return $this->failure(
                            409,
                            'No puedes desactivar un tipo de boleto con reservas pendientes de confirmar o liberar.'
                        );
                    }

                    // Mantener la regla de publicación de HU-17.
                    if (
                        $deactivating &&
                        ($event['status'] ?? null) === 'published'
                    ) {
                        $query = $ticketCollection
                            ->where('status', '=', 'active')
                            ->limit(2);

                        $anotherActiveType = false;

                        foreach (
                            $transaction->runQuery($query)
                            as $snapshot
                        ) {
                            if (
                                $snapshot->exists() &&
                                $snapshot->id() !== $ticketTypeId
                            ) {
                                $anotherActiveType = true;

                                break;
                            }
                        }

                        if (!$anotherActiveType) {
                            return $this->failure(
                                409,
                                'Un evento publicado necesita al menos un tipo de boleto activo.'
                            );
                        }
                    }

                    $capacityProtected = false;

                    if ($newCapacity !== $capacity) {
                        try {
                            $capacityProtected = app(
                                \App\Services\GeneralAdmissionCapacityService::class
                            )->validateChange(
                                $transaction,
                                $eventDocument,
                                $event,
                                $newCapacity,
                                $ticketTypeId,
                                $capacity
                            );

                        } catch (\DomainException $exception) {
                            return $this->failure(
                                422,
                                $exception->getMessage()
                            );
                        }
                    }

                    $updates = [];
                    $changedFields = [];
                    $previousValues = [];
                    $newValues = [];

                    foreach ($changes as $field => $value) {
                        $previousValue = $ticket[$field] ?? null;

                        $sameDate =
                            $previousValue instanceof Timestamp &&
                            $value instanceof Timestamp &&
                            $previousValue->get()->format('U.u') ===
                                $value->get()->format('U.u');

                        if (
                            array_key_exists($field, $ticket) &&
                            ($ticket[$field] === $value || $sameDate)
                        ) {
                            continue;
                        }

                        $updates[] = [
                            'path' => $field,
                            'value' => $value,
                        ];

                        $changedFields[] = $field;

                        $previousValues[$field] =
                            $ticket[$field] ?? null;

                        $newValues[$field] = $value;
                    }

                    // Una solicitud sin cambios no genera
                    // escrituras ni auditorías duplicadas.
                    if ($updates === []) {
                        return [
                            'code' => 200,
                            'message' =>
                                'El tipo de boleto ya tiene la configuración solicitada.',
                            'changed' => false,
                            'ticketType' => $this->formatTicketType(
                                $id,
                                $ticketTypeId,
                                $ticket
                            ),
                        ];
                    }

                    $timestamp = new Timestamp(
                        new DateTimeImmutable()
                    );

                    $updates[] = [
                        'path' => 'updatedAt',
                        'value' => $timestamp,
                    ];

                    if ($capacityProtected) {
                        $transaction->update(
                            $eventDocument,
                            [
                                [
                                    'path' => 'updatedAt',
                                    'value' => $timestamp,
                                ],
                            ]
                        );
                    }

                    // Guardar configuración y auditoría
                    // en una misma transacción.
                    $transaction->update(
                        $ticketDocument,
                        $updates
                    );

                    $transaction->create(
                        $auditDocument,
                        [
                            'action' => 'updated',
                            'resourceType' => 'ticketTypes',
                            'resourceId' =>
                                $id . ':' . $ticketTypeId,
                            'actorId' => $uid,
                            'actorRole' => 'seller',
                            'eventId' => $id,
                            'sellerId' => $uid,
                            'ticketTypeId' => $ticketTypeId,
                            'changedFields' => $changedFields,
                            'previousValues' => $previousValues,
                            'newValues' => $newValues,
                            'result' => 'success',
                            'schemaVersion' => 1,
                            'createdAt' => $timestamp,
                        ]
                    );

                    return [
                        'code' => 200,
                        'message' =>
                            'Tipo de boleto actualizado correctamente.',
                        'changed' => true,
                        'ticketType' => $this->formatTicketType(
                            $id,
                            $ticketTypeId,
                            array_replace($ticket, $changes)
                        ),
                    ];
                }
            );

            $statusCode = $result['code'] ?? 500;

            unset($result['code']);

            return $this->respond(
                $result,
                $statusCode
            );

        } catch (AbortedException $exception) {
            return $this->respond([
                'message' =>
                    'El inventario está siendo actualizado. Intenta nuevamente.',
            ], 503)->header('Retry-After', '1');

        } catch (Throwable $exception) {
            Log::error(
                'Error al actualizar tipo de boleto BluePass',
                [
                    'eventId' => $id,
                    'ticketTypeId' => $ticketTypeId,
                    'exception' => get_class($exception),
                ]
            );

            return $this->respond([
                'message' =>
                    'No fue posible actualizar el tipo de boleto.',
            ], 500);
        }
    }

    private function formatTicketType(
        string $eventId,
        string $ticketTypeId,
        array $ticket
    ): array {
        return [
            'id' => $ticketTypeId,
            'eventId' => $eventId,
            'name' => $ticket['name'] ?? null,
            'description' => $ticket['description'] ?? null,
            'category' => $ticket['category'] ?? null,
            'price' => $ticket['price'] ?? null,

            'saleStartAt' => $this->formatSaleDate(
                $ticket['saleStartAt'] ?? null
            ),

            'saleEndAt' => $this->formatSaleDate(
                $ticket['saleEndAt'] ?? null
            ),
            'currency' => $ticket['currency'] ?? null,
            'capacity' => $ticket['capacity'],
            'sold' => $ticket['sold'],
            'reserved' => $ticket['reserved'],
            'available' =>
                $ticket['capacity']
                - $ticket['sold']
                - $ticket['reserved'],
            'status' => $ticket['status'],
        ];
    }

    private function formatSaleDate(mixed $value): ?string
    {
        if ($value instanceof Timestamp) {
            $value = $value->get();
        }

        return $value instanceof \DateTimeInterface
            ? $value->format(DATE_ATOM)
            : null;
    }

    private function validId(mixed $value): bool
    {
        return is_string($value)
            && preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $value
            ) === 1;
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

    private function respond(
        array $data,
        int $status = 200
    ): JsonResponse {
        return response()
            ->json($data, $status)
            ->header(
                'Cache-Control',
                'private, no-store'
            );
    }
}