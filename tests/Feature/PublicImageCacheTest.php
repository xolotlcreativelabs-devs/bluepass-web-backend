<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\PublicContentCacheService;
use App\Services\PublicImageDownloadService;
use Google\Cloud\Storage\Bucket;
use Google\Cloud\Storage\StorageObject;
use Illuminate\Support\Facades\Cache;
use Kreait\Firebase\Contract\Storage;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class PublicImageCacheTest extends TestCase
{
    private const PATH =
        'events/evento-prueba/cover/portada.png';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'performance.public_cache.enabled' => true,
            'performance.public_cache.store' => 'array',
            'performance.public_cache.image_ttl' => 600,
            'performance.public_cache.max_image_bytes'
                => 5 * 1024 * 1024,
        ]);

        Cache::store('array')->flush();
    }

    public function test_cache_is_enabled_in_memory(): void
    {
        $this->assertTrue(
            app(PublicContentCacheService::class)->enabled()
        );
    }

    public function test_file_cache_is_blocked_in_testing(): void
    {
        config([
            'performance.public_cache.store' => 'file',
        ]);

        $this->assertFalse(
            app(PublicContentCacheService::class)->enabled()
        );
    }

    public function test_disabled_cache_does_not_store(): void
    {
        config([
            'performance.public_cache.enabled' => false,
        ]);

        $cache = app(PublicContentCacheService::class);

        $this->assertFalse(
            $cache->put(
                'event_images',
                'test',
                ['contents' => 'test'],
                30
            )
        );

        $this->assertNull(
            $cache->get('event_images', 'test')
        );
    }

    public function test_image_resources_are_isolated(): void
    {
        $cache = app(PublicContentCacheService::class);

        $cache->put(
            'event_images',
            'same-key',
            ['contents' => 'event'],
            60
        );

        $this->assertNull(
            $cache->get('news_images', 'same-key')
        );

        $this->assertSame(
            ['contents' => 'event'],
            $cache->get('event_images', 'same-key')
        );
    }

    public function test_cache_entry_expires(): void
    {
        $cache = app(PublicContentCacheService::class);

        $cache->put(
            'event_images',
            'expires',
            ['contents' => 'image'],
            10
        );

        $this->travel(11)->seconds();

        $this->assertNull(
            $cache->get('event_images', 'expires')
        );

        $this->travelBack();
    }

    public function test_same_generation_downloads_only_once(): void
    {
        $contents = 'image-content';

        $storage = $this->mockVersionedStorage(
            '100',
            $contents,
            2,
            1
        );

        $service = app(PublicImageDownloadService::class);

        for ($i = 0; $i < 2; $i++) {
            $this->assertSame(
                $contents,
                $service->download(
                    $storage,
                    'event_images',
                    self::PATH,
                    'image/png'
                )
            );
        }
    }

    public function test_new_generation_returns_new_contents(): void
    {
        $service = app(PublicImageDownloadService::class);

        $old = $this->mockVersionedStorage(
            '100',
            'old-image'
        );

        $new = $this->mockVersionedStorage(
            '101',
            'new-image'
        );

        $this->assertSame(
            'old-image',
            $service->download(
                $old,
                'event_images',
                self::PATH,
                'image/png'
            )
        );

        $this->assertSame(
            'new-image',
            $service->download(
                $new,
                'event_images',
                self::PATH,
                'image/png'
            )
        );
    }

    public function test_different_buckets_do_not_share_images(): void
    {
        $service = app(PublicImageDownloadService::class);

        $first = $this->mockVersionedStorage(
            '100',
            'bucket-one',
            1,
            1,
            'bucket-one'
        );

        $second = $this->mockVersionedStorage(
            '100',
            'bucket-two',
            1,
            1,
            'bucket-two'
        );

        $this->assertSame(
            'bucket-one',
            $service->download(
                $first,
                'event_images',
                self::PATH,
                'image/png'
            )
        );

        $this->assertSame(
            'bucket-two',
            $service->download(
                $second,
                'event_images',
                self::PATH,
                'image/png'
            )
        );
    }

    public function test_download_failure_is_not_cached(): void
    {
        $cache = app(PublicContentCacheService::class);

        try {
            $cache->remember(
                'event_images',
                'failed-download',
                60,
                static function (): array {
                    throw new RuntimeException(
                        'Simulated failure'
                    );
                }
            );

            $this->fail('Expected exception');

        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Simulated failure',
                $exception->getMessage()
            );
        }

        $this->assertNull(
            $cache->get(
                'event_images',
                'failed-download'
            )
        );
    }

    public function test_cache_rejects_unknown_resource(): void
    {
        $this->expectException(
            \InvalidArgumentException::class
        );

        app(PublicContentCacheService::class)->put(
            'users',
            'private-data',
            ['role' => 'admin'],
            60
        );
    }

    public function test_cache_rejects_excessive_ttl(): void
    {
        $this->expectException(
            \InvalidArgumentException::class
        );

        app(PublicContentCacheService::class)->put(
            'event_images',
            'invalid-ttl',
            ['contents' => 'image'],
            601
        );
    }

    public function test_disabled_cache_preserves_download(): void
    {
        config([
            'performance.public_cache.enabled' => false,
        ]);

        $object = Mockery::mock(StorageObject::class);

        $object->shouldReceive('exists')
            ->once()
            ->andReturn(true);

        $object->shouldReceive('downloadAsString')
            ->once()
            ->andReturn('original-image');

        $object->shouldNotReceive('info');

        $bucket = Mockery::mock(Bucket::class);

        $bucket->shouldReceive('object')
            ->once()
            ->with(self::PATH)
            ->andReturn($object);

        $storage = Mockery::mock(Storage::class);

        $storage->shouldReceive('getBucket')
            ->once()
            ->andReturn($bucket);

        $this->assertSame(
            'original-image',
            app(PublicImageDownloadService::class)->download(
                $storage,
                'event_images',
                self::PATH,
                'image/png'
            )
        );
    }

    private function mockVersionedStorage(
        string $generation,
        string $contents,
        int $requests = 1,
        int $downloads = 1,
        string $bucketName = 'bluepass-test'
    ): Storage {
        $object = Mockery::mock(StorageObject::class);

        $object->shouldReceive('info')
            ->times($requests)
            ->andReturn([
                'generation' => $generation,
                'bucket' => $bucketName,
                'size' => (string) strlen($contents),
                'contentType' => 'image/png',
            ]);

        $versioned = Mockery::mock(StorageObject::class);

        $versioned->shouldReceive('downloadAsString')
            ->times($downloads)
            ->andReturn($contents);

        $bucket = Mockery::mock(Bucket::class);

        $bucket->shouldReceive('object')
            ->times($requests)
            ->with(self::PATH)
            ->andReturn($object);

        $bucket->shouldReceive('object')
            ->times($downloads)
            ->with(
                self::PATH,
                ['generation' => $generation]
            )
            ->andReturn($versioned);

        $storage = Mockery::mock(Storage::class);

        $storage->shouldReceive('getBucket')
            ->times($requests)
            ->andReturn($bucket);

        return $storage;
    }
}