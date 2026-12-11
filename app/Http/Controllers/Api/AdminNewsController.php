<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\NewsCategoryService;
use DateTimeInterface;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Kreait\Firebase\Contract\Storage;
use Throwable;

class AdminNewsController extends Controller
{
    private const STATUSES = [
        'draft',
        'published',
        'unpublished', 'archived',
    ];

    private const MIME_TYPES = [
        'image/jpeg',
        'image/png',
        'image/webp',
    ];

    /**
     * Directorio administrativo de noticias.
     */
    public function index(
        Request $request,
        FirestoreClient $firestore
    ): JsonResponse {
        $denied = $this->authorizeAdmin($request);

        if ($denied !== null) {
            return $denied;
        }

        $validator = Validator::make($request->query(), [
            'search' => 'nullable|string|max:180',
            'status' => 'nullable|in:all,draft,published,unpublished,archived',
            'authorId' => 'nullable|string|max:128',
            'category' => 'nullable|string|min:2|max:80',
            'page' => 'sometimes|integer|min:1|max:1000000',
            'perPage' => 'sometimes|integer|min:1|max:100',
            'sortBy' => 'sometimes|in:title,createdAt,updatedAt,publishedAt',
            'sortOrder' => 'sometimes|in:asc,desc',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Los filtros no son válidos.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $filters = $validator->validated();

        $search = mb_strtolower(
            trim($filters['search'] ?? '')
        );

        $status = $filters['status'] ?? 'all';
        $authorId = $filters['authorId'] ?? null;
        $category = $filters['category'] ?? null;
        $page = (int) ($filters['page'] ?? 1);
        $perPage = (int) ($filters['perPage'] ?? 10);
        $sortBy = $filters['sortBy'] ?? 'createdAt';
        $sortOrder = $filters['sortOrder'] ?? 'desc';

        try {
            $documents = $firestore
                ->collection('news')
                ->documents();

            $news = [];

            $summary = [
                'total' => 0,
                'draft' => 0,
                'published' => 0,
                'unpublished' => 0, 'archived' => 0,
            ];

            foreach ($documents as $document) {
                if (!$document->exists()) {
                    continue;
                }

                $data = $document->data();

                if (!is_array($data)) {
                    continue;
                }

                $currentStatus = $data['status'] ?? null;

                if (!in_array(
                    $currentStatus,
                    self::STATUSES,
                    true
                )) {
                    continue;
                }

                $id = $document->id();

                if (!$this->validId($id)) {
                    continue;
                }

                $summary['total']++;
                $summary[$currentStatus]++;

                if (
                    $status !== 'all' &&
                    $currentStatus !== $status
                ) {
                    continue;
                }

                if (
                    $authorId !== null &&
                    ($data['authorId'] ?? null) !== $authorId
                ) {
                    continue;
                }

                if (
                    $search !== '' &&
                    !$this->matchesSearch($id, $data, $search)
                ) {
                    continue;
                }

                if (
                    $category !== null &&
                    !app(NewsCategoryService::class)->matches(
                        $data['category'] ?? null,
                        $category
                    )
                ) {
                    continue;
                }

                $news[] = $this->formatNews($id, $data);
            }

            usort(
                $news,
                function (array $a, array $b) use (
                    $sortBy,
                    $sortOrder
                ): int {
                    $left = $a[$sortBy] ?? null;
                    $right = $b[$sortBy] ?? null;

                    // Mantener valores nulos al final.
                    if ($left === null && $right !== null) {
                        return 1;
                    }

                    if ($right === null && $left !== null) {
                        return -1;
                    }

                    if ($sortBy === 'title') {
                        $comparison = strcmp(
                            mb_strtolower((string) $left),
                            mb_strtolower((string) $right)
                        );
                    } else {
                        $comparison = (
                            strtotime((string) $left) ?: 0
                        ) <=> (
                            strtotime((string) $right) ?: 0
                        );
                    }

                    if ($comparison === 0) {
                        return strcmp($a['id'], $b['id']);
                    }

                    return $sortOrder === 'asc'
                        ? $comparison
                        : -$comparison;
                }
            );

            $total = count($news);
            $offset = ($page - 1) * $perPage;

            $lastPage = max(
                1,
                (int) ceil($total / $perPage)
            );

            $items = array_slice(
                $news,
                $offset,
                $perPage
            );

            return response()->json([
                'message' => 'Noticias consultadas correctamente.',
                'news' => $items,
                'summary' => $summary,
                'pagination' => [
                    'page' => $page,
                    'perPage' => $perPage,
                    'total' => $total,
                    'lastPage' => $lastPage,
                    'hasNextPage' => $page < $lastPage,
                    'hasPreviousPage' => $page > 1,
                ],
            ])->header('Cache-Control', 'no-store');

        } catch (Throwable $exception) {
            Log::error(
                'Error al consultar directorio administrativo de noticias',
                [
                    'exception' => get_class($exception),
                ]
            );

            return response()->json([
                'message' => 'No fue posible consultar las noticias.',
            ], 500);
        }
    }

    /**
     * Consultar el detalle administrativo de una noticia.
     */
    public function show(
        Request $request,
        string $id,
        FirestoreClient $firestore
    ): JsonResponse {
        $denied = $this->authorizeAdmin($request);

        if ($denied !== null) {
            return $denied;
        }

        if (!$this->validId($id)) {
            return $this->notFound();
        }

        try {
            $snapshot = $firestore
                ->collection('news')
                ->document($id)
                ->snapshot();

            if (!$snapshot->exists()) {
                return $this->notFound();
            }

            $data = $snapshot->data();

            if (
                !is_array($data) ||
                !in_array(
                    $data['status'] ?? null,
                    self::STATUSES,
                    true
                )
            ) {
                return $this->notFound();
            }

            return response()->json([
                'message' => 'Noticia consultada correctamente.',
                'news' => $this->formatNews($id, $data),
            ])->header('Cache-Control', 'no-store');

        } catch (Throwable $exception) {
            Log::error(
                'Error al consultar detalle administrativo de noticia',
                [
                    'newsId' => $id,
                    'exception' => get_class($exception),
                ]
            );

            return response()->json([
                'message' => 'No fue posible consultar la noticia.',
            ], 500);
        }
    }

    /**
     * Consultar la portada de una noticia de cualquier estado.
     */
    public function cover(
        Request $request,
        string $id,
        FirestoreClient $firestore,
        Storage $storage
    ): Response|JsonResponse {
        $denied = $this->authorizeAdmin($request);

        if ($denied !== null) {
            return $denied;
        }

        if (!$this->validId($id)) {
            return $this->notFound();
        }

        try {
            $snapshot = $firestore
                ->collection('news')
                ->document($id)
                ->snapshot();

            if (!$snapshot->exists()) {
                return $this->notFound();
            }

            $data = $snapshot->data();

            if (
                !is_array($data) ||
                !in_array(
                    $data['status'] ?? null,
                    self::STATUSES,
                    true
                )
            ) {
                return $this->notFound();
            }

            if (!$this->hasValidCover($id, $data)) {
                return response()->json([
                    'message' => 'La imagen no existe.',
                ], 404);
            }

            $object = $storage
                ->getBucket()
                ->object($data['imagePath']);

            if (!$object->exists()) {
                return response()->json([
                    'message' => 'La imagen no existe.',
                ], 404);
            }

            return response(
                $object->downloadAsString(),
                200,
                [
                    'Content-Type' => $data['imageMimeType'],
                    'Cache-Control' => 'private, no-store',
                    'X-Content-Type-Options' => 'nosniff',
                ]
            );

        } catch (Throwable $exception) {
            Log::error(
                'Error al consultar portada administrativa de noticia',
                [
                    'newsId' => $id,
                    'exception' => get_class($exception),
                ]
            );

            return response()->json([
                'message' => 'No fue posible consultar la imagen.',
            ], 500);
        }
    }

    /**
     * Comprobar identidad y permisos administrativos.
     */
    private function authorizeAdmin(
        Request $request
    ): ?JsonResponse {
        $uid = $request->attributes->get('firebase_uid');
        $role = $request->attributes->get('firebase_role');

        if (!is_string($uid) || $uid === '') {
            return response()->json([
                'message' => 'No fue posible verificar la identidad.',
            ], 401);
        }

        if ($role !== 'admin') {
            return response()->json([
                'message' => 'No tienes permisos para consultar noticias administrativas.',
            ], 403);
        }

        return null;
    }

    /**
     * Normalizar la respuesta administrativa.
     */
    private function formatNews(
        string $id,
        array $data
    ): array {
        return [
            'id' => $id,
            'title' => $data['title'] ?? null,
            'summary' => $data['summary'] ?? null,
            'category' => app(NewsCategoryService::class)->clean(
                $data['category'] ?? null
            ),
            'content' => $data['content'] ?? null,
            'authorId' => $data['authorId'] ?? null,
            'status' => $data['status'] ?? null,
            'imageUrl' => $this->hasValidCover($id, $data)
                ? '/api/admin/news/' . $id . '/images/cover'
                : null,
            'createdAt' => $this->formatDate(
                $data['createdAt'] ?? null
            ),
            'updatedAt' => $this->formatDate(
                $data['updatedAt'] ?? null
            ),
            'publishedAt' => $this->formatDate(
                $data['publishedAt'] ?? null
            ),
        ];
    }

    /**
     * Buscar por identificador, título, resumen o contenido.
     */
    private function matchesSearch(
        string $id,
        array $data,
        string $search
    ): bool {
        $fields = [
            $id,
            $data['title'] ?? null,
            $data['summary'] ?? null,
            $data['content'] ?? null,
        ];

        foreach ($fields as $value) {
            if (
                is_string($value) &&
                mb_strpos(
                    mb_strtolower($value),
                    $search
                ) !== false
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Validar el identificador.
     */
    private function validId(string $id): bool
    {
        return preg_match(
            '/^[A-Za-z0-9_-]{1,128}$/D',
            $id
        ) === 1;
    }

    /**
     * Comprobar que la portada pertenezca a la noticia.
     */
    private function hasValidCover(
        string $id,
        array $data
    ): bool {
        $path = $data['imagePath'] ?? null;
        $mimeType = $data['imageMimeType'] ?? null;

        $prefix = 'news/' . $id . '/cover/';

        return is_string($path)
            && str_starts_with($path, $prefix)
            && preg_match(
                '/^[A-Za-z0-9_-]+\.(jpg|jpeg|png|webp)$/D',
                substr($path, strlen($prefix))
            ) === 1
            && in_array(
                $mimeType,
                self::MIME_TYPES,
                true
            );
    }

    /**
     * Convertir fechas Firestore a ISO 8601.
     */
    private function formatDate(mixed $value): ?string
    {
        if ($value instanceof Timestamp) {
            $value = $value->get();
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }

        return null;
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'message' => 'La noticia no existe.',
        ], 404);
    }
}
