<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PublicImageDownloadService;
use App\Services\PublicImageTimingService;
use App\Services\AuditLogger;
use Google\Cloud\Firestore\FieldValue;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Kreait\Firebase\Contract\Storage;
use RuntimeException;
use Throwable;

class NewsImageController extends Controller
{
    private const MIME_TYPES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    /**
     * Subir o reemplazar la portada de una noticia.
     */
    public function uploadCover(
        Request $request,
        string $id,
        FirestoreClient $firestore,
        Storage $storage,
        AuditLogger $auditLogger
    ): JsonResponse {
        $uid = $request->attributes->get('firebase_uid');
        $role = $request->attributes->get('firebase_role');

        if (!is_string($uid) || $uid === '') {
            return response()->json([
                'message' => 'No fue posible verificar la identidad.',
            ], 401);
        }

        if ($role !== 'admin') {
            return response()->json([
                'message' => 'No tienes permisos para gestionar noticias.',
            ], 403);
        }

        if (!$this->validId($id)) {
            return $this->notFound();
        }

        $validator = Validator::make($request->all(), [
            'image' => [
                'required',
                'file',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:5120',
            ],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'La imagen enviada no es válida.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $file = $request->file('image');
        $mimeType = $file?->getMimeType();

        if (!isset(self::MIME_TYPES[$mimeType])) {
            return response()->json([
                'message' => 'El formato de imagen no está permitido.',
            ], 422);
        }

        $path = 'news/' . $id . '/cover/'
            . Str::uuid()->toString()
            . '.' . self::MIME_TYPES[$mimeType];

        $uploaded = false;
        $previousPath = null;

        try {
            $document = $firestore
                ->collection('news')
                ->document($id);

            if (!$document->snapshot()->exists()) {
                return $this->notFound();
            }

            $stream = fopen($file->getRealPath(), 'rb');

            if ($stream === false) {
                throw new RuntimeException(
                    'No fue posible abrir la imagen.'
                );
            }

            try {
                $storage->getBucket()->upload($stream, [
                    'name' => $path,
                    'metadata' => [
                        'contentType' => $mimeType,
                    ],
                ]);

                $uploaded = true;
            } finally {
                // Storage puede haber cerrado el recurso.
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            $previousPath = \App\Services\FirestoreProtectedTransactionRunner::run($firestore,
                function (Transaction $transaction) use (
                    $document,
                    $id,
                    $path,
                    $mimeType,
                    $uid,
                    $role,
                    $firestore,
                    $auditLogger
                ): ?string {
                    $snapshot = $transaction->snapshot(
                        $document
                    );

                    if (!$snapshot->exists()) {
                        throw new RuntimeException(
                            'La noticia dejó de existir.'
                        );
                    }

                    $news = $snapshot->data();

                    // Preparar el registro de auditoria.
                    $auditData = $auditLogger->prepare(
                        'updated',
                        'news',
                        $id,
                        $uid,
                        $role,
                        [
                            'imagePath',
                            'imageMimeType',
                            'imageUrl',
                        ]
                    );

                    if ($auditData === null) {
                        throw new RuntimeException(
                            'No fue posible preparar la auditoria.'
                        );
                    }

                    $auditDocument = $firestore
                        ->collection('audit_logs')
                        ->newDocument();

                    $transaction->create(
                        $auditDocument,
                        $auditData
                    );

                    $transaction->update($document, [
                        [
                            'path' => 'imagePath',
                            'value' => $path,
                        ],
                        [
                            'path' => 'imageMimeType',
                            'value' => $mimeType,
                        ],
                        [
                            'path' => 'imageUrl',
                            'value' => $this->imageUrl($id),
                        ],
                        [
                            'path' => 'updatedAt',
                            'value' => FieldValue::serverTimestamp(),
                        ],
                    ]);

                    $oldPath = $news['imagePath'] ?? null;

                    return is_string($oldPath)
                        ? $oldPath
                        : null;
                }
            );

        } catch (Throwable $exception) {
            if ($uploaded) {
                // Conservar el archivo si no conocemos con certeza
                // el resultado final de la escritura en Firestore.
                Log::warning(
                    'Portada de noticia pendiente de conciliacion',
                    ['newsId' => $id, 'imagePath' => $path]
                );
            }

            Log::error('Error al guardar portada de noticia', [
                'newsId' => $id,
                'exception' => get_class($exception),
                'file' => basename($exception->getFile()),
                'line' => $exception->getLine(),
            ]);

            return response()->json([
                'message' => 'No fue posible guardar la portada.',
            ], 500);
        }

        if (
            is_string($previousPath) &&
            $previousPath !== $path &&
            $this->validPath($id, $previousPath)
        ) {
            $this->deleteQuietly(
                $storage,
                $previousPath
            );
        }

        return response()->json([
            'message' => 'Portada guardada correctamente.',
            'image' => [
                'type' => 'cover',
                'mimeType' => $mimeType,
                'url' => $this->imageUrl($id),
            ],
        ], 200);
    }

    /**
     * Consultar la portada de una noticia publicada.
     */
    public function show(
        string $id,
        FirestoreClient $firestore,
        Storage $storage
    ): Response|JsonResponse {
        $started = hrtime(true);
        $timing = new PublicImageTimingService();

        if (!$this->validId($id)) {
            return $this->notFound();
        }

        try {
            $snapshot = $timing->measure(
                'firestore',
                fn () => $firestore
                    ->collection('news')
                    ->document($id)
                    ->snapshot()
            );

            if (!$snapshot->exists()) {
                return $this->notFound();
            }

            $news = $snapshot->data();

            if (
                !is_array($news) ||
                ($news['status'] ?? null) !== 'published'
            ) {
                return $this->notFound();
            }

            $path = $news['imagePath'] ?? null;
            $mimeType = $news['imageMimeType'] ?? null;

            if (
                !is_string($path) ||
                !$this->validPath($id, $path) ||
                !isset(self::MIME_TYPES[$mimeType])
            ) {
                return response()->json([
                    'message' => 'La imagen no existe.',
                ], 404);
            }

            $contents = app(PublicImageDownloadService::class)
                ->download(
                    $storage,
                    'news_images',
                    $path,
                    $mimeType,
                    $timing
                );

            if ($contents === null) {
                return response()->json([
                    'message' => 'La imagen no existe.',
                ], 404);
            }

            $timing->record('controller', $started);

            return response(
                $contents,
                200,
                [
                    'Content-Type' => $mimeType,
                    'Cache-Control' => 'no-store',
                    'X-Content-Type-Options' => 'nosniff',
                    ...$timing->headers(),
                ]
            );

        } catch (Throwable $exception) {
            Log::error('Error al consultar portada de noticia', [
                'newsId' => $id,
                'exception' => get_class($exception),
            ]);

            return response()->json([
                'message' => 'No fue posible consultar la imagen.',
            ], 500);
        }
    }

    /**
     * Validar el identificador de la noticia.
     */
    private function validId(string $id): bool
    {
        return preg_match(
            '/^[A-Za-z0-9_-]{1,128}$/D',
            $id
        ) === 1;
    }

    /**
     * Validar que la imagen pertenezca a la noticia.
     */
    private function validPath(
        string $id,
        string $path
    ): bool {
        $prefix = 'news/' . $id . '/cover/';

        return str_starts_with($path, $prefix) &&
            preg_match(
                '/^[A-Za-z0-9_-]+\.(jpg|jpeg|png|webp)$/D',
                substr($path, strlen($prefix))
            ) === 1;
    }

    /**
     * Construir la direccion publica de la portada.
     */
    private function imageUrl(string $id): string
    {
        return '/api/news/' . $id . '/images/cover';
    }

    /**
     * Eliminar una portada reemplazada.
     */
    private function deleteQuietly(
        Storage $storage,
        string $path
    ): void {
        try {
            $object = $storage
                ->getBucket()
                ->object($path);

            if ($object->exists()) {
                $object->delete();
            }
        } catch (Throwable $exception) {
            Log::warning(
                'No fue posible eliminar una portada anterior',
                [
                    'exception' => get_class($exception),
                ]
            );
        }
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'message' => 'La noticia no existe.',
        ], 404);
    }
}
