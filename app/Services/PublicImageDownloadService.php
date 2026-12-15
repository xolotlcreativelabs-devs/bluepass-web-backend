<?php

declare(strict_types=1);

namespace App\Services;

use Google\Cloud\Core\Exception\NotFoundException;
use InvalidArgumentException;
use Kreait\Firebase\Contract\Storage;
use Throwable;

final class PublicImageDownloadService
{
    private const ALLOWED_MIME_TYPES = [
        'image/jpeg',
        'image/png',
        'image/webp',
    ];

    public function __construct(
        private readonly PublicContentCacheService $cache
    ) {
    }

    /**
     * Descargar una imagen cuya visibilidad y referencia
     * ya fueron verificadas por el controlador.
     */
    public function download(
        Storage $storage,
        string $resource,
        string $path,
        string $mimeType
    ): ?string {
        if (!in_array(
            $resource,
            ['event_images', 'news_images'],
            true
        )) {
            throw new InvalidArgumentException(
                'Recurso de imagen no autorizado.'
            );
        }

        if (!in_array(
            $mimeType,
            self::ALLOWED_MIME_TYPES,
            true
        )) {
            throw new InvalidArgumentException(
                'Formato de imagen no autorizado.'
            );
        }

        $bucket = $storage->getBucket();

        $object = $bucket->object($path);

        /*
        |--------------------------------------------------------------------------
        | Comportamiento original sin caché
        |--------------------------------------------------------------------------
        */

        if (!$this->cache->enabled()) {
            if (!$object->exists()) {
                return null;
            }

            return $object->downloadAsString();
        }

        /*
        |--------------------------------------------------------------------------
        | Consultar la versión actual del archivo
        |--------------------------------------------------------------------------
        */

        try {
            $metadata = $object->info();

        } catch (NotFoundException) {
            return null;
        }

        $generation = $metadata['generation'] ?? null;

        $size = $metadata['size'] ?? null;

        $bucketName = $metadata['bucket'] ?? null;

        $maxBytes = min(
            5 * 1024 * 1024,
            max(
                1,
                (int) config(
                    'performance.public_cache.max_image_bytes',
                    5 * 1024 * 1024
                )
            )
        );

        /*
        |--------------------------------------------------------------------------
        | No almacenar imágenes sin metadatos válidos
        |--------------------------------------------------------------------------
        */

        if (
            !is_string($bucketName) ||
            $bucketName === '' ||
            (!is_string($generation) && !is_int($generation)) ||
            !ctype_digit((string) $generation) ||
            (!is_string($size) && !is_int($size)) ||
            !ctype_digit((string) $size) ||
            (int) $size < 1 ||
            (int) $size > $maxBytes
        ) {
            return $object->downloadAsString();
        }

        if (
            isset($metadata['contentType']) &&
            $metadata['contentType'] !== $mimeType
        ) {
            return $object->downloadAsString();
        }

        $identifier = hash('sha256', serialize([
            $bucketName,
            $path,
            (string) $generation,
            $mimeType,
            (string) $size,
        ]));

        /*
        |--------------------------------------------------------------------------
        | Recuperar contenido previamente almacenado
        |--------------------------------------------------------------------------
        */

        $cached = $this->cache->get(
            $resource,
            $identifier
        );

        if (
            is_array($cached) &&
            isset($cached['contents']) &&
            is_string($cached['contents']) &&
            strlen($cached['contents']) === (int) $size &&
            strlen($cached['contents']) <= $maxBytes
        ) {
            return $cached['contents'];
        }

        /*
        |--------------------------------------------------------------------------
        | Descargar exactamente la generación consultada
        |--------------------------------------------------------------------------
        */

        try {
            $versionedObject = $bucket->object(
                $path,
                [
                    'generation' => (string) $generation,
                ]
            );

            $contents = $versionedObject
                ->downloadAsString();

        } catch (NotFoundException) {
            return null;
        }

        /*
        |--------------------------------------------------------------------------
        | Almacenar únicamente descargas exitosas
        |--------------------------------------------------------------------------
        */

        if (
            strlen($contents) === (int) $size &&
            strlen($contents) <= $maxBytes
        ) {
            try {
                $ttl = min(
                    600,
                    max(
                        1,
                        (int) config(
                            'performance.public_cache.image_ttl',
                            600
                        )
                    )
                );

                $this->cache->put(
                    $resource,
                    $identifier,
                    [
                        'contents' => $contents,
                    ],
                    $ttl
                );
            } catch (Throwable) {
                // La caché nunca debe impedir una descarga válida.
            }
        }

        return $contents;
    }
}