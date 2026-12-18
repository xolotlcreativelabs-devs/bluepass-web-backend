<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use DateTimeInterface;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FieldPath;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

class SellerEventTicketTypeController extends Controller
{
    private const EVENT_STATUSES = [
        'draft',
        'published',
        'unpublished',
        'cancelled',
    ];

    private const TICKET_STATUSES = [
        'active',
        'inactive',
    ];

    /**
     * Consultar los tipos de boletos de un evento
     * exclusivamente desde el portal del vendedor.
     */
    public function index(
        Request $request,
        string $id,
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
            return $this->forbidden();
        }

        if (!$this->validId($id)) {
            return $this->notFound();
        }

        // Permitir únicamente parámetros de consulta.
        $parameters = $request->query();

        if (
            array_diff(
                array_keys($parameters),
                ['limit', 'cursor']
            ) ||
            !$this->validBody($request)
        ) {
            return $this->respond([
                'message' => 'Parámetros no permitidos.',
            ], 422);
        }

        $validator = Validator::make($parameters, [
            'limit' => [
                'sometimes',
                'required',
                'integer',
                'min:1',
                'max:100',
            ],
            'cursor' => [
                'sometimes',
                'required',
                'string',
                'regex:/\A[A-Za-z0-9_-]{1,128}\z/',
            ],
        ]);

        if ($validator->fails()) {
            return $this->respond([
                'message' => 'Parámetros de consulta inválidos.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $filters = $validator->validated();

        $limit = (int) ($filters['limit'] ?? 100);

        try {
            // Confirmar que el vendedor siga autorizado.
            if (!$this->activeSeller($firestore, $uid)) {
                return $this->forbidden();
            }

            $eventDocument = $firestore
                ->collection('events')
                ->document($id);

            $eventSnapshot = $eventDocument->snapshot();

            if (!$eventSnapshot->exists()) {
                return $this->notFound();
            }

            $event = $eventSnapshot->data();

            if (
                !is_array($event) ||
                ($event['sellerId'] ?? null) !== $uid ||
                !in_array(
                    $event['status'] ?? null,
                    self::EVENT_STATUSES,
                    true
                )
            ) {
                return $this->notFound();
            }

            // No filtrar por estado del tipo de boleto.
            // Incluir activos e inactivos.
            $collection = $eventDocument
                ->collection('ticketTypes');

            $query = $collection
                ->orderBy(FieldPath::documentId())
                ->limit($limit + 1);

            // Continuar la consulta desde el último documento.
            if (isset($filters['cursor'])) {
                $cursor = $collection
                    ->document($filters['cursor'])
                    ->snapshot();

                if (!$cursor->exists()) {
                    return $this->respond([
                        'message' => 'El cursor no es válido.',
                    ], 422);
                }

                $query = $query->startAfter($cursor);
            }

            $ticketTypes = [];
            $hasNextPage = false;
            $lastId = null;

            foreach ($query->documents() as $snapshot) {
                if (!$snapshot->exists()) {
                    continue;
                }

                if (count($ticketTypes) >= $limit) {
                    $hasNextPage = true;
                    break;
                }

                $ticket = $snapshot->data();

                if (!is_array($ticket)) {
                    return $this->respond([
                        'message' =>
                            'El evento contiene tipos de boletos con datos inválidos.',
                    ], 409);
                }

                $lastId = $snapshot->id();

                $ticketTypes[] = $this->formatTicketType(
                    $id,
                    $lastId,
                    $ticket
                );
            }

            // Confirmar que el evento siga perteneciendo al vendedor.
            $currentEvent = $eventDocument->snapshot();

            if (
                !$currentEvent->exists() ||
                ($currentEvent->data()['sellerId'] ?? null) !== $uid
            ) {
                return $this->notFound();
            }

            // Verificar nuevamente los permisos.
            if (!$this->activeSeller($firestore, $uid)) {
                return $this->forbidden();
            }

            return $this->respond([
                'message' =>
                    'Tipos de boletos consultados correctamente.',

                'eventId' => $id,

                'eventStatus' => $event['status'],

                'ticketTypes' => $ticketTypes,

                'count' => count($ticketTypes),

                'pagination' => [
                    'limit' => $limit,
                    'hasNextPage' => $hasNextPage,
                    'nextCursor' => $hasNextPage
                        ? $lastId
                        : null,
                ],
            ]);

        } catch (Throwable $exception) {
            Log::error(
                'Error al consultar tipos de boletos del vendedor',
                [
                    'eventId' => $id,
                    'exception' => get_class($exception),
                ]
            );

            return $this->respond([
                'message' =>
                    'No fue posible consultar los tipos de boletos.',
            ], 500);
        }
    }

    /**
     * Exponer únicamente los campos autorizados.
     */
    private function formatTicketType(
        string $eventId,
        string $ticketTypeId,
        array $ticket
    ): array {
        $status = $ticket['status'] ?? null;

        $availability = [];

        $capacity = $this->safeInteger($ticket['capacity'] ?? null);
        $sold = $this->safeInteger($ticket['sold'] ?? null);
        $reserved = $this->safeInteger($ticket['reserved'] ?? null);

        if (($ticket['source'] ?? null) === 'seat_map') {
            try {
                $counters = app(
                    \App\Services\SeatMapCapacityService::class
                )->counters($ticket);

                $availability = [
                    'sold' => $counters['sold'],
                    'reserved' => $counters['reserved'],
                    'available' =>
                        $counters['capacity']
                        - $counters['sold']
                        - $counters['reserved'],

                    'generalAvailable' =>
                        $counters['generalCapacity']
                        - $counters['generalSold']
                        - $counters['generalReserved'],

                    'numberedAvailable' =>
                        $counters['numberedCapacity']
                        - $counters['numberedSold']
                        - $counters['numberedReserved'],
                ];

            } catch (\DomainException $exception) {
                // No mostrar disponibilidad cuando los datos
                // del inventario no sean consistentes.
                $availability = [];
            }

        } elseif (
            $capacity !== null &&
            $sold !== null &&
            $reserved !== null &&
            $sold <= $capacity &&
            $reserved <= $capacity - $sold
        ) {
            $availability = [
                'sold' => $sold,
                'reserved' => $reserved,
                'available' => $capacity - $sold - $reserved,
            ];
        }

        return [
            ...$availability,
            'id' => $ticketTypeId,

            'eventId' => $eventId,

            'name' => $this->safeString(
                $ticket['name'] ?? null
            ),

            'description' => $this->safeString(
                $ticket['description'] ?? null
            ),

            'category' => $this->safeString(
                $ticket['category'] ?? null
            ),

            'price' => $this->safeInteger(
                $ticket['price'] ?? null
            ),

            'currency' => $this->safeString(
                $ticket['currency'] ?? null
            ),

            'capacity' => $this->safeInteger(
                $ticket['capacity'] ?? null
            ),

            'status' => in_array(
                $status,
                self::TICKET_STATUSES,
                true
            ) ? $status : null,

            'saleStartAt' => $this->formatDate(
                $ticket['saleStartAt'] ?? null
            ),

            'saleEndAt' => $this->formatDate(
                $ticket['saleEndAt'] ?? null
            ),
        ];
    }

    /**
     * Verificar los permisos actuales del vendedor.
     */
    private function activeSeller(
        FirestoreClient $firestore,
        string $uid
    ): bool {
        $snapshot = $firestore
            ->collection('users')
            ->document($uid)
            ->snapshot();

        if (!$snapshot->exists()) {
            return false;
        }

        $profile = $snapshot->data();

        return is_array($profile)
            && ($profile['authSubject'] ?? null) === $uid
            && ($profile['role'] ?? null) === 'seller'
            && ($profile['status'] ?? null) === 'active';
    }

    private function validId(mixed $id): bool
    {
        return is_string($id)
            && preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $id
            ) === 1;
    }

    private function validBody(Request $request): bool
    {
        if ($request->files->count() > 0) {
            return false;
        }

        $content = trim($request->getContent());

        return $content === ''
            || (
                $request->isJson()
                && in_array(
                    $content,
                    ['[]', '{}'],
                    true
                )
            );
    }

    private function safeString(mixed $value): ?string
    {
        return is_string($value)
            ? $value
            : null;
    }

    private function safeInteger(mixed $value): ?int
    {
        return is_int($value) && $value >= 0
            ? $value
            : null;
    }

    private function formatDate(mixed $value): ?string
    {
        if ($value instanceof Timestamp) {
            $value = $value->get();
        }

        return $value instanceof DateTimeInterface
            ? $value->format(DateTimeInterface::ATOM)
            : null;
    }

    private function forbidden(): JsonResponse
    {
        return $this->respond([
            'message' =>
                'No tienes permisos para realizar esta operación.',
        ], 403);
    }

    private function notFound(): JsonResponse
    {
        return $this->respond([
            'message' => 'El evento no existe.',
        ], 404);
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