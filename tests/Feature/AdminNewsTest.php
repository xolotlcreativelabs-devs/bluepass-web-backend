<?php

namespace Tests\Feature;

use DateTimeImmutable;
use Google\Cloud\Firestore\CollectionReference;
use Google\Cloud\Firestore\DocumentReference;
use Google\Cloud\Firestore\DocumentSnapshot;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\QuerySnapshot;
use Google\Cloud\Storage\Bucket;
use Google\Cloud\Storage\StorageObject;
use Kreait\Firebase\Auth\UserRecord;
use Kreait\Firebase\Contract\Auth;
use Kreait\Firebase\Contract\Storage;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\UnencryptedToken;
use Mockery;
use Tests\TestCase;

class AdminNewsTest extends TestCase
{
    private const TOKEN = 'token-ficticio';

    private const ENDPOINTS = [
        '/api/admin/news',
        '/api/admin/news/noticia-prueba',
        '/api/admin/news/noticia-prueba/images/cover',
    ];

    public function test_admin_routes_require_authentication(): void
    {
        $auth = Mockery::mock(Auth::class);

        $auth->shouldNotReceive('verifyIdToken');

        $firestore = Mockery::mock(FirestoreClient::class);
        $firestore->shouldNotReceive('collection');

        $this->app->instance(Auth::class, $auth);
        $this->app->instance(FirestoreClient::class, $firestore);

        $this->app->instance(
            Storage::class,
            Mockery::mock(Storage::class)
        );

        foreach (self::ENDPOINTS as $endpoint) {
            $this->getJson($endpoint)->assertStatus(401);
        }
    }

    public function test_customer_cannot_access_admin_news(): void
    {
        $firestore = $this->mockUser('customer', 3);

        $firestore->shouldNotReceive('collection')
            ->with('news');

        foreach (self::ENDPOINTS as $endpoint) {
            $this->withToken(self::TOKEN)
                ->getJson($endpoint)
                ->assertStatus(403);
        }
    }

    public function test_seller_cannot_access_admin_news(): void
    {
        $firestore = $this->mockUser('seller', 3);

        $firestore->shouldNotReceive('collection')
            ->with('news');

        foreach (self::ENDPOINTS as $endpoint) {
            $this->withToken(self::TOKEN)
                ->getJson($endpoint)
                ->assertStatus(403);
        }
    }

    public function test_admin_can_list_all_news_statuses(): void
    {
        $firestore = $this->mockUser('admin');

        $this->mockDirectory($firestore);

        $this->withToken(self::TOKEN)
            ->getJson('/api/admin/news')
            ->assertOk()
            ->assertJsonCount(3, 'news')
            ->assertJsonPath('summary.total', 3)
            ->assertJsonPath('summary.draft', 1)
            ->assertJsonPath('summary.published', 1)
            ->assertJsonPath('summary.unpublished', 1)
            ->assertJsonPath('pagination.total', 3)
            ->assertJsonStructure([
                'message',
                'news' => [
                    '*' => [
                        'id',
                        'title',
                        'summary',
                        'content',
                        'authorId',
                        'status',
                        'imageUrl',
                        'createdAt',
                        'updatedAt',
                        'publishedAt',
                    ],
                ],
                'summary',
                'pagination',
            ]);
    }

    public function test_admin_can_filter_unpublished_news(): void
    {
        $firestore = $this->mockUser('admin');

        $this->mockDirectory($firestore);

        $this->withToken(self::TOKEN)
            ->getJson('/api/admin/news?status=unpublished')
            ->assertOk()
            ->assertJsonCount(1, 'news')
            ->assertJsonPath(
                'news.0.status',
                'unpublished'
            )
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('summary.total', 3);
    }

    public function test_admin_can_search_news(): void
    {
        $firestore = $this->mockUser('admin');

        $this->mockDirectory($firestore);

        $this->withToken(self::TOKEN)
            ->getJson('/api/admin/news?search=FESTIVAL')
            ->assertOk()
            ->assertJsonCount(1, 'news')
            ->assertJsonPath('news.0.id', 'noticia-1');
    }

    public function test_admin_can_filter_by_author(): void
    {
        $firestore = $this->mockUser('admin');

        $this->mockDirectory($firestore);

        $this->withToken(self::TOKEN)
            ->getJson('/api/admin/news?authorId=autor-2')
            ->assertOk()
            ->assertJsonCount(1, 'news')
            ->assertJsonPath('news.0.authorId', 'autor-2');
    }

    public function test_admin_can_paginate_news(): void
    {
        $firestore = $this->mockUser('admin');

        $this->mockDirectory($firestore);

        $this->withToken(self::TOKEN)
            ->getJson(
                '/api/admin/news?page=2&perPage=1'
                . '&sortBy=title&sortOrder=asc'
            )
            ->assertOk()
            ->assertJsonCount(1, 'news')
            ->assertJsonPath('news.0.id', 'noticia-1')
            ->assertJsonPath('pagination.page', 2)
            ->assertJsonPath('pagination.perPage', 1)
            ->assertJsonPath('pagination.total', 3)
            ->assertJsonPath('pagination.lastPage', 3)
            ->assertJsonPath('pagination.hasNextPage', true);
    }

    public function test_admin_news_rejects_invalid_filters(): void
    {
        $firestore = $this->mockUser('admin');

        $firestore->shouldNotReceive('collection')
            ->with('news');

        $this->withToken(self::TOKEN)
            ->getJson(
                '/api/admin/news?status=invalid_status&page=0&perPage=500'
            )
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'status',
                'page',
                'perPage',
            ]);
    }

    public function test_admin_can_consult_draft_detail(): void
    {
        $firestore = $this->mockUser('admin');

        $this->mockDetail(
            $firestore,
            $this->newsData('draft')
        );

        $this->withToken(self::TOKEN)
            ->getJson('/api/admin/news/noticia-prueba')
            ->assertOk()
            ->assertJsonPath('news.id', 'noticia-prueba')
            ->assertJsonPath('news.status', 'draft')
            ->assertJsonPath('news.publishedAt', null)
            ->assertJsonPath(
                'news.imageUrl',
                '/api/admin/news/noticia-prueba/images/cover'
            );
    }

    public function test_admin_can_consult_unpublished_detail(): void
    {
        $firestore = $this->mockUser('admin');

        $this->mockDetail(
            $firestore,
            $this->newsData('unpublished')
        );

        $this->withToken(self::TOKEN)
            ->getJson('/api/admin/news/noticia-prueba')
            ->assertOk()
            ->assertJsonPath('news.status', 'unpublished')
            ->assertJsonPath(
                'news.publishedAt',
                '2026-12-01T12:00:00+00:00'
            );
    }

    public function test_admin_can_consult_published_detail(): void
    {
        $firestore = $this->mockUser('admin');

        $this->mockDetail(
            $firestore,
            $this->newsData('published')
        );

        $this->withToken(self::TOKEN)
            ->getJson('/api/admin/news/noticia-prueba')
            ->assertOk()
            ->assertJsonPath('news.status', 'published');
    }

    public function test_admin_detail_returns_404_for_missing_news(): void
    {
        $firestore = $this->mockUser('admin');

        $this->mockDetail($firestore, null);

        $this->withToken(self::TOKEN)
            ->getJson('/api/admin/news/noticia-prueba')
            ->assertStatus(404);
    }

    public function test_admin_can_consult_draft_cover(): void
    {
        $this->assertCoverAccessible('draft');
    }

    public function test_admin_can_consult_unpublished_cover(): void
    {
        $this->assertCoverAccessible('unpublished');
    }

    public function test_admin_can_consult_published_cover(): void
    {
        $this->assertCoverAccessible('published');
    }

    public function test_admin_cover_returns_404_without_image(): void
    {
        $firestore = $this->mockUser('admin');

        $data = $this->newsData('draft');

        unset($data['imagePath'], $data['imageMimeType']);

        $this->mockDetail($firestore, $data);

        $storage = Mockery::mock(Storage::class);
        $storage->shouldNotReceive('getBucket');

        $this->app->instance(Storage::class, $storage);

        $this->withToken(self::TOKEN)
            ->getJson('/api/admin/news/noticia-prueba/images/cover')
            ->assertStatus(404);
    }

    public function test_admin_cannot_download_cover_from_another_news(): void
    {
        $firestore = $this->mockUser('admin');

        $data = $this->newsData('draft');

        $data['imagePath'] = 'news/otra-noticia/cover/imagen.png';

        $this->mockDetail($firestore, $data);

        $storage = Mockery::mock(Storage::class);
        $storage->shouldNotReceive('getBucket');

        $this->app->instance(Storage::class, $storage);

        $this->withToken(self::TOKEN)
            ->getJson('/api/admin/news/noticia-prueba/images/cover')
            ->assertStatus(404);
    }

    public function test_public_detail_still_hides_draft_news(): void
    {
        $firestore = Mockery::mock(FirestoreClient::class);

        $this->app->instance(FirestoreClient::class, $firestore);

        $this->mockDetail(
            $firestore,
            $this->newsData('draft')
        );

        $this->getJson('/api/news/noticia-prueba')
            ->assertStatus(404);
    }

    public function test_public_cover_still_hides_unpublished_news(): void
    {
        $firestore = Mockery::mock(FirestoreClient::class);

        $this->app->instance(FirestoreClient::class, $firestore);

        $this->mockDetail(
            $firestore,
            $this->newsData('unpublished')
        );

        $storage = Mockery::mock(Storage::class);
        $storage->shouldNotReceive('getBucket');

        $this->app->instance(Storage::class, $storage);

        $this->getJson('/api/news/noticia-prueba/images/cover')
            ->assertStatus(404);
    }

    private function assertCoverAccessible(string $status): void
    {
        $firestore = $this->mockUser('admin');

        $this->mockDetail(
            $firestore,
            $this->newsData($status)
        );

        $object = Mockery::mock(StorageObject::class);

        $object->shouldReceive('exists')
            ->once()
            ->andReturn(true);

        $object->shouldReceive('downloadAsString')
            ->once()
            ->andReturn('imagen-de-prueba');

        $bucket = Mockery::mock(Bucket::class);

        $bucket->shouldReceive('object')
            ->once()
            ->with('news/noticia-prueba/cover/imagen.png')
            ->andReturn($object);

        $storage = Mockery::mock(Storage::class);

        $storage->shouldReceive('getBucket')
            ->once()
            ->andReturn($bucket);

        $this->app->instance(Storage::class, $storage);

        $this->withToken(self::TOKEN)
            ->get('/api/admin/news/noticia-prueba/images/cover')
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertContent('imagen-de-prueba');
    }

    private function mockUser(
        string $role,
        int $requests = 1
    ): FirestoreClient {
        $uid = 'firebase-uid-prueba';

        $token = Mockery::mock(UnencryptedToken::class);

        $token->shouldReceive('claims')
            ->times($requests)
            ->andReturn(
                new DataSet(['sub' => $uid,
                'auth_time' => time() - 60,
            ], '')
            );

        $user = UserRecord::fromResponseData([
            'localId' => $uid,
            'email' => 'usuario@ejemplo.com',
            'emailVerified' => true,
            'disabled' => false,
            'createdAt' => '2026-12-01T12:00:00Z',
        ]);

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->times($requests)
            ->with(self::TOKEN, false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->times($requests)
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(Auth::class, $auth);

        $profile = Mockery::mock(DocumentSnapshot::class);

        $profile->shouldReceive('exists')
            ->times($requests)
            ->andReturn(true);

        $profile->shouldReceive('data')
            ->times($requests)
            ->andReturn([
                'name' => 'Usuario de prueba',
                'email' => 'usuario@ejemplo.com',
                'role' => $role,
                'status' => 'active',
                'authSubject' => $uid,
            ]);

        $document = Mockery::mock(DocumentReference::class);

        $document->shouldReceive('snapshot')
            ->times($requests)
            ->andReturn($profile);

        $users = Mockery::mock(CollectionReference::class);

        $users->shouldReceive('document')
            ->times($requests)
            ->with($uid)
            ->andReturn($document);

        $firestore = Mockery::mock(FirestoreClient::class);

        $firestore->shouldReceive('collection')
            ->times($requests)
            ->with('users')
            ->andReturn($users);

        $this->app->instance(
            FirestoreClient::class,
            $firestore
        );

        $this->app->instance(
            Storage::class,
            Mockery::mock(Storage::class)
        );

        return $firestore;
    }

    private function mockDirectory(
        FirestoreClient $firestore
    ): void {
        $rows = [
            [
                'id' => 'noticia-1',
                'title' => 'Festival musical',
                'status' => 'draft',
                'authorId' => 'autor-1',
            ],
            [
                'id' => 'noticia-2',
                'title' => 'Concierto de diciembre',
                'status' => 'published',
                'authorId' => 'autor-2',
            ],
            [
                'id' => 'noticia-3',
                'title' => 'Noticias de teatro',
                'status' => 'unpublished',
                'authorId' => 'autor-1',
            ],
        ];

        $snapshots = [];

        foreach ($rows as $row) {
            $snapshot = Mockery::mock(DocumentSnapshot::class);

            $snapshot->shouldReceive('exists')
                ->andReturn(true);

            $snapshot->shouldReceive('id')
                ->andReturn($row['id']);

            $snapshot->shouldReceive('data')
                ->andReturn(array_merge(
                    $this->newsData($row['status']),
                    [
                        'title' => $row['title'],
                        'authorId' => $row['authorId'],
                        'imagePath' => 'news/'
                            . $row['id']
                            . '/cover/imagen.png',
                    ]
                ));

            $snapshots[] = $snapshot;
        }

        $querySnapshot = Mockery::mock(QuerySnapshot::class);

        $querySnapshot->shouldReceive('getIterator')
            ->andReturn(new \ArrayIterator($snapshots));

        $collection = Mockery::mock(CollectionReference::class);

        $collection->shouldReceive('documents')
            ->once()
            ->andReturn($querySnapshot);

        $firestore->shouldReceive('collection')
            ->once()
            ->with('news')
            ->andReturn($collection);
    }

    private function mockDetail(
        FirestoreClient $firestore,
        ?array $data
    ): void {
        $snapshot = Mockery::mock(DocumentSnapshot::class);

        $snapshot->shouldReceive('exists')
            ->once()
            ->andReturn($data !== null);

        if ($data !== null) {
            $snapshot->shouldReceive('data')
                ->once()
                ->andReturn($data);
        } else {
            $snapshot->shouldNotReceive('data');
        }

        $document = Mockery::mock(DocumentReference::class);

        $document->shouldReceive('snapshot')
            ->once()
            ->andReturn($snapshot);

        $collection = Mockery::mock(CollectionReference::class);

        $collection->shouldReceive('document')
            ->once()
            ->with('noticia-prueba')
            ->andReturn($document);

        $firestore->shouldReceive('collection')
            ->once()
            ->with('news')
            ->andReturn($collection);
    }

    private function newsData(string $status): array
    {
        return [
            'title' => 'Noticia de prueba',
            'summary' => 'Resumen de prueba',
            'content' => 'Contenido de prueba de BluePass.',
            'authorId' => 'autor-1',
            'status' => $status,
            'imagePath' => 'news/noticia-prueba/cover/imagen.png',
            'imageMimeType' => 'image/png',
            'createdAt' => new DateTimeImmutable(
                '2026-12-01T10:00:00Z'
            ),
            'updatedAt' => new DateTimeImmutable(
                '2026-12-01T11:00:00Z'
            ),
            'publishedAt' => $status === 'draft'
                ? null
                : new DateTimeImmutable(
                    '2026-12-01T12:00:00Z'
                ),
        ];
    }
}