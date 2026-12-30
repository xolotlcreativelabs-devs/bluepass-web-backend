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

class PrivateEventController extends Controller
{
    private const SCAN_LIMIT = 200;

    private const STATUSES = [
        'draft',
        'published',
        'unpublished',
        'cancelled',
    ];

    /**
     * Consultar los eventos propios del vendedor autenticado.
     */
    public function sellerIndex(
        Request $request,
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

        $parameters = $request->query();

        $allowed = [
            'status',
            'search',
            'category',
            'limit',
            'cursor',
            'includeRatings',
        ];

        if (
            array_diff(array_keys($parameters), $allowed) ||
            !$this->validBody($request)
        ) {
            return $this->respond([
                'message' => 'Parámetros no permitidos.',
            ], 422);
        }

        foreach (['search', 'category'] as $field) {
            if (
                isset($parameters[$field]) &&
                is_string($parameters[$field])
            ) {
                $parameters[$field] = trim($parameters[$field]);
            }
        }

        $validator = Validator::make($parameters, [
            'includeRatings' => ['sometimes', 'required', 'in:1'],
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
            'category' => [
                'sometimes',
                'required',
                'string',
                'min:2',
                'max:80',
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
                'message' => 'Parámetros de consulta inválidos.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $filters = $validator->validated();

        $limit = (int) ($filters['limit'] ?? 20);
        $includeRatings = isset($filters['includeRatings']);
        $remainingReviews = 5000;
        $status = $filters['status'] ?? null;

        $search = isset($filters['search'])
            ? mb_strtolower($filters['search'], 'UTF-8')
            : null;

        $category = isset($filters['category'])
            ? mb_strtolower($filters['category'], 'UTF-8')
            : null;

        try {
            if (!$this->activeProfile($firestore, $uid, 'seller')) {
                return $this->forbidden();
            }

            $collection = $firestore->collection('events');

            // La propiedad se obtiene exclusivamente
            // de la identidad autenticada.
            $query = $collection
                ->where('sellerId', '=', $uid)
                ->orderBy(FieldPath::documentId())
                ->limit(self::SCAN_LIMIT + 1);

            if (isset($filters['cursor'])) {
                $cursor = $collection
                    ->document($filters['cursor'])
                    ->snapshot();

                if (
                    !$cursor->exists() ||
                    ($cursor->data()['sellerId'] ?? null) !== $uid
                ) {
                    return $this->respond([
                        'message' => 'El cursor no es válido.',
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
                    !is_array($event) ||
                    ($event['sellerId'] ?? null) !== $uid
                ) {
                    continue;
                }

                $currentStatus = $event['status'] ?? null;

                if (!in_array(
                    $currentStatus,
                    self::STATUSES,
                    true
                )) {
                    continue;
                }

                if (
                    $status !== null &&
                    $currentStatus !== $status
                ) {
                    continue;
                }

                if ($category !== null) {
                    $eventCategory = $event['category'] ?? null;

                    if (
                        !is_string($eventCategory) ||
                        mb_strtolower(
                            trim($eventCategory),
                            'UTF-8'
                        ) !== $category
                    ) {
                        continue;
                    }
                }

                if (
                    $search !== null &&
                    !$this->matchesSearch(
                        $lastId,
                        $event,
                        $search
                    )
                ) {
                    continue;
                }

                $item = $this->formatEvent(
                    $lastId,
                    $event
                );

                if ($includeRatings) {
                    $ratings = $this->reviewSummary(
                        $firestore,
                        $lastId,
                        $uid,
                        $remainingReviews
                    );

                    if ($ratings === null) {
                        return $this->respond([
                            'message' => 'Reduce el numero de eventos consultados.',
                        ], 503);
                    }

                    $item = array_merge($item, $ratings);
                }

                $events[] = $item;
            }

            // Volver a comprobar permisos antes de responder.
            if (!$this->activeProfile($firestore, $uid, 'seller')) {
                return $this->forbidden();
            }

            return $this->respond([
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
                    'status' => $status,
                    'search' => $filters['search'] ?? null,
                    'category' => $filters['category'] ?? null,
                ],
            ]);

        } catch (Throwable $exception) {
            Log::error(
                'Error al consultar eventos privados del vendedor',
                [
                    'exception' => get_class($exception),
                ]
            );

            return $this->respond([
                'message' => 'No fue posible consultar los eventos.',
            ], 500);
        }
    }

    /**
     * Consultar un evento propio del vendedor.
     */
    public function sellerShow(
        Request $request,
        string $id,
        FirestoreClient $firestore
    ): JsonResponse {
        return $this->showEvent(
            $request,
            $id,
            $firestore,
            'seller'
        );
    }

    /**
     * Consultar un evento desde administración.
     */
    public function adminShow(
        Request $request,
        string $id,
        FirestoreClient $firestore
    ): JsonResponse {
        return $this->showEvent(
            $request,
            $id,
            $firestore,
            'admin'
        );
    }

    private function showEvent(
        Request $request,
        string $id,
        FirestoreClient $firestore,
        string $requiredRole
    ): JsonResponse {
        $uid = $request->attributes->get('firebase_uid');
        $role = $request->attributes->get('firebase_role');

        if (!$this->validId($uid)) {
            return $this->respond([
                'message' => 'Debes iniciar sesión.',
            ], 401);
        }

        if ($role !== $requiredRole) {
            return $this->forbidden();
        }

        if (!$this->validId($id)) {
            return $this->notFound();
        }

        if (
            $request->query() !== [] ||
            !$this->validBody($request)
        ) {
            return $this->respond([
                'message' => 'Parámetros no permitidos.',
            ], 422);
        }

        try {
            if (!$this->activeProfile(
                $firestore,
                $uid,
                $requiredRole
            )) {
                return $this->forbidden();
            }

            $snapshot = $firestore
                ->collection('events')
                ->document($id)
                ->snapshot();

            if (!$snapshot->exists()) {
                return $this->notFound();
            }

            $event = $snapshot->data();

            if (
                !is_array($event) ||
                !in_array(
                    $event['status'] ?? null,
                    self::STATUSES,
                    true
                )
            ) {
                return $this->notFound();
            }

            // No revelar eventos ajenos al vendedor.
            if (
                $requiredRole === 'seller' &&
                ($event['sellerId'] ?? null) !== $uid
            ) {
                return $this->notFound();
            }

            $formatted = $this->formatEvent($id, $event);

            if ($requiredRole === 'admin') {
                $formatted['seller'] = $this->resolveSeller(
                    $firestore,
                    $event['sellerId'] ?? null
                );
            }

            if (!$this->activeProfile(
                $firestore,
                $uid,
                $requiredRole
            )) {
                return $this->forbidden();
            }

            return $this->respond([
                'message' => 'Evento consultado correctamente.',
                'event' => $formatted,
            ]);

        } catch (Throwable $exception) {
            Log::error(
                'Error al consultar detalle privado del evento',
                [
                    'eventId' => $id,
                    'exception' => get_class($exception),
                ]
            );

            return $this->respond([
                'message' => 'No fue posible consultar el evento.',
            ], 500);
        }
    }

    /**
     * Verificar los permisos actuales del usuario.
     */
    private function activeProfile(
        FirestoreClient $firestore,
        string $uid,
        string $role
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
            && ($profile['role'] ?? null) === $role
            && ($profile['status'] ?? null) === 'active';
    }

    /**
     * Obtener únicamente los datos permitidos del vendedor.
     */
    private function resolveSeller(
        FirestoreClient $firestore,
        mixed $sellerId
    ): ?array {
        if (!$this->validId($sellerId)) {
            return null;
        }

        $snapshot = $firestore
            ->collection('users')
            ->document($sellerId)
            ->snapshot();

        if (!$snapshot->exists()) {
            return null;
        }

        $seller = $snapshot->data();

        if (
            !is_array($seller) ||
            ($seller['authSubject'] ?? null) !== $sellerId ||
            ($seller['role'] ?? null) !== 'seller'
        ) {
            return null;
        }

        return [
            'id' => $sellerId,
            'name' => $this->safeString($seller['name'] ?? null),
            'status' => $this->safeString($seller['status'] ?? null),
        ];
    }

    private function reviewSummary(
        FirestoreClient $firestore,
        string $eventId,
        string $sellerId,
        int &$remaining
    ): ?array {
        $documents = $firestore
            ->collection('events')
            ->document($eventId)
            ->collection('reviews')
            ->where('status', '=', 'published')
            ->limit($remaining + 1)
            ->documents();

        $count = 0;
        $sum = 0;

        foreach ($documents as $document) {
            if (!$document->exists()) {
                continue;
            }

            if ($remaining <= 0) {
                return null;
            }

            $remaining--;

            $review = $document->data();

            if (
                !is_array($review) ||
                !$this->validId($document->id()) ||
                ($review['eventId'] ?? null) !== $eventId ||
                ($review['sellerId'] ?? null) !== $sellerId ||
                ($review['userId'] ?? null) !== $document->id() ||
                ($review['status'] ?? null) !== 'published' ||
                !is_int($review['rating'] ?? null) ||
                $review['rating'] < 1 ||
                $review['rating'] > 5 ||
                !is_string($review['comment'] ?? null) ||
                trim($review['comment']) === ''
            ) {
                continue;
            }

            $count++;
            $sum += $review['rating'];
        }

        return [
            'averageRating' => $count > 0
                ? round($sum / $count, 2)
                : null,
            'reviewsCount' => $count,
        ];
    }

    private function matchesSearch(
        string $id,
        array $event,
        string $search
    ): bool {
        $values = [
            $id,
            $event['name'] ?? null,
            $event['description'] ?? null,
            $event['venue'] ?? null,
            $event['category'] ?? null,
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

    /**
     * Exponer únicamente campos autorizados del evento.
     */
    private function formatEvent(
        string $id,
        array $event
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
            'category' => $this->safeString(
                $event['category'] ?? null
            ),
            'venue' => $this->safeString($event['venue'] ?? null),
            'location' => \App\Services\EventLocationFormatter::format(
                $event['location'] ?? null
            ),
            'timezone' => $this->safeString(
                $event['timezone'] ?? null
            ),
            'status' => $event['status'] ?? null,
            'visibility' => $this->safeString(
                $event['visibility'] ?? null
            ),
            'isPrivate' => ($event['isPrivate'] ?? false) === true,
            'imageUrl' => $this->resolveImageUrl($id, $event),
            'date' => $this->formatDate($event['date'] ?? null),
            'endAt' => $this->formatDate($event['endAt'] ?? null),
            'createdAt' => $this->formatDate(
                $event['createdAt'] ?? null
            ),
            'updatedAt' => $this->formatDate(
                $event['updatedAt'] ?? null
            ),
        ];
    }

    /**
     * Utilizar la ruta protegida de imágenes cuando exista portada.
     */
    private function resolveImageUrl(
        string $id,
        array $event
    ): ?string {
        $path = $event['imagePath'] ?? null;
        $mimeType = $event['imageMimeType'] ?? null;
        $prefix = 'events/' . $id . '/cover/';

        if (
            is_string($path) &&
            str_starts_with($path, $prefix) &&
            preg_match(
                '/^[A-Za-z0-9_-]+\.(jpg|jpeg|png|webp)$/D',
                substr($path, strlen($prefix))
            ) === 1 &&
            in_array(
                $mimeType,
                ['image/jpeg', 'image/png', 'image/webp'],
                true
            )
        ) {
            return '/api/events/' . $id . '/images/cover';
        }

        $url = $event['imageUrl'] ?? null;

        if (
            is_string($url) &&
            filter_var($url, FILTER_VALIDATE_URL) !== false &&
            strtolower(
                (string) parse_url($url, PHP_URL_SCHEME)
            ) === 'https'
        ) {
            return $url;
        }

        return null;
    }

    private function validId(mixed $id): bool
    {
        return is_string($id) &&
            preg_match(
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

        return $content === '' ||
            (
                $request->isJson() &&
                in_array($content, ['[]', '{}'], true)
            );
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
            'message' => 'No tienes permisos para realizar esta operación.',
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
            ->header('Cache-Control', 'private, no-store');
    }
}
