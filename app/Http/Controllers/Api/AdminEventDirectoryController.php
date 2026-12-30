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

class AdminEventDirectoryController extends Controller
{
    private const SCAN_LIMIT = 200;

    private const STATUSES = [
        'draft',
        'published',
        'cancelled',
        'unpublished',
    ];

    /**
     * Consultar el directorio administrativo de eventos.
     */
    public function index(
        Request $request,
        FirestoreClient $firestore
    ): JsonResponse {
        return $this->listEvents(
            $request,
            $firestore
        );
    }

    /**
     * Consultar todos los eventos de un vendedor.
     */
    public function sellerEvents(
        Request $request,
        string $sellerId,
        FirestoreClient $firestore
    ): JsonResponse {
        return $this->listEvents(
            $request,
            $firestore,
            $sellerId
        );
    }

    private function listEvents(
        Request $request,
        FirestoreClient $firestore,
        ?string $forcedSellerId = null
    ): JsonResponse {
        $uid = $request->attributes->get('firebase_uid');
        $role = $request->attributes->get('firebase_role');

        if (!$this->validId($uid)) {
            return $this->respond([
                'message' => 'Debes iniciar sesion.',
            ], 401);
        }

        if ($role !== 'admin') {
            return $this->forbidden();
        }

        if (
            $forcedSellerId !== null &&
            !$this->validId($forcedSellerId)
        ) {
            return $this->respond([
                'message' => 'El vendedor no existe.',
            ], 404);
        }

        $parameters = $request->query();

        $allowedFields = [
            'status',
            'search',
            'limit',
            'cursor',
        ];

        if ($forcedSellerId === null) {
            $allowedFields[] = 'sellerId';
        }

        if (
            array_diff(array_keys($parameters), $allowedFields) ||
            $request->files->count() > 0 ||
            (
                trim($request->getContent()) !== '' &&
                !(
                    $request->isJson() &&
                    in_array(
                        trim($request->getContent()),
                        ['[]', '{}'],
                        true
                    )
                )
            )
        ) {
            return $this->respond([
                'message' => 'Parametros no permitidos.',
            ], 422);
        }

        if (
            isset($parameters['search']) &&
            is_string($parameters['search'])
        ) {
            $parameters['search'] = trim(
                $parameters['search']
            );
        }

        $validator = Validator::make($parameters, [
            'sellerId' => [
                'sometimes',
                'required',
                'string',
                'regex:/\A[A-Za-z0-9_-]{1,128}\z/',
            ],
            'status' => [
                'sometimes',
                'required',
                'string',
                'in:' . implode(',', self::STATUSES),
            ],
            'search' => [
                'sometimes',
                'required',
                'string',
                'min:2',
                'max:100',
            ],
            'limit' => [
                'sometimes',
                'required',
                'integer',
                'min:1',
                'max:50',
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
                'message' => 'Parametros de consulta invalidos.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $filters = $validator->validated();

        $sellerId = $forcedSellerId
            ?? ($filters['sellerId'] ?? null);

        $status = $filters['status'] ?? null;

        $search = isset($filters['search'])
            ? mb_strtolower($filters['search'], 'UTF-8')
            : null;

        $limit = (int) ($filters['limit'] ?? 20);

        try {
            $users = $firestore->collection('users');
            $adminRef = $users->document($uid);

            if (!$this->validAdmin($adminRef->snapshot()->data(), $uid)) {
                return $this->forbidden();
            }

            $selectedSeller = null;
            $sellerCache = [];

            // Permitir consultar vendedores sin importar su estado.
            if ($sellerId !== null) {
                $snapshot = $users
                    ->document($sellerId)
                    ->snapshot();

                if (!$snapshot->exists()) {
                    return $this->respond([
                        'message' => 'El vendedor no existe.',
                    ], 404);
                }

                $selectedSeller = $this->formatSeller(
                    $sellerId,
                    $snapshot->data()
                );

                if ($selectedSeller === null) {
                    return $this->respond([
                        'message' => 'El vendedor no existe.',
                    ], 404);
                }

                $sellerCache[$sellerId] = $selectedSeller;
            }

            $collection = $firestore->collection('events');
            $query = $collection;

            // Consultar por propietario sin aplicar visibilidad publica.
            if ($sellerId !== null) {
                $query = $query->where(
                    'sellerId',
                    '=',
                    $sellerId
                );
            } elseif ($status !== null) {
                $query = $query->where(
                    'status',
                    '=',
                    $status
                );
            }

            $query = $query
                ->orderBy(FieldPath::documentId())
                ->limit(self::SCAN_LIMIT + 1);

            if (isset($filters['cursor'])) {
                $cursor = $collection
                    ->document($filters['cursor'])
                    ->snapshot();

                if (!$cursor->exists()) {
                    return $this->respond([
                        'message' => 'El cursor no es valido.',
                    ], 422);
                }

                $cursorData = $cursor->data();

                if (
                    ($sellerId !== null &&
                        ($cursorData['sellerId'] ?? null) !== $sellerId) ||
                    ($status !== null && $sellerId === null &&
                        ($cursorData['status'] ?? null) !== $status)
                ) {
                    return $this->respond([
                        'message' => 'El cursor no corresponde a la consulta.',
                    ], 422);
                }

                $query = $query->startAfter($cursor);
            }

            $events = [];
            $scanned = 0;
            $lastId = null;
            $hasNextPage = false;

            foreach ($query->documents() as $document) {
                if (!$document->exists()) {
                    continue;
                }

                if (
                    $scanned >= self::SCAN_LIMIT ||
                    count($events) >= $limit
                ) {
                    $hasNextPage = true;
                    break;
                }

                $scanned++;
                $lastId = $document->id();

                $event = $document->data();

                if (
                    !$this->validId($lastId) ||
                    !is_array($event)
                ) {
                    continue;
                }

                $ownerId = $event['sellerId'] ?? null;

                if (
                    $sellerId !== null &&
                    $ownerId !== $sellerId
                ) {
                    continue;
                }

                if (
                    $status !== null &&
                    ($event['status'] ?? null) !== $status
                ) {
                    continue;
                }

                $seller = null;

                if ($this->validId($ownerId)) {
                    if (!array_key_exists($ownerId, $sellerCache)) {
                        $owner = $users
                            ->document($ownerId)
                            ->snapshot();

                        $sellerCache[$ownerId] = $owner->exists()
                            ? $this->formatSeller(
                                $ownerId,
                                $owner->data()
                            )
                            : null;
                    }

                    $seller = $sellerCache[$ownerId];
                }

                if (
                    $search !== null &&
                    !$this->matchesSearch(
                        $lastId,
                        $event,
                        $seller,
                        $search
                    )
                ) {
                    continue;
                }

                $events[] = $this->formatEvent(
                    $lastId,
                    $event,
                    $seller
                );
            }

            // Comprobar nuevamente los permisos antes de responder.
            $admin = $adminRef->snapshot();

            if (
                !$admin->exists() ||
                !$this->validAdmin($admin->data(), $uid)
            ) {
                return $this->forbidden();
            }

            $result = [
                'message' => 'Eventos consultados correctamente.',
                'events' => $events,
                'count' => count($events),
                'pagination' => [
                    'limit' => $limit,
                    'hasNextPage' => $hasNextPage,
                    'nextCursor' => $hasNextPage
                        ? $lastId
                        : null,
                ],
                'filters' => [
                    'sellerId' => $sellerId,
                    'status' => $status,
                    'search' => $filters['search'] ?? null,
                ],
            ];

            if ($forcedSellerId !== null) {
                $result['sellerId'] = $forcedSellerId;
                $result['seller'] = $selectedSeller;
            }

            return $this->respond($result);

        } catch (Throwable $exception) {
            Log::error(
                'Error al consultar el directorio administrativo de eventos',
                [
                    'exception' => get_class($exception),
                ]
            );

            return $this->respond([
                'message' => 'No fue posible consultar los eventos.',
            ], 500);
        }
    }

    private function matchesSearch(
        string $id,
        array $event,
        ?array $seller,
        string $search
    ): bool {
        $values = [
            $id,
            $event['name'] ?? null,
            $event['venue'] ?? null,
            $event['category'] ?? null,
            $event['sellerId'] ?? null,
            $seller['name'] ?? null,
        ];

        foreach ($values as $value) {
            if (
                is_string($value) &&
                str_contains(
                    mb_strtolower($value, 'UTF-8'),
                    $search
                )
            ) {
                return true;
            }
        }

        return false;
    }

    private function formatEvent(
        string $id,
        array $event,
        ?array $seller
    ): array {
        return [
            'id' => $id,
            'sellerId' => $this->validId($event['sellerId'] ?? null)
                ? $event['sellerId']
                : null,
            'name' => $this->safeString($event['name'] ?? null),
            'description' => $this->safeString(
                $event['description'] ?? null
            ),
            'category' => $this->safeString($event['category'] ?? null),
            'venue' => $this->safeString($event['venue'] ?? null),
            'location' => \App\Services\EventLocationFormatter::format($event['location'] ?? null),
            'timezone' => $this->safeString($event['timezone'] ?? null),
            'status' => $this->safeString($event['status'] ?? null),
            'visibility' => $this->safeString(
                $event['visibility'] ?? null
            ),
            'imageUrl' => $this->safeString($event['imageUrl'] ?? null),
            'date' => $this->formatDate($event['date'] ?? null),
            'endAt' => $this->formatDate($event['endAt'] ?? null),
            'createdAt' => $this->formatDate(
                $event['createdAt'] ?? null
            ),
            'updatedAt' => $this->formatDate(
                $event['updatedAt'] ?? null
            ),
            'seller' => $seller,
        ];
    }

    private function formatSeller(
        string $id,
        mixed $seller
    ): ?array {
        if (
            !is_array($seller) ||
            ($seller['authSubject'] ?? null) !== $id ||
            ($seller['role'] ?? null) !== 'seller'
        ) {
            return null;
        }

        return [
            'id' => $id,
            'name' => $this->safeString($seller['name'] ?? null),
            'status' => $this->safeString($seller['status'] ?? null),
        ];
    }

    private function validAdmin(
        mixed $profile,
        string $uid
    ): bool {
        return is_array($profile) &&
            ($profile['authSubject'] ?? null) === $uid &&
            ($profile['role'] ?? null) === 'admin' &&
            ($profile['status'] ?? null) === 'active';
    }

    private function validId(mixed $id): bool
    {
        return is_string($id) &&
            preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $id
            ) === 1;
    }

    private function safeString(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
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
            'message' => 'No tienes permisos administrativos.',
        ], 403);
    }

    private function respond(
        array $data,
        int $status = 200
    ): JsonResponse {
        return response()
            ->json($data, $status)
            ->header('Cache-Control', 'private, no-store');
    }
}