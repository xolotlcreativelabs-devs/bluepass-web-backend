<?php

declare(strict_types=1);

namespace App\Services;

use Closure;

final class PublicImageTimingService
{
    private array $metrics = [];

    private string $cacheStatus = 'unknown';

    public function enabled(): bool
    {
        return app()->environment('local') &&
            config('performance.image_timing', false) === true;
    }

    public function measure(
        string $name,
        Closure $operation
    ): mixed {
        if (!$this->enabled()) {
            return $operation();
        }

        $started = hrtime(true);

        try {
            return $operation();
        } finally {
            $this->record($name, $started);
        }
    }

    public function record(
        string $name,
        int $started
    ): void {
        if (!$this->enabled()) {
            return;
        }

        $allowed = [
            'firestore',
            'bucket',
            'metadata',
            'cache',
            'download',
            'cache_write',
            'controller',
        ];

        if (!in_array($name, $allowed, true)) {
            return;
        }

        $elapsed = max(
            0,
            (hrtime(true) - $started) / 1000000
        );

        $this->metrics[$name] =
            ($this->metrics[$name] ?? 0) + $elapsed;
    }

    public function cacheStatus(string $status): void
    {
        if (!$this->enabled()) {
            return;
        }

        if (in_array($status, [
            'hit',
            'miss',
            'bypass',
            'disabled',
        ], true)) {
            $this->cacheStatus = $status;
        }
    }

    public function headers(): array
    {
        if (!$this->enabled()) {
            return [];
        }

        $parts = [];

        foreach ($this->metrics as $name => $duration) {
            $parts[] = sprintf(
                '%s;dur=%s',
                $name,
                number_format($duration, 2, '.', '')
            );
        }

        $parts[] = sprintf(
            'cache_status;desc="%s"',
            $this->cacheStatus
        );

        return [
            'Server-Timing' => implode(', ', $parts),
        ];
    }
}
