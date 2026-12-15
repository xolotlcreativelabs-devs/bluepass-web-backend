<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\PublicContentCacheService;
use App\Services\PublicImageDownloadService;
use Google\Cloud\Firestore\CollectionReference;
use Google\Cloud\Firestore\DocumentReference;
use Google\Cloud\Firestore\DocumentSnapshot;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Storage\Bucket;
use Google\Cloud\Storage\StorageObject;
use Illuminate\Support\Facades\Cache;
use Kreait\Firebase\Contract\Storage;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class PublicImageCacheSecurityTest extends TestCase
{
    private const ID = 'cache-security-test';

    private const EVENT_URL =
        '/api/events/cache-security-test/public-images/cover';

    private const NEWS_URL =
        '/api/news/cache-security-test/images/cover';

    private const EVENT_PATH =
        'events/cache-security-test/cover/portada.png';

    private const NEWS_PATH =
        'news/cache-security-test/cover/portada.png';

    private const CONTENTS = 'bluepass-test-image';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'performance.public_cache.enabled' => true,
            'performance.public_cache.store' => 'array',
            'performance.public_cache.image_ttl' => 600,
            'performance.public_cache.max_image_bytes' =>
                5 * 1024 * 1024,
        ]);

        Cache::store('array')->flush();

        $this->assertTrue(
            app(PublicContentCacheService::class)->enabled()
        );
    }

    public function test_unpublished_event_cannot_serve_cached_image(): void
    {
        $this->assertEventBecomesInaccessible([
            'status' => 'unpublished',
        ]);
    }

    public function test_private_event_cannot_serve_cached_image(): void
    {
        $this->assertEventBecomesInaccessible([
            'visibility' => 'private',
        ]);
    }

    public function test_event_marked_private_cannot_serve_cached_image(): void
    {
        $this->assertEventBecomesInaccessible([
            'isPrivate' => true,
        ]);
    }

    public function test_cancelled_event_cannot_serve_cached_image(): void
    {
        $this->assertEventBecomesInaccessible([
            'status' => 'cancelled',
        ]);
    }

    public function test_removed_event_cover_cannot_be_served(): void
    {
        $this->assertEventBecomesInaccessible([
            'imagePath' => null,
            'imageMimeType' => null,
        ]);
    }

    public function test_unsafe_event_path_cannot_access_cached_image(): void
    {
        $this->assertEventBecomesInaccessible([
            'imagePath' => 'events/another-event/cover/portada.png',
        ]);
    }

    public function test_unpublished_news_cannot_serve_cached_cover(): void
    {
        $this->assertNewsBecomesInaccessible([
            'status' => 'unpublished',
        ]);
    }

    public function test_archived_news_cannot_serve_cached_cover(): void
    {
        $this->assertNewsBecomesInaccessible([
            'status' => 'archived',
        ]);
    }

    public function test_draft_news_cannot_serve_cached_cover(): void
    {
        $this->assertNewsBecomesInaccessible([
            'status' => 'draft',
        ]);
    }

    public function test_removed_news_cover_cannot_be_served(): void
    {
        $this->assertNewsBecomesInaccessible([
            'imagePath' => null,
            'imageMimeType' => null,
        ]);
    }

    public function test_deleted_event_cannot_serve_cached_image(): void
    {
        $this->mockFirestore(
            'events',
            [
                $this->eventData(),
                null,
            ]
        );

        $this->mockStorage(self::EVENT_PATH);

        $this->assertImageResponse(
            self::EVENT_URL
        );

        $this->getJson(self::EVENT_URL)
            ->assertStatus(404);
    }

    public function test_deleted_news_cannot_serve_cached_image(): void
    {
        $this->mockFirestore(
            'news',
            [
                $this->newsData(),
                null,
            ]
        );

        $this->mockStorage(self::NEWS_PATH);

        $this->assertImageResponse(
            self::NEWS_URL
        );

        $this->getJson(self::NEWS_URL)
            ->assertStatus(404);
    }

    public function test_public_event_reuses_cached_image(): void
    {
        $this->mockFirestore(
            'events',
            [
                $this->eventData(),
                $this->eventData(),
            ]
        );

        $this->mockStorage(
            self::EVENT_PATH,
            2
        );

        $this->assertImageResponse(
            self::EVENT_URL
        );

        $this->assertImageResponse(
            self::EVENT_URL
        );
    }

    public function test_public_news_reuses_cached_image(): void
    {
        $this->mockFirestore(
            'news',
            [
                $this->newsData(),
                $this->newsData(),
            ]
        );

        $this->mockStorage(
            self::NEWS_PATH,
            2
        );

        $this->assertImageResponse(
            self::NEWS_URL
        );

        $this->assertImageResponse(
            self::NEWS_URL
        );
    }

    public function test_firestore_failure_does_not_expose_cached_event(): void
    {
        $this->mockFirestore(
            'events',
            [
                $this->eventData(),
                new RuntimeException('Simulated Firestore failure'),
            ]
        );

        $this->mockStorage(self::EVENT_PATH);

        $this->assertImageResponse(
            self::EVENT_URL
        );

        $this->getJson(self::EVENT_URL)
            ->assertStatus(500);
    }

    public function test_firestore_failure_does_not_expose_cached_news(): void
    {
        $this->mockFirestore(
            'news',
            [
                $this->newsData(),
                new RuntimeException('Simulated Firestore failure'),
            ]
        );

        $this->mockStorage(self::NEWS_PATH);

        $this->assertImageResponse(
            self::NEWS_URL
        );

        $this->getJson(self::NEWS_URL)
            ->assertStatus(500);
    }

    private function assertEventBecomesInaccessible(
        array $changes
    ): void {
        $this->mockFirestore(
            'events',
            [
                $this->eventData(),
                $this->eventData($changes),
            ]
        );

        $this->mockStorage(self::EVENT_PATH);

        $this->assertImageResponse(
            self::EVENT_URL
        );

        $this->getJson(self::EVENT_URL)
            ->assertStatus(404);
    }

    private function assertNewsBecomesInaccessible(
        array $changes
    ): void {
        $this->mockFirestore(
            'news',
            [
                $this->newsData(),
                $this->newsData($changes),
            ]
        );

        $this->mockStorage(self::NEWS_PATH);

        $this->assertImageResponse(
            self::NEWS_URL
        );

        $this->getJson(self::NEWS_URL)
            ->assertStatus(404);
    }

    private function assertImageResponse(
        string $url
    ): void {
        $response = $this->get($url);

        $response->assertStatus(200);

        $response->assertHeader(
            'Content-Type',
            'image/png'
        );

        $response->assertHeader(
            'X-Content-Type-Options',
            'nosniff'
        );

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get(
                'Cache-Control',
                ''
            )
        );

        $this->assertSame(
            self::CONTENTS,
            $response->getContent()
        );
    }

    private function eventData(
        array $changes = []
    ): array {
        return array_merge([
            'name' => 'Evento de seguridad',
            'status' => 'published',
            'visibility' => 'public',
            'isPrivate' => false,
            'imagePath' => self::EVENT_PATH,
            'imageMimeType' => 'image/png',
            'galleryImages' => [],
        ], $changes);
    }

    private function newsData(
        array $changes = []
    ): array {
        return array_merge([
            'title' => 'Noticia de seguridad',
            'status' => 'published',
            'imagePath' => self::NEWS_PATH,
            'imageMimeType' => 'image/png',
        ], $changes);
    }

    private function mockFirestore(
        string $collection,
        array $states
    ): void {
        $document = Mockery::mock(
            DocumentReference::class
        );

        $position = 0;

        $document->shouldReceive('snapshot')
            ->times(count($states))
            ->andReturnUsing(
                function () use (
                    $states,
                    &$position
                ) {
                    $state = $states[$position++];

                    if ($state instanceof \Throwable) {
                        throw $state;
                    }

                    $snapshot = Mockery::mock(
                        DocumentSnapshot::class
                    );

                    $snapshot->shouldReceive('exists')
                        ->once()
                        ->andReturn($state !== null);

                    if ($state !== null) {
                        $snapshot->shouldReceive('data')
                            ->once()
                            ->andReturn($state);
                    } else {
                        $snapshot->shouldNotReceive(
                            'data'
                        );
                    }

                    return $snapshot;
                }
            );

        $reference = Mockery::mock(
            CollectionReference::class
        );

        $reference->shouldReceive('document')
            ->times(count($states))
            ->with(self::ID)
            ->andReturn($document);

        $firestore = Mockery::mock(
            FirestoreClient::class
        );

        $firestore->shouldReceive('collection')
            ->times(count($states))
            ->with($collection)
            ->andReturn($reference);

        $firestore->shouldNotReceive(
            'runTransaction'
        );

        $this->app->instance(
            FirestoreClient::class,
            $firestore
        );
    }

    private function mockStorage(
        string $path,
        int $requests = 1
    ): void {
        $object = Mockery::mock(
            StorageObject::class
        );

        $object->shouldReceive('info')
            ->times($requests)
            ->andReturn([
                'bucket' => 'bluepass-cache-security-test',
                'generation' => '100',
                'size' => (string) strlen(self::CONTENTS),
                'contentType' => 'image/png',
            ]);

        $versioned = Mockery::mock(
            StorageObject::class
        );

        $versioned->shouldReceive('downloadAsString')
            ->once()
            ->andReturn(self::CONTENTS);

        $bucket = Mockery::mock(
            Bucket::class
        );

        $bucket->shouldReceive('object')
            ->times($requests)
            ->with($path)
            ->andReturn($object);

        $bucket->shouldReceive('object')
            ->once()
            ->with(
                $path,
                ['generation' => '100']
            )
            ->andReturn($versioned);

        $storage = Mockery::mock(
            Storage::class
        );

        $storage->shouldReceive('getBucket')
            ->times($requests)
            ->andReturn($bucket);

        $this->app->instance(
            Storage::class,
            $storage
        );
    }
}