<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PublicImageDownloadService;
use App\Services\PublicImageTimingService;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Kreait\Firebase\Contract\Storage;
use Throwable;

class PublicEventImageController extends Controller
{
    private const ALLOWED_MIME_TYPES = [
        'image/jpeg',
        'image/png',
        'image/webp',
    ];

    /**
     * Consultar la portada y galeria de un evento publico.
     */
    public function index(
        string $id,
        FirestoreClient $firestore
    ): JsonResponse {
        try {
            $event = $this->findPublicEvent($id, $firestore);

            if ($event === null) {
                return $this->notFound();
            }

            $cover = $this->findImage($event, 'cover', $id);
            $gallery = [];

            foreach ($event['galleryImages'] ?? [] as $image) {
                if (!is_array($image)) {
                    continue;
                }

                $imageId = $image['id'] ?? null;

                if (!is_string($imageId)) {
                    continue;
                }

                $validImage = $this->findImage(
                    $event,
                    $imageId,
                    $id
                );

                if ($validImage === null) {
                    continue;
                }

                $gallery[] = [
                    'id' => $imageId,
                    'mimeType' => $validImage['mimeType'],
                    'url' => $this->imageUrl($id, $imageId),
                ];
            }

            return response()->json([
                'message' => 'Imágenes consultadas correctamente.',
                'images' => [
                    'cover' => $cover === null ? null : [
                        'type' => 'cover',
                        'mimeType' => $cover['mimeType'],
                        'url' => $this->imageUrl($id, 'cover'),
                    ],
                    'gallery' => $gallery,
                ],
            ]);
        } catch (Throwable $exception) {
            Log::error('Error al consultar imagenes publicas', [
                'eventId' => $id,
                'exception' => get_class($exception),
            ]);

            return response()->json([
                'message' => 'No fue posible consultar las imágenes.',
            ], 500);
        }
    }

    /**
     * Descargar una imagen de un evento publico.
     */
    public function show(
        string $id,
        string $imageId,
        FirestoreClient $firestore,
        Storage $storage
    ): Response|JsonResponse {
        $started = hrtime(true);
        $timing = new PublicImageTimingService();

        try {
            $event = $timing->measure(
                'firestore',
                fn () => $this->findPublicEvent($id, $firestore)
            );

            if ($event === null) {
                return $this->notFound();
            }

            $image = $this->findImage(
                $event,
                $imageId,
                $id
            );

            if ($image === null) {
                return response()->json([
                    'message' => 'La imagen no existe.',
                ], 404);
            }

            $contents = app(PublicImageDownloadService::class)
                ->download(
                    $storage,
                    'event_images',
                    $image['path'],
                    $image['mimeType'],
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
                    'Content-Type' => $image['mimeType'],
                    'Cache-Control' => 'no-store',
                    'X-Content-Type-Options' => 'nosniff',
                    ...$timing->headers(),
                ]
            );
        } catch (Throwable $exception) {
            Log::error('Error al descargar imagen publica', [
                'eventId' => $id,
                'exception' => get_class($exception),
            ]);

            return response()->json([
                'message' => 'No fue posible consultar la imagen.',
            ], 500);
        }
    }

    /**
     * Verificar que el evento exista y sea publico.
     */
    private function findPublicEvent(
        string $id,
        FirestoreClient $firestore
    ): ?array {
        if (!$this->validId($id)) {
            return null;
        }

        $snapshot = $firestore
            ->collection('events')
            ->document($id)
            ->snapshot();

        if (!$snapshot->exists()) {
            return null;
        }

        $event = $snapshot->data();

        if (
            !is_array($event) ||
            ($event['status'] ?? null) !== 'published' ||
            ($event['visibility'] ?? 'public') !== 'public' ||
            ($event['isPrivate'] ?? false) !== false
        ) {
            return null;
        }

        return $event;
    }

    /**
     * Buscar y validar la referencia de una imagen.
     */
    private function findImage(
        array $event,
        string $imageId,
        string $eventId
    ): ?array {
        if (!$this->validId($imageId)) {
            return null;
        }

        $image = null;

        if ($imageId === 'cover') {
            $image = [
                'path' => $event['imagePath'] ?? null,
                'mimeType' => $event['imageMimeType'] ?? null,
            ];
        } else {
            $gallery = $event['galleryImages'] ?? [];

            if (!is_array($gallery)) {
                return null;
            }

            foreach ($gallery as $item) {
                if (
                    is_array($item) &&
                    ($item['id'] ?? null) === $imageId
                ) {
                    $image = $item;
                    break;
                }
            }
        }

        if (!is_array($image)) {
            return null;
        }

        $path = $image['path'] ?? null;
        $mimeType = $image['mimeType'] ?? null;

        $folder = $imageId === 'cover'
            ? 'cover'
            : 'gallery';

        $prefix = 'events/' . $eventId . '/' . $folder . '/';

        if (
            !is_string($path) ||
            !str_starts_with($path, $prefix) ||
            !preg_match(
                '/^[A-Za-z0-9_-]+\.(jpg|jpeg|png|webp)$/D',
                substr($path, strlen($prefix))
            ) ||
            !in_array(
                $mimeType,
                self::ALLOWED_MIME_TYPES,
                true
            )
        ) {
            return null;
        }

        return [
            'path' => $path,
            'mimeType' => $mimeType,
        ];
    }

    /**
     * Construir la ruta publica de una imagen.
     */
    private function imageUrl(
        string $eventId,
        string $imageId
    ): string {
        return '/api/events/' . $eventId
            . '/public-images/' . $imageId;
    }

    private function validId(string $id): bool
    {
        return preg_match(
            '/^[A-Za-z0-9_-]{1,128}$/D',
            $id
        ) === 1;
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'message' => 'El evento no existe.',
        ], 404);
    }
}
