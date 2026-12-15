<?php

namespace Tests\Feature;

use Google\Cloud\Firestore\CollectionReference;
use Google\Cloud\Firestore\DocumentReference;
use Google\Cloud\Firestore\DocumentSnapshot;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use Google\Cloud\Storage\Bucket;
use Google\Cloud\Storage\StorageObject;
use Illuminate\Http\UploadedFile;
use Kreait\Firebase\Auth\UserRecord;
use Kreait\Firebase\Contract\Auth;
use Kreait\Firebase\Contract\Storage;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\UnencryptedToken;
use Mockery;
use Tests\TestCase;

class NewsImageControllerTest extends TestCase
{
    private const NEWS_ID = 'noticia-prueba';

    private const UID = 'firebase-uid-prueba';

    private const COVER_PATH =
        'news/noticia-prueba/cover/portada.png';

    private const COVER_URL =
        '/api/news/noticia-prueba/images/cover';

    /**
     * Consultar la portada de una noticia publicada.
     */
    public function test_public_can_download_news_cover(): void
    {
        $this->mockNews();

        $contents = 'contenido-portada-noticia';

        $this->mockDownload($contents);

        $response = $this->get(self::COVER_URL);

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
            $response->headers->get('Cache-Control', '')
        );

        $this->assertSame(
            $contents,
            $response->getContent()
        );
    }

    public function test_public_cannot_download_draft_news_cover(): void
    {
        $this->mockNews([
            'status' => 'draft',
        ]);

        $this->expectNoStorageAccess();

        $this->getJson(self::COVER_URL)
            ->assertStatus(404);
    }

    public function test_public_cannot_download_unpublished_news_cover(): void
    {
        $this->mockNews([
            'status' => 'unpublished',
        ]);

        $this->expectNoStorageAccess();

        $this->getJson(self::COVER_URL)
            ->assertStatus(404);
    }

    public function test_missing_news_returns_not_found(): void
    {
        $this->mockNews([], false);

        $this->expectNoStorageAccess();

        $this->getJson(self::COVER_URL)
            ->assertStatus(404);
    }

    public function test_news_without_cover_returns_not_found(): void
    {
        $this->mockNews([
            'imagePath' => null,
            'imageMimeType' => null,
        ]);

        $this->expectNoStorageAccess();

        $this->getJson(self::COVER_URL)
            ->assertStatus(404);
    }

    public function test_cover_from_another_news_is_rejected(): void
    {
        $this->mockNews([
            'imagePath' =>
                'news/otra-noticia/cover/portada.png',
        ]);

        $this->expectNoStorageAccess();

        $this->getJson(self::COVER_URL)
            ->assertStatus(404);
    }

    public function test_unsafe_cover_path_is_rejected(): void
    {
        $this->mockNews([
            'imagePath' =>
                'news/noticia-prueba/cover/../privada.png',
        ]);

        $this->expectNoStorageAccess();

        $this->getJson(self::COVER_URL)
            ->assertStatus(404);
    }

    public function test_unsupported_cover_format_is_rejected(): void
    {
        $this->mockNews([
            'imagePath' =>
                'news/noticia-prueba/cover/archivo.pdf',
            'imageMimeType' => 'application/pdf',
        ]);

        $this->expectNoStorageAccess();

        $this->getJson(self::COVER_URL)
            ->assertStatus(404);
    }

    public function test_missing_storage_object_returns_not_found(): void
    {
        $this->mockNews();

        $this->mockDownload('', false);

        $this->getJson(self::COVER_URL)
            ->assertStatus(404);
    }

    public function test_invalid_news_identifier_is_rejected(): void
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
            '/api/news/noticia.invalida/images/cover'
        )->assertStatus(404);
    }

    public function test_storage_failure_is_handled(): void
    {
        $this->mockNews();

        $storage = Mockery::mock(Storage::class);

        $storage->shouldReceive('getBucket')
            ->once()
            ->andThrow(new \RuntimeException(
                'Error simulado de Storage'
            ));

        $this->app->instance(
            Storage::class,
            $storage
        );

        $this->getJson(self::COVER_URL)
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
            ->with('news')
            ->andThrow(new \RuntimeException(
                'Error simulado de Firestore'
            ));

        $this->app->instance(
            FirestoreClient::class,
            $firestore
        );

        $this->expectNoStorageAccess();

        $this->getJson(self::COVER_URL)
            ->assertStatus(500);
    }

    /**
     * Exigir autenticacion para subir portadas.
     */
    public function test_cover_upload_requires_authentication(): void
    {
        $auth = Mockery::mock(Auth::class);

        $auth->shouldNotReceive('verifyIdToken');

        $this->app->instance(Auth::class, $auth);

        $firestore = Mockery::mock(
            FirestoreClient::class
        );

        $firestore->shouldNotReceive('collection');

        $this->app->instance(
            FirestoreClient::class,
            $firestore
        );

        $this->expectNoStorageAccess();

        $this->postJson(self::COVER_URL, [])
            ->assertStatus(401);
    }

    public function test_customer_cannot_upload_news_cover(): void
    {
        $this->mockUser('customer');

        $this->expectNoNewsChanges();
        $this->expectNoStorageAccess();

        $this->withToken('token-ficticio')
            ->postJson(self::COVER_URL, [])
            ->assertStatus(403);
    }

    public function test_seller_cannot_upload_news_cover(): void
    {
        $this->mockUser('seller');

        $this->expectNoNewsChanges();
        $this->expectNoStorageAccess();

        $this->withToken('token-ficticio')
            ->postJson(self::COVER_URL, [])
            ->assertStatus(403);
    }

    public function test_admin_must_provide_an_image(): void
    {
        $this->mockUser('admin');

        $this->expectNoNewsChanges();
        $this->expectNoStorageAccess();

        $this->withToken('token-ficticio')
            ->postJson(self::COVER_URL, [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('image');
    }

    public function test_admin_cannot_upload_pdf(): void
    {
        $this->mockUser('admin');

        $this->expectNoNewsChanges();
        $this->expectNoStorageAccess();

        $file = UploadedFile::fake()->create(
            'archivo.pdf',
            100,
            'application/pdf'
        );

        $this->withToken('token-ficticio')
            ->post(
                self::COVER_URL,
                ['image' => $file],
                ['Accept' => 'application/json']
            )
            ->assertStatus(422);
    }

    public function test_admin_cannot_upload_oversized_image(): void
    {
        $this->mockUser('admin');

        $this->expectNoNewsChanges();
        $this->expectNoStorageAccess();

        $file = $this->validImage()->size(5121);

        $this->withToken('token-ficticio')
            ->post(
                self::COVER_URL,
                ['image' => $file],
                ['Accept' => 'application/json']
            )
            ->assertStatus(422);
    }

    public function test_admin_cannot_upload_cover_to_missing_news(): void
    {
        $this->mockUser('admin');

        $this->mockNews([], false);

        $this->expectNoStorageAccess();

        $this->withToken('token-ficticio')
            ->post(
                self::COVER_URL,
                ['image' => $this->validImage()],
                ['Accept' => 'application/json']
            )
            ->assertStatus(404);
    }

    /**
     * Guardar una portada y su auditoria.
     */
    public function test_admin_can_upload_news_cover(): void
    {
        $this->mockUser('admin');

        $this->mockNewsUpload();

        $this->mockUploadStorage();

        $this->withToken('token-ficticio')
            ->post(
                self::COVER_URL,
                ['image' => $this->validImage()],
                ['Accept' => 'application/json']
            )
            ->assertStatus(200)
            ->assertJsonPath('image.type', 'cover')
            ->assertJsonPath(
                'image.mimeType',
                'image/png'
            )
            ->assertJsonPath(
                'image.url',
                self::COVER_URL
            );
    }

    public function test_cover_upload_handles_closed_storage_stream(): void
    {
        $this->mockUser('admin');

        $this->mockNewsUpload();

        $bucket = Mockery::mock(Bucket::class);

        $bucket->shouldReceive('upload')
            ->once()
            ->andReturnUsing(function ($stream, $options) {
                $this->assertTrue(is_resource($stream));

                $this->assertStringStartsWith(
                    'news/noticia-prueba/cover/',
                    $options['name']
                );

                $this->assertSame(
                    'image/png',
                    $options['metadata']['contentType']
                );

                // Simular que la biblioteca de Storage
                // cierra el recurso despues de subirlo.
                fclose($stream);

                return Mockery::mock(StorageObject::class);
            });

        $bucket->shouldNotReceive('object');

        $storage = Mockery::mock(Storage::class);

        $storage->shouldReceive('getBucket')
            ->once()
            ->andReturn($bucket);

        $this->app->instance(
            Storage::class,
            $storage
        );

        $this->withToken('token-ficticio')
            ->post(
                self::COVER_URL,
                ['image' => $this->validImage()],
                ['Accept' => 'application/json']
            )
            ->assertStatus(200)
            ->assertJsonPath(
                'message',
                'Portada guardada correctamente.'
            )
            ->assertJsonPath('image.type', 'cover')
            ->assertJsonPath(
                'image.mimeType',
                'image/png'
            )
            ->assertJsonPath(
                'image.url',
                self::COVER_URL
            );
    }

    public function test_admin_can_replace_existing_cover(): void
    {
        $this->mockUser('admin');

        $this->mockNewsUpload(self::COVER_PATH);

        $this->mockUploadStorage(self::COVER_PATH);

        $this->withToken('token-ficticio')
            ->post(
                self::COVER_URL,
                ['image' => $this->validImage()],
                ['Accept' => 'application/json']
            )
            ->assertStatus(200)
            ->assertJsonPath(
                'image.url',
                self::COVER_URL
            );
    }

    /**
     * Simular el usuario autenticado.
     */
    private function mockUser(string $role): void
    {
        $token = Mockery::mock(
            UnencryptedToken::class
        );

        $token->shouldReceive('claims')
            ->once()
            ->andReturn(new DataSet([
                'sub' => self::UID,
                'auth_time' => time() - 60,
            ], ''));

        $user = UserRecord::fromResponseData([
            'localId' => self::UID,
            'email' => 'usuario@ejemplo.com',
            'emailVerified' => true,
            'disabled' => false,
            'createdAt' => '2026-11-12T12:00:00Z',
        ]);

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->once()
            ->with('token-ficticio', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->once()
            ->with(self::UID)
            ->andReturn($user);

        $this->app->instance(Auth::class, $auth);

        $snapshot = Mockery::mock(
            DocumentSnapshot::class
        );

        $snapshot->shouldReceive('exists')
            ->once()
            ->andReturn(true);

        $snapshot->shouldReceive('data')
            ->once()
            ->andReturn([
                'name' => 'Usuario de prueba',
                'email' => 'usuario@ejemplo.com',
                'role' => $role,
                'status' => 'active',
                'authSubject' => self::UID,
            ]);

        $document = Mockery::mock(
            DocumentReference::class
        );

        $document->shouldReceive('snapshot')
            ->once()
            ->andReturn($snapshot);

        $users = Mockery::mock(
            CollectionReference::class
        );

        $users->shouldReceive('document')
            ->once()
            ->with(self::UID)
            ->andReturn($document);

        $firestore = Mockery::mock(
            FirestoreClient::class
        );

        $firestore->shouldReceive('collection')
            ->once()
            ->with('users')
            ->andReturn($users);

        $this->app->instance(
            FirestoreClient::class,
            $firestore
        );
    }

    /**
     * Obtener Firestore simulado.
     */
    private function firestore(): FirestoreClient
    {
        if ($this->app->resolved(FirestoreClient::class)) {
            return $this->app->make(
                FirestoreClient::class
            );
        }

        $firestore = Mockery::mock(
            FirestoreClient::class
        );

        $this->app->instance(
            FirestoreClient::class,
            $firestore
        );

        return $firestore;
    }

    /**
     * Simular la consulta de una noticia.
     */
    private function mockNews(
        array $changes = [],
        bool $exists = true
    ): void {
        $firestore = $this->firestore();

        $data = array_merge([
            'status' => 'published',
            'title' => 'Noticia de prueba',
            'imagePath' => self::COVER_PATH,
            'imageMimeType' => 'image/png',
            'imageUrl' => self::COVER_URL,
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
                ->andReturn($data);
        } else {
            $snapshot->shouldNotReceive('data');
        }

        $document = Mockery::mock(
            DocumentReference::class
        );

        $document->shouldReceive('snapshot')
            ->once()
            ->andReturn($snapshot);

        $news = Mockery::mock(
            CollectionReference::class
        );

        $news->shouldReceive('document')
            ->once()
            ->with(self::NEWS_ID)
            ->andReturn($document);

        $firestore->shouldReceive('collection')
            ->once()
            ->with('news')
            ->andReturn($news);

        $firestore->shouldNotReceive('runTransaction');
    }

    /**
     * Simular la transaccion de una portada.
     */
    private function mockNewsUpload(
        ?string $oldPath = null
    ): void {
        $firestore = $this->firestore();

        $initialSnapshot = Mockery::mock(
            DocumentSnapshot::class
        );

        $initialSnapshot->shouldReceive('exists')
            ->once()
            ->andReturn(true);

        $document = Mockery::mock(
            DocumentReference::class
        );

        $document->shouldReceive('snapshot')
            ->once()
            ->andReturn($initialSnapshot);

        $document->shouldNotReceive('update');

        $news = Mockery::mock(
            CollectionReference::class
        );

        $news->shouldReceive('document')
            ->once()
            ->with(self::NEWS_ID)
            ->andReturn($document);

        $firestore->shouldReceive('collection')
            ->once()
            ->with('news')
            ->andReturn($news);

        $transactionSnapshot = Mockery::mock(
            DocumentSnapshot::class
        );

        $transactionSnapshot->shouldReceive('exists')
            ->once()
            ->andReturn(true);

        $transactionSnapshot->shouldReceive('data')
            ->once()
            ->andReturn([
                'status' => 'draft',
                'imagePath' => $oldPath,
                'imageMimeType' => $oldPath === null
                    ? null
                    : 'image/png',
            ]);

        $auditDocument = Mockery::mock(
            DocumentReference::class
        );

        $auditCollection = Mockery::mock(
            CollectionReference::class
        );

        $auditCollection->shouldReceive('newDocument')
            ->once()
            ->andReturn($auditDocument);

        $firestore->shouldReceive('collection')
            ->once()
            ->with('audit_logs')
            ->andReturn($auditCollection);

        $transaction = Mockery::mock(
            Transaction::class
        );

        $transaction->shouldReceive('snapshot')
            ->once()
            ->with($document)
            ->andReturn($transactionSnapshot);

        $transaction->shouldReceive('update')
            ->once()
            ->with(
                $document,
                Mockery::on(function ($updates) use ($oldPath) {
                    $fields = [];

                    foreach ($updates as $update) {
                        $fields[$update['path']] =
                            $update['value'];
                    }

                    $path = $fields['imagePath'] ?? null;

                    return count($fields) === 4
                        && is_string($path)
                        && str_starts_with(
                            $path,
                            'news/noticia-prueba/cover/'
                        )
                        && str_ends_with($path, '.png')
                        && $path !== $oldPath
                        && ($fields['imageMimeType'] ?? null)
                            === 'image/png'
                        && ($fields['imageUrl'] ?? null)
                            === self::COVER_URL
                        && isset($fields['updatedAt']);
                })
            );

        $transaction->shouldReceive('create')
            ->once()
            ->with(
                $auditDocument,
                Mockery::on(function ($data) {
                    $fields = $data['changedFields'] ?? [];

                    if (!is_array($fields)) {
                        return false;
                    }

                    sort($fields);

                    return ($data['action'] ?? null)
                            === 'updated'
                        && ($data['resourceType'] ?? null)
                            === 'news'
                        && ($data['resourceId'] ?? null)
                            === self::NEWS_ID
                        && ($data['actorId'] ?? null)
                            === self::UID
                        && ($data['actorRole'] ?? null)
                            === 'admin'
                        && $fields === [
                            'imageMimeType',
                            'imagePath',
                            'imageUrl',
                        ]
                        && isset($data['createdAt']);
                })
            );

        $firestore->shouldReceive('runTransaction')
            ->once()
            ->with(Mockery::type('callable'))
            ->andReturnUsing(
                fn ($callback) => $callback($transaction)
            );
    }

    /**
     * Simular la descarga desde Storage.
     */
    private function mockDownload(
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
            $object->shouldNotReceive('downloadAsString');
        }

        $bucket = Mockery::mock(Bucket::class);

        $bucket->shouldReceive('object')
            ->once()
            ->with(self::COVER_PATH)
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
     * Simular la subida y reemplazo de archivos.
     */
    private function mockUploadStorage(
        ?string $oldPath = null
    ): void {
        $bucket = Mockery::mock(Bucket::class);

        $bucket->shouldReceive('upload')
            ->once()
            ->with(
                Mockery::on(
                    fn ($stream) => is_resource($stream)
                ),
                Mockery::on(function ($options) {
                    return str_starts_with(
                        $options['name'] ?? '',
                        'news/noticia-prueba/cover/'
                    )
                        && str_ends_with(
                            $options['name'] ?? '',
                            '.png'
                        )
                        && (
                            $options['metadata']['contentType']
                            ?? null
                        ) === 'image/png';
                })
            )
            ->andReturn(
                Mockery::mock(StorageObject::class)
            );

        if ($oldPath !== null) {
            $oldObject = Mockery::mock(
                StorageObject::class
            );

            $oldObject->shouldReceive('exists')
                ->once()
                ->andReturn(true);

            $oldObject->shouldReceive('delete')
                ->once();

            $bucket->shouldReceive('object')
                ->once()
                ->with($oldPath)
                ->andReturn($oldObject);
        } else {
            $bucket->shouldNotReceive('object');
        }

        $storage = Mockery::mock(Storage::class);

        $storage->shouldReceive('getBucket')
            ->times($oldPath === null ? 1 : 2)
            ->andReturn($bucket);

        $this->app->instance(
            Storage::class,
            $storage
        );
    }

    private function expectNoNewsChanges(): void
    {
        $firestore = $this->firestore();

        $firestore->shouldNotReceive('collection')
            ->with('news');

        $firestore->shouldNotReceive('collection')
            ->with('audit_logs');

        $firestore->shouldNotReceive('runTransaction');
    }

    private function expectNoStorageAccess(): void
    {
        $storage = Mockery::mock(Storage::class);

        $storage->shouldNotReceive('getBucket');

        $this->app->instance(
            Storage::class,
            $storage
        );
    }

    /**
     * Crear una imagen PNG valida.
     */
    private function validImage(): UploadedFile
    {
        $contents = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91Jpz'.
            'AAAAFklEQVR4nGP8z8DAwMDAxMDAwMDAAAANHQEDasKb6QAA'.
            'AABJRU5ErkJggg==',
            true
        );

        return UploadedFile::fake()->createWithContent(
            'portada.png',
            $contents
        );
    }
}