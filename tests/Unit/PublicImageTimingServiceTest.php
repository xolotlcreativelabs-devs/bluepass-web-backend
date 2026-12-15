<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\PublicImageTimingService;
use Tests\TestCase;

class PublicImageTimingServiceTest extends TestCase
{
    public function test_timing_is_disabled_by_default(): void
    {
        $this->app->instance('env', 'local');

        config([
            'performance.image_timing' => false,
        ]);

        $timing = new PublicImageTimingService();

        $this->assertFalse($timing->enabled());
        $this->assertSame([], $timing->headers());
    }

    public function test_timing_can_be_enabled_locally(): void
    {
        $this->app->instance('env', 'local');

        config([
            'performance.image_timing' => true,
        ]);

        $timing = new PublicImageTimingService();

        $this->assertTrue($timing->enabled());
    }

    public function test_timing_is_blocked_in_production(): void
    {
        $this->app->instance('env', 'production');

        config([
            'performance.image_timing' => true,
        ]);

        $timing = new PublicImageTimingService();

        $this->assertFalse($timing->enabled());
        $this->assertSame([], $timing->headers());
    }

    public function test_timing_is_blocked_in_testing(): void
    {
        config([
            'performance.image_timing' => true,
        ]);

        $timing = new PublicImageTimingService();

        $this->assertFalse($timing->enabled());
        $this->assertSame([], $timing->headers());
    }

    public function test_measure_preserves_operation_result(): void
    {
        $timing = new PublicImageTimingService();

        $result = $timing->measure(
            'firestore',
            fn () => 'BluePass'
        );

        $this->assertSame('BluePass', $result);
    }

    public function test_enabled_timing_generates_headers(): void
    {
        $this->app->instance('env', 'local');

        config([
            'performance.image_timing' => true,
        ]);

        $timing = new PublicImageTimingService();

        $timing->measure('firestore', fn () => true);
        $timing->measure('metadata', fn () => true);
        $timing->cacheStatus('hit');

        $headers = $timing->headers();

        $this->assertArrayHasKey('Server-Timing', $headers);

        $this->assertStringContainsString(
            'firestore;dur=',
            $headers['Server-Timing']
        );

        $this->assertStringContainsString(
            'metadata;dur=',
            $headers['Server-Timing']
        );

        $this->assertStringContainsString(
            'cache_status;desc="hit"',
            $headers['Server-Timing']
        );
    }

    public function test_unknown_metrics_are_rejected(): void
    {
        $this->app->instance('env', 'local');

        config([
            'performance.image_timing' => true,
        ]);

        $timing = new PublicImageTimingService();

        $timing->record('unauthorized_metric', hrtime(true));

        $this->assertStringNotContainsString(
            'unauthorized_metric',
            $timing->headers()['Server-Timing']
        );
    }

    public function test_unknown_cache_status_is_rejected(): void
    {
        $this->app->instance('env', 'local');

        config([
            'performance.image_timing' => true,
        ]);

        $timing = new PublicImageTimingService();

        $timing->cacheStatus('hit');
        $timing->cacheStatus('unauthorized_status');

        $this->assertStringContainsString(
            'cache_status;desc="hit"',
            $timing->headers()['Server-Timing']
        );

        $this->assertStringNotContainsString(
            'unauthorized_status',
            $timing->headers()['Server-Timing']
        );
    }

    public function test_disabled_timing_does_not_generate_headers(): void
    {
        config([
            'performance.image_timing' => false,
        ]);

        $timing = new PublicImageTimingService();

        $timing->measure('firestore', fn () => true);
        $timing->cacheStatus('hit');

        $this->assertSame([], $timing->headers());
    }
}