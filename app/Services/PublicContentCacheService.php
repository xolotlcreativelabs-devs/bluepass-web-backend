<?php

declare(strict_types=1);

namespace App\Services;

use Closure;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Throwable;

final class PublicContentCacheService
{
    private const VERSION = 'v2';

    private const ALLOWED_RESOURCES = [
        'events',
        'news',
        'event_images',
        'news_images',
    ];

    public function enabled(): bool
    {
        if (
            config('performance.public_cache.enabled', false)
            !== true
        ) {
            return false;
        }

        $store = config(
            'performance.public_cache.store',
            'file'
        );

        if (app()->environment('testing')) {
            return $store === 'array';
        }

        return $store === 'file';
    }

    private function repository(): Repository
    {
        return Cache::store(
            config('performance.public_cache.store', 'file')
        );
    }

    private function validateResource(string $resource): void
    {
        if (!in_array(
            $resource,
            self::ALLOWED_RESOURCES,
            true
        )) {
            throw new InvalidArgumentException(
                'Recurso de caché pública no autorizado.'
            );
        }
    }

    private function validateTtl(int $ttl): void
    {
        if ($ttl < 1 || $ttl > 600) {
            throw new InvalidArgumentException(
                'Tiempo de caché fuera del intervalo permitido.'
            );
        }
    }

    private function namespace(): string
    {
        return hash('sha256', serialize([
            self::VERSION,
            app()->environment(),
            base_path(),
            config('firebase.projects.app.credentials'),
            getenv('GOOGLE_CLOUD_PROJECT'),
            getenv('FIRESTORE_EMULATOR_HOST'),
        ]));
    }

    private function key(
        string $resource,
        string $identifier
    ): string {
        $this->validateResource($resource);

        return implode(':', [
            'bluepass',
            'public',
            $this->namespace(),
            $resource,
            hash('sha256', $identifier),
        ]);
    }

    public function get(
        string $resource,
        string $identifier
    ): ?array {
        $key = $this->key($resource, $identifier);

        if (!$this->enabled()) {
            return null;
        }

        try {
            $value = $this->repository()->get($key);

            return is_array($value)
                ? $value
                : null;

        } catch (Throwable) {
            return null;
        }
    }

    public function put(
        string $resource,
        string $identifier,
        array $value,
        int $ttl
    ): bool {
        $key = $this->key($resource, $identifier);

        $this->validateTtl($ttl);

        if (!$this->enabled()) {
            return false;
        }

        try {
            return $this->repository()->put(
                $key,
                $value,
                $ttl
            );
        } catch (Throwable) {
            return false;
        }
    }

    public function forget(
        string $resource,
        string $identifier
    ): bool {
        $key = $this->key($resource, $identifier);

        if (!$this->enabled()) {
            return false;
        }

        try {
            return $this->repository()->forget($key);
        } catch (Throwable) {
            return false;
        }
    }

    public function remember(
        string $resource,
        string $identifier,
        int $ttl,
        Closure $producer
    ): array {
        $this->validateResource($resource);
        $this->validateTtl($ttl);

        $cached = $this->get(
            $resource,
            $identifier
        );

        if ($cached !== null) {
            return $cached;
        }

        $value = $producer();

        if (!is_array($value)) {
            throw new InvalidArgumentException(
                'El contenido debe ser un arreglo.'
            );
        }

        $this->put(
            $resource,
            $identifier,
            $value,
            $ttl
        );

        return $value;
    }
}