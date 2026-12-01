<?php

namespace Tests\Feature;

use Google\Cloud\Firestore\CollectionReference;
use Google\Cloud\Firestore\DocumentReference;
use Google\Cloud\Firestore\DocumentSnapshot;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Storage\Bucket;
use Google\Cloud\Storage\StorageObject;
use Kreait\Firebase\Contract\Storage;
use Mockery;
use Tests\TestCase;

class PublicEventImageControllerTest extends TestCase
{
    private const EVENT_ID = 'evento-prueba';

    private const COVER_PATH =
        'events/evento-prueba/cover/portada.png';

    private const GALLERY_PATH =
        'events/evento-prueba/gallery/imagen-uno.png';

    public function test_public_can_list_event_images(): void
    {
        $this->mockEvent();
        $this->expectNoStorageAccess();

        $this->getJson(
            '/api/events/evento-prueba/public-images'
        )
            ->assertStatus(200)
            ->assertJsonPath('images.cover.type', 'cover')
            ->assertJsonPath('images.cover.mimeType', 'image/png')
            ->assertJsonPath(
                'images.cover.url',
                '/api/events/evento-prueba/public-images/cover'
            )
            ->assertJsonCount(1, 'images.gallery')
            ->assertJsonPath(
                'images.gallery.0.id',
                'imagen-uno'
            )
            ->assertJsonPath(
                'images.gallery.0.mimeType',
                'image/png'
            )
            ->assertJsonPath(
                'images.gallery.0.url',
                '/api/events/evento-prueba/public-images/imagen-uno'
            );
    }

    public function test_public_can_download_event_cover(): void
    {
        $this->mockEvent();

        $contents = 'contenido-portada-prueba';

        $this->mockStorage(
            self::COVER_PATH,
            $contents
        );

        $response = $this->get(
            '/api/events/evento-prueba/public-images/cover'
        );

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'image/png');

        $response->assertHeader(
            'X-Content-Type-Options',
            'nosniff'
        );

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get('Cache-Control', '')
        );

        $this->assertSame(
            $contents,
            $response->getContent()
        );
    }

    public function test_public_can_download_gallery_image(): void
    {
        $this->mockEvent();

        $contents = 'contenido-galeria-prueba';

        $this->mockStorage(
            self::GALLERY_PATH,
            $contents
        );

        $response = $this->get(
            '/api/events/evento-prueba/public-images/imagen-uno'
        );

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'image/png');

        $this->assertSame(
            $contents,
            $response->getContent()
        );
    }

    public function test_public_cannot_list_draft_event_images(): void
    {
        $this->mockEvent([
            'status' => 'draft',
        ]);

        $this->expectNoStorageAccess();

        $this->getJson(
            '/api/events/evento-prueba/public-images'
        )->assertStatus(404);
    }

    public function test_public_cannot_download_draft_cover(): void
    {
        $this->mockEvent([
            'status' => 'draft',
        ]);

        $this->expectNoStorageAccess();

        $this->getJson(
            '/api/events/evento-prueba/public-images/cover'
        )->assertStatus(404);
    }

    public function test_public_cannot_download_unpublished_event_images(): void
    {
        $this->mockEvent([
            'status' => 'unpublished',
        ]);

        $this->expectNoStorageAccess();

        $this->getJson(
            '/api/events/evento-prueba/public-images/cover'
        )->assertStatus(404);
    }

    public function test_public_cannot_access_private_event_images(): void
    {
        $this->mockEvent([
            'visibility' => 'private',
        ]);

        $this->expectNoStorageAccess();

        $this->getJson(
            '/api/events/evento-prueba/public-images/cover'
        )->assertStatus(404);
    }

    public function test_public_cannot_access_event_marked_as_private(): void
    {
        $this->mockEvent([
            'isPrivate' => true,
        ]);

        $this->expectNoStorageAccess();

        $this->getJson(
            '/api/events/evento-prueba/public-images'
        )->assertStatus(404);
    }

    public function test_missing_event_returns_not_found(): void
    {
        $this->mockEvent([], false);

        $this->expectNoStorageAccess();

        $this->getJson(
            '/api/events/evento-prueba/public-images/cover'
        )->assertStatus(404);
    }

    public function test_missing_image_returns_not_found(): void
    {
        $this->mockEvent();

        $this->expectNoStorageAccess();

        $this->getJson(
            '/api/events/evento-prueba/public-images/inexistente'
        )->assertStatus(404);
    }

    public function test_event_without_images_returns_empty_gallery(): void
    {
        $this->mockEvent([
            'imagePath' => null,
            'imageMimeType' => null,
            'galleryImages' => [],
        ]);

        $this->expectNoStorageAccess();

        $this->getJson(
            '/api/events/evento-prueba/public-images'
        )
            ->assertStatus(200)
            ->assertJsonPath('images.cover', null)
            ->assertJsonPath('images.gallery', []);
    }

    public function test_image_from_another_event_is_rejected(): void
    {
        $this->mockEvent([
            'imagePath' =>
                'events/otro-evento/cover/portada.png',
        ]);

        $this->expectNoStorageAccess();

        $this->getJson(
            '/api/events/evento-prueba/public-images/cover'
        )->assertStatus(404);
    }

    public function test_unsafe_image_path_is_rejected(): void
    {
        $this->mockEvent([
            'imagePath' =>
                'events/evento-prueba/cover/../privada.png',
        ]);

        $this->expectNoStorageAccess();

        $this->getJson(
            '/api/events/evento-prueba/public-images/cover'
        )->assertStatus(404);
    }

    public function test_unsupported_image_format_is_rejected(): void
    {
        $this->mockEvent([
            'imagePath' =>
                'events/evento-prueba/cover/archivo.pdf',
            'imageMimeType' => 'application/pdf',
        ]);

        $this->expectNoStorageAccess();

        $this->getJson(
            '/api/events/evento-prueba/public-images/cover'
        )->assertStatus(404);
    }

    public function test_missing_storage_object_returns_not_found(): void
    {
        $this->mockEvent();

        $this->mockStorage(
            self::COVER_PATH,
            '',
            false
        );

        $this->getJson(
            '/api/events/evento-prueba/public-images/cover'
        )->assertStatus(404);
    }

    public function test_storage_failure_is_handled(): void
    {
        $this->mockEvent();

        $storage = Mockery::mock(Storage::class);

        $storage->shouldReceive('getBucket')
            ->once()
            ->andThrow(
                new \RuntimeException(
                    'Error simulado de Storage'
                )
            );

        $this->app->instance(
            Storage::class,
            $storage
        );

        $this->getJson(
            '/api/events/evento-prueba/public-images/cover'
        )
            ->assertStatus(500)
            ->assertJsonPath(
                'message',
                'No fue posible consultar la imagen.'
            );
    }

    public function test_firestore_failure_is_handled(): void
    {
        $firestore = Mockery::mock(
            FirestoreClient::class
        );

        $firestore->shouldReceive('collection')
            ->once()
            ->with('events')
            ->andThrow(
                new \RuntimeException(
                    'Error simulado de Firestore'
                )
            );

        $this->app->instance(
            FirestoreClient::class,
            $firestore
        );

        $this->expectNoStorageAccess();

        $this->getJson(
            '/api/events/evento-prueba/public-images'
        )
            ->assertStatus(500)
            ->assertJsonPath(
                'message',
                'No fue posible consultar las imágenes.'
            );
    }

    public function test_invalid_event_identifier_is_rejected(): void
    {
        $firestore = Mockery::mock(
            FirestoreClient::class
        );

        $firestore->shouldNotReceive('collection');

        $this->app->instance(
            FirestoreClient::class,
            $firestore
        );

        $this->expectNoStorageAccess();

        $this->getJson(
            '/api/events/evento.invalido/public-images'
        )->assertStatus(404);
    }

    /**
     * Simular un evento de Firestore.
     */
    private function mockEvent(
        array $changes = [],
        bool $exists = true
    ): void {
        $event = array_merge([
            'name' => 'Evento de prueba BluePass',
            'status' => 'published',
            'visibility' => 'public',
            'isPrivate' => false,
            'imagePath' => self::COVER_PATH,
            'imageMimeType' => 'image/png',
            'galleryImages' => [
                [
                    'id' => 'imagen-uno',
                    'path' => self::GALLERY_PATH,
                    'mimeType' => 'image/png',
                ],
            ],
        ], $changes);

        $snapshot = Mockery::mock(
            DocumentSnapshot::class
        );

        $snapshot->shouldReceive('exists')
            ->once()
            ->andReturn($exists);

        if ($exists) {
            $snapshot->shouldReceive('data')
                ->once()
                ->andReturn($event);
        } else {
            $snapshot->shouldNotReceive('data');
        }

        $document = Mockery::mock(
            DocumentReference::class
        );

        $document->shouldReceive('snapshot')
            ->once()
            ->andReturn($snapshot);

        $events = Mockery::mock(
            CollectionReference::class
        );

        $events->shouldReceive('document')
            ->once()
            ->with(self::EVENT_ID)
            ->andReturn($document);

        $firestore = Mockery::mock(
            FirestoreClient::class
        );

        $firestore->shouldReceive('collection')
            ->once()
            ->with('events')
            ->andReturn($events);

        $this->app->instance(
            FirestoreClient::class,
            $firestore
        );
    }

    /**
     * Simular la descarga de Firebase Storage.
     */
    private function mockStorage(
        string $path,
        string $contents,
        bool $exists = true
    ): void {
        $object = Mockery::mock(
            StorageObject::class
        );

        $object->shouldReceive('exists')
            ->once()
            ->andReturn($exists);

        if ($exists) {
            $object->shouldReceive('downloadAsString')
                ->once()
                ->andReturn($contents);
        } else {
            $object->shouldNotReceive(
                'downloadAsString'
            );
        }

        $bucket = Mockery::mock(Bucket::class);

        $bucket->shouldReceive('object')
            ->once()
            ->with($path)
            ->andReturn($object);

        $storage = Mockery::mock(Storage::class);

        $storage->shouldReceive('getBucket')
            ->once()
            ->andReturn($bucket);

        $this->app->instance(
            Storage::class,
            $storage
        );
    }

    /**
     * Confirmar que no se acceda a Storage real.
     */
    private function expectNoStorageAccess(): void
    {
        $storage = Mockery::mock(Storage::class);

        $storage->shouldNotReceive('getBucket');

        $this->app->instance(
            Storage::class,
            $storage
        );
    }
}