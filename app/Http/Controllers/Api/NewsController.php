<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\NewsCategoryService;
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

class NewsController extends Controller
{
    /**
     * Registrar una noticia como borrador.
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

        // Solo el administrador puede registrar noticias.
        if ($role !== 'admin') {
            return response()->json([
                'message' => 'No tienes permisos para crear noticias.',
            ], 403);
        }

        // Comprobar los campos permitidos.
        $allowedFields = [
            'title',
            'content',
            'summary',
            'category',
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

        // Validar los datos de la noticia.
        $validator = Validator::make($request->all(), [
            'title' => [
                'required',
                'string',
                'min:5',
                'max:180',
            ],
            'content' => [
                'required',
                'string',
                'min:10',
                'max:10000',
            ],
            'category' => ['sometimes', 'nullable', 'string', 'min:2', 'max:80'],
            'summary' => [
                'nullable',
                'string',
                'max:500',
            ],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Los datos de la noticia no son válidos.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();

        // Limpiar los campos de texto.
        foreach (['title', 'content', 'summary'] as $field) {
            if (
                array_key_exists($field, $data) &&
                is_string($data[$field])
            ) {
                $data[$field] = trim($data[$field]);
            }
        }

        // Impedir títulos o contenidos vacíos.
        foreach (['title', 'content'] as $field) {
            if ($data[$field] === '') {
                return response()->json([
                    'message' => 'Los datos de la noticia no son válidos.',
                    'errors' => [
                        $field => [
                            'Este campo no puede estar vacío.',
                        ],
                    ],
                ], 422);
            }
        }

        try {
            if (isset($data['category'])) {
                $category = app(NewsCategoryService::class)->resolve(
                    $firestore,
                    $data['category']
                );

                if ($category === null) {
                    return response()->json([
                        'message' => 'La categoria no existe.',
                        'errors' => [
                            'category' => [
                                'Selecciona una categoria existente.',
                            ],
                        ],
                    ], 422);
                }

                $data['category'] = $category;
            }

            // Preparar las referencias de Firestore.
            $document = $firestore
                ->collection('news')
                ->newDocument();

            $auditDocument = $firestore
                ->collection('audit_logs')
                ->newDocument();

            $newsId = $document->id();

            // Preparar los datos de la noticia.
            $news = [
                'authorId' => $uid,
                'title' => $data['title'],
                'content' => $data['content'],
                'summary' => $data['summary'] ?? null,
                'status' => 'draft',
                'createdAt' => FieldValue::serverTimestamp(),
                'updatedAt' => FieldValue::serverTimestamp(),
            ];

            if (array_key_exists('category', $data)) {
                $news['category'] = $data['category'];
            }

            // Preparar la auditoría con el servicio centralizado.
            $auditData = $auditLogger->prepare(
                'created',
                'news',
                $newsId,
                $uid,
                $role,
                array_keys($data)
            );

            if ($auditData === null) {
                throw new RuntimeException(
                    'No fue posible preparar la auditoría.'
                );
            }

            // Guardar la noticia y su auditoría en una transacción.
            \App\Services\FirestoreProtectedTransactionRunner::run($firestore,
                function (Transaction $transaction) use (
                    $document,
                    $auditDocument,
                    $news,
                    $auditData
                ): void {
                    $transaction->create($document, $news);

                    $transaction->create(
                        $auditDocument,
                        $auditData
                    );
                }
            );

            return response()->json([
                'message' => 'Noticia registrada como borrador.',
                'news' => [
                    'id' => $newsId,
                    'authorId' => $uid,
                    'title' => $news['title'],
                    'content' => $news['content'],
                    'summary' => $news['summary'],
                    'category' => $news['category'] ?? null,
                    'status' => 'draft',
                ],
            ], 201);

        } catch (Throwable $e) {
            (new \App\Services\AuditErrorService())->record(
                $firestore,
                'news_management',
                'news',
                $newsId ?? null,
                $uid,
                $role,
                $e,
                null
            );

            Log::error('Error al registrar noticia BluePass', [
                'exception' => get_class($e),
            ]);

            return response()->json([
                'message' => 'No fue posible registrar la noticia.',
            ], 500);
        }
    }

    /**
     * Consultar las noticias publicadas.
     */
    public function index(FirestoreClient $firestore): JsonResponse
    {
        try {
            // Consultar únicamente noticias publicadas.
            $documents = $firestore
                ->collection('news')
                ->where('status', '=', 'published')
                ->limit(20)
                ->documents();

            $news = [];

            foreach ($documents as $document) {
                if (!$document->exists()) {
                    continue;
                }

                $data = $document->data();

                if (!is_array($data)) {
                    continue;
                }

                if (($data['status'] ?? null) !== 'published') {
                    continue;
                }

                $newsId = $document->id();

                $news[] = [
                    'id' => $newsId,
                    'title' => $data['title'] ?? null,
                    'summary' => $data['summary'] ?? null,
                    'category' => app(NewsCategoryService::class)->clean($data['category'] ?? null),
                    'content' => $data['content'] ?? null,
                    'imageUrl' => $this->resolveImageUrl($newsId, $data),
                    'publishedAt' => $this->formatDate($data['publishedAt'] ?? null),
                    'status' => 'published',
                ];
            }

            return response()->json([
                'message' => 'Noticias consultadas correctamente.',
                'news' => $news,
            ], 200);

        } catch (Throwable $e) {
            Log::error('Error al consultar noticias BluePass', [
                'exception' => get_class($e),
            ]);

            return response()->json([
                'message' => 'No fue posible consultar las noticias.',
            ], 500);
        }
    }

    /**
     * Consultar una noticia publicada.
     */
    public function show(
        string $id,
        FirestoreClient $firestore
    ): JsonResponse {
        if (trim($id) === '') {
            return response()->json([
                'message' => 'La noticia no existe.',
            ], 404);
        }

        try {
            // Buscar la noticia en Firestore.
            $document = $firestore
                ->collection('news')
                ->document($id);

            $snapshot = $document->snapshot();

            if (!$snapshot->exists()) {
                return response()->json([
                    'message' => 'La noticia no existe.',
                ], 404);
            }

            $data = $snapshot->data();

            // Ocultar noticias que no estén publicadas.
            if (
                !is_array($data) ||
                ($data['status'] ?? null) !== 'published'
            ) {
                return response()->json([
                    'message' => 'La noticia no existe.',
                ], 404);
            }

            return response()->json([
                'message' => 'Noticia consultada correctamente.',
                'news' => [
                    'id' => $id,
                    'title' => $data['title'] ?? null,
                    'content' => $data['content'] ?? null,
                    'summary' => $data['summary'] ?? null,
                    'category' => app(NewsCategoryService::class)->clean($data['category'] ?? null),
                    'imageUrl' => $this->resolveImageUrl($id, $data),
                    'publishedAt' => $this->formatDate($data['publishedAt'] ?? null),
                    'status' => 'published',
                ],
            ], 200);

        } catch (Throwable $e) {
            Log::error('Error al consultar detalle de noticia BluePass', [
                'exception' => get_class($e),
            ]);

            return response()->json([
                'message' => 'No fue posible consultar la noticia.',
            ], 500);
        }
    }

    /**
     * Editar una noticia existente.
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

        // Solo el administrador puede editar noticias.
        if ($role !== 'admin') {
            return response()->json([
                'message' => 'No tienes permisos para editar noticias.',
            ], 403);
        }

        if (trim($id) === '') {
            return response()->json([
                'message' => 'La noticia no existe.',
            ], 404);
        }

        // Solo se pueden modificar estos campos.
        $allowedFields = [
            'title',
            'content',
            'summary',
            'category',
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
            'title' => [
                'sometimes',
                'required',
                'string',
                'min:5',
                'max:180',
            ],
            'content' => [
                'sometimes',
                'required',
                'string',
                'min:10',
                'max:10000',
            ],
            'category' => ['sometimes', 'nullable', 'string', 'min:2', 'max:80'],
            'summary' => [
                'sometimes',
                'nullable',
                'string',
                'max:500',
            ],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Los datos de la noticia no son válidos.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();

        // Eliminar espacios innecesarios.
        foreach (['title', 'content', 'summary'] as $field) {
            if (
                array_key_exists($field, $data) &&
                is_string($data[$field])
            ) {
                $data[$field] = trim($data[$field]);
            }
        }

        // Rechazar títulos o contenidos vacíos.
        foreach (['title', 'content'] as $field) {
            if (
                array_key_exists($field, $data) &&
                $data[$field] === ''
            ) {
                return response()->json([
                    'message' => 'Los datos de la noticia no son válidos.',
                    'errors' => [
                        $field => [
                            'Este campo no puede estar vacío.',
                        ],
                    ],
                ], 422);
            }
        }

        try {
            if (isset($data['category'])) {
                $category = app(NewsCategoryService::class)->resolve(
                    $firestore,
                    $data['category']
                );

                if ($category === null) {
                    return response()->json([
                        'message' => 'La categoria no existe.',
                        'errors' => [
                            'category' => [
                                'Selecciona una categoria existente.',
                            ],
                        ],
                    ], 422);
                }

                $data['category'] = $category;
            }

            // Buscar la referencia de la noticia.
            $document = $firestore
                ->collection('news')
                ->document($id);

            // Consultar permisos y guardar cambios en una transacción.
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
                            'message' => 'La noticia no existe.',
                        ];
                    }

                    $news = $snapshot->data();

                    if (!is_array($news)) {
                        return [
                            'code' => 500,
                            'message' => 'No fue posible obtener la noticia.',
                        ];
                    }

                    // Preparar únicamente los campos modificados.
                    $updates = [];

                    foreach ($data as $field => $value) {
                        $updates[] = [
                            'path' => $field,
                            'value' => $value,
                        ];
                    }

                    $updates[] = [
                        'path' => 'updatedAt',
                        'value' => FieldValue::serverTimestamp(),
                    ];

                    // Preparar la auditoría con el servicio centralizado.
                    $auditData = $auditLogger->prepare(
                        'updated',
                        'news',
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

                    // Actualizar la noticia.
                    $transaction->update($document, $updates);

                    // Guardar la auditoría en la misma transacción.
                    $transaction->create(
                        $auditDocument,
                        $auditData
                    );

                    return [
                        'code' => 200,
                        'message' => 'Noticia actualizada correctamente.',
                        'news' => array_merge(
                            [
                                'id' => $id,
                                'authorId' => $news['authorId'] ?? null,
                                'status' => $news['status'] ?? null,
                                'category' => app(NewsCategoryService::class)->clean($news['category'] ?? null),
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
                'news_management',
                'news',
                $id,
                $uid,
                $role,
                $e,
                null
            );

            Log::error('Error al actualizar noticia BluePass', [
                'exception' => get_class($e),
            ]);

            return response()->json([
                'message' => 'No fue posible actualizar la noticia.',
            ], 500);
        }
    }

    /**
     * Obtener la direccion publica de la portada.
     */
    private function resolveImageUrl(
        string $id,
        array $data
    ): ?string {
        $path = $data['imagePath'] ?? null;
        $mimeType = $data['imageMimeType'] ?? null;

        $prefix = 'news/' . $id . '/cover/';

        if (
            !is_string($path) ||
            !str_starts_with($path, $prefix) ||
            !preg_match(
                '/^[A-Za-z0-9_-]+\.(jpg|jpeg|png|webp)$/D',
                substr($path, strlen($prefix))
            ) ||
            !in_array(
                $mimeType,
                ['image/jpeg', 'image/png', 'image/webp'],
                true
            )
        ) {
            return null;
        }

        return '/api/news/' . $id . '/images/cover';
    }

    /**
     * Convertir las fechas de Firestore a ISO 8601.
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

}
