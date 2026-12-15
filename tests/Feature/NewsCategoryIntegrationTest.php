<?php

namespace Tests\Feature;

use Google\Cloud\Firestore\FirestoreClient;
use Kreait\Firebase\Auth\UserRecord;
use Kreait\Firebase\Contract\Auth;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\UnencryptedToken;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class NewsCategoryIntegrationTest extends TestCase
{
    private ?FirestoreClient $firestore = null;

    private array $cleanup = [];

    private string $prefix;

    private string $uid;

    private string $category;

    private string $secondCategory;

    protected function setUp(): void
    {
        parent::setUp();

        // Impedir cualquier escritura en Firebase real.
        $this->assertSame(
            'testing',
            app()->environment()
        );

        $this->assertSame(
            '127.0.0.1:8080',
            getenv('FIRESTORE_EMULATOR_HOST')
        );

        $this->assertSame(
            'demo-bluepass-hu04',
            getenv('GOOGLE_CLOUD_PROJECT')
        );

        $firestore = app(FirestoreClient::class);

        $this->assertSame(
            'projects/demo-bluepass-hu04/databases/(default)/documents/news',
            $firestore->collection('news')->name()
        );

        $this->firestore = $firestore;

        $this->prefix = 'news-cat-' . Str::random(16);

        $this->uid = $this->prefix . '-admin';

        $this->category = 'Cultura-' . $this->prefix;

        $this->secondCategory = 'Teatro-' . $this->prefix;

        $this->seedDocument('events', $this->prefix . '-event-1', [
            'category' => $this->category,
            'status' => 'published',
        ]);

        $this->seedDocument('events', $this->prefix . '-event-2', [
            'category' => $this->secondCategory,
            'status' => 'published',
        ]);

        $this->seedDocument('events', $this->prefix . '-event-3', [
            'category' => $this->category,
            'status' => 'draft',
        ]);
    }

    public function test_admin_can_query_existing_categories(): void
    {
        $this->authenticate('admin');

        $response = $this->withToken('token-prueba')
            ->getJson('/api/admin/news/categories')
            ->assertOk()
            ->assertJsonStructure([
                'message',
                'categories',
                'total',
            ]);

        $categories = $response->json('categories');

        $this->assertContains(
            $this->category,
            $categories
        );

        $this->assertContains(
            $this->secondCategory,
            $categories
        );

        $this->assertSame(
            1,
            count(array_keys(
                $categories,
                $this->category,
                true
            ))
        );

        $this->assertSame(
            count($categories),
            $response->json('total')
        );
    }

    public function test_category_endpoint_requires_authentication(): void
    {
        $auth = Mockery::mock(Auth::class);

        $auth->shouldNotReceive('verifyIdToken');

        $this->app->instance(Auth::class, $auth);

        $this->getJson('/api/admin/news/categories')
            ->assertStatus(401);
    }

    public function test_customer_cannot_query_categories(): void
    {
        $this->authenticate('customer');

        $this->withToken('token-prueba')
            ->getJson('/api/admin/news/categories')
            ->assertStatus(403);
    }

    public function test_seller_cannot_query_categories(): void
    {
        $this->authenticate('seller');

        $this->withToken('token-prueba')
            ->getJson('/api/admin/news/categories')
            ->assertStatus(403);
    }

    public function test_admin_can_create_news_with_existing_category(): void
    {
        $this->authenticate('admin');

        $id = $this->createNews([
            'category' => mb_strtoupper(
                $this->category,
                'UTF-8'
            ),
        ]);

        $stored = $this->readNews($id);

        $this->assertSame(
            $this->category,
            $stored['category']
        );

        $this->assertSame(
            'draft',
            $stored['status']
        );

        $this->assertSame(
            $this->uid,
            $stored['authorId']
        );

        $this->assertAudit($id, 'created');
    }

    public function test_admin_cannot_create_news_with_unknown_category(): void
    {
        $this->authenticate('admin');

        $this->withToken('token-prueba')
            ->postJson('/api/news', [
                'title' => $this->prefix . ' noticia',
                'content' => 'Contenido de prueba de BluePass.',
                'category' => $this->prefix . '-unknown',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['category']);
    }

    public function test_admin_can_create_news_without_category(): void
    {
        $this->authenticate('admin');

        $id = $this->createNews();

        $stored = $this->readNews($id);

        $this->assertNull(
            $stored['category'] ?? null
        );

        $this->withToken('token-prueba')
            ->getJson('/api/admin/news/' . $id)
            ->assertOk()
            ->assertJsonPath('news.category', null);
    }

    public function test_admin_can_update_and_persist_category(): void
    {
        $this->authenticate('admin');

        $id = $this->createNews([
            'category' => $this->category,
        ]);

        $this->withToken('token-prueba')
            ->patchJson('/api/news/' . $id, [
                'category' => $this->secondCategory,
            ])
            ->assertOk()
            ->assertJsonPath(
                'news.category',
                $this->secondCategory
            );

        $stored = $this->readNews($id);

        $this->assertSame(
            $this->secondCategory,
            $stored['category']
        );

        $this->assertSame(
            $this->uid,
            $stored['authorId']
        );

        $this->assertSame(
            'draft',
            $stored['status']
        );

        $this->assertAudit($id, 'updated');
    }

    public function test_invalid_category_update_preserves_previous_value(): void
    {
        $this->authenticate('admin');

        $id = $this->createNews([
            'category' => $this->category,
        ]);

        $this->withToken('token-prueba')
            ->patchJson('/api/news/' . $id, [
                'category' => $this->prefix . '-unknown',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['category']);

        $this->assertSame(
            $this->category,
            $this->readNews($id)['category']
        );
    }

    public function test_updating_title_preserves_category(): void
    {
        $this->authenticate('admin');

        $id = $this->createNews([
            'category' => $this->category,
        ]);

        $this->withToken('token-prueba')
            ->patchJson('/api/news/' . $id, [
                'title' => 'Titulo actualizado de prueba',
            ])
            ->assertOk()
            ->assertJsonPath(
                'news.category',
                $this->category
            );

        $this->assertSame(
            $this->category,
            $this->readNews($id)['category']
        );
    }

    public function test_admin_can_clear_category(): void
    {
        $this->authenticate('admin');

        $id = $this->createNews([
            'category' => $this->category,
        ]);

        $this->withToken('token-prueba')
            ->patchJson('/api/news/' . $id, [
                'category' => null,
            ])
            ->assertOk()
            ->assertJsonPath('news.category', null);

        $this->assertNull(
            $this->readNews($id)['category'] ?? null
        );

        $this->assertAudit($id, 'updated');
    }

    public function test_admin_directory_filters_category_before_pagination(): void
    {
        $this->authenticate('admin');

        $first = $this->createNews([
            'category' => $this->category,
        ]);

        $second = $this->createNews([
            'category' => $this->category,
        ]);

        $this->createNews([
            'category' => $this->secondCategory,
        ]);

        $this->createNews();

        $query = http_build_query([
            'category' => mb_strtoupper(
                $this->category,
                'UTF-8'
            ),
            'authorId' => $this->uid,
            'page' => 1,
            'perPage' => 1,
        ]);

        $response = $this->withToken('token-prueba')
            ->getJson('/api/admin/news?' . $query)
            ->assertOk()
            ->assertJsonCount(1, 'news')
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('pagination.lastPage', 2)
            ->assertJsonPath(
                'pagination.hasNextPage',
                true
            )
            ->assertJsonPath(
                'news.0.category',
                $this->category
            );

        $this->assertContains(
            $response->json('news.0.id'),
            [$first, $second]
        );
    }

    public function test_admin_can_query_category_in_all_news_states(): void
    {
        $this->authenticate('admin');

        $id = $this->createNews([
            'category' => $this->category,
        ]);

        $this->withToken('token-prueba')
            ->getJson('/api/admin/news/' . $id)
            ->assertOk()
            ->assertJsonPath('news.status', 'draft')
            ->assertJsonPath(
                'news.category',
                $this->category
            );

        $this->withToken('token-prueba')
            ->patchJson('/api/news/' . $id . '/status', [
                'status' => 'published',
            ])
            ->assertOk();

        $this->withToken('token-prueba')
            ->getJson('/api/admin/news/' . $id)
            ->assertOk()
            ->assertJsonPath('news.status', 'published')
            ->assertJsonPath(
                'news.category',
                $this->category
            );

        $this->withToken('token-prueba')
            ->patchJson('/api/news/' . $id . '/status', [
                'status' => 'unpublished',
            ])
            ->assertOk();

        $this->withToken('token-prueba')
            ->getJson('/api/admin/news/' . $id)
            ->assertOk()
            ->assertJsonPath('news.status', 'unpublished')
            ->assertJsonPath(
                'news.category',
                $this->category
            );
    }

    public function test_public_detail_returns_category_only_when_published(): void
    {
        $this->authenticate('admin');

        $id = $this->createNews([
            'category' => $this->category,
        ]);

        $this->getJson('/api/news/' . $id)
            ->assertStatus(404);

        $this->withToken('token-prueba')
            ->patchJson('/api/news/' . $id . '/status', [
                'status' => 'published',
            ])
            ->assertOk();

        $this->getJson('/api/news/' . $id)
            ->assertOk()
            ->assertJsonPath(
                'news.category',
                $this->category
            );

        $this->withToken('token-prueba')
            ->patchJson('/api/news/' . $id . '/status', [
                'status' => 'unpublished',
            ])
            ->assertOk();

        $this->getJson('/api/news/' . $id)
            ->assertStatus(404);
    }

    public function test_legacy_news_without_category_remains_accessible(): void
    {
        $this->authenticate('admin');

        $id = $this->prefix . '-legacy';

        $this->seedDocument('news', $id, [
            'title' => 'Noticia anterior de prueba',
            'content' => 'Contenido anterior de BluePass.',
            'summary' => null,
            'authorId' => $this->uid,
            'status' => 'published',
        ]);

        $this->withToken('token-prueba')
            ->getJson('/api/admin/news/' . $id)
            ->assertOk()
            ->assertJsonPath('news.category', null);

        $this->getJson('/api/news/' . $id)
            ->assertOk()
            ->assertJsonPath('news.category', null);

        $this->withToken('token-prueba')
            ->patchJson('/api/news/' . $id, [
                'category' => $this->category,
            ])
            ->assertOk()
            ->assertJsonPath(
                'news.category',
                $this->category
            );
    }

    public function test_customer_cannot_create_news_with_category(): void
    {
        $this->authenticate('customer');

        $this->withToken('token-prueba')
            ->postJson('/api/news', [
                'title' => 'Noticia no autorizada',
                'content' => 'Contenido no autorizado.',
                'category' => $this->category,
            ])
            ->assertStatus(403);
    }

    public function test_seller_cannot_update_news_category(): void
    {
        $id = $this->prefix . '-protected';

        $this->seedDocument('news', $id, [
            'title' => 'Noticia protegida',
            'content' => 'Contenido protegido de prueba.',
            'authorId' => $this->uid,
            'status' => 'draft',
            'category' => $this->category,
        ]);

        $this->authenticate('seller');

        $this->withToken('token-prueba')
            ->patchJson('/api/news/' . $id, [
                'category' => $this->secondCategory,
            ])
            ->assertStatus(403);

        $this->assertSame(
            $this->category,
            $this->readNews($id)['category']
        );
    }

    private function authenticate(string $role): void
    {
        $this->seedDocument('users', $this->uid, [
            'name' => 'Usuario de prueba',
            'email' => $this->uid . '@example.com',
            'role' => $role,
            'status' => 'active',
            'authSubject' => $this->uid,
        ]);

        $token = Mockery::mock(UnencryptedToken::class);

        $token->shouldReceive('claims')
            ->andReturn(new DataSet([
                'sub' => $this->uid,
                'auth_time' => time() - 60,
            ], ''));

        $user = UserRecord::fromResponseData([
            'localId' => $this->uid,
            'email' => $this->uid . '@example.com',
            'emailVerified' => true,
            'disabled' => false,
            'createdAt' => '2026-12-01T12:00:00Z',
        ]);

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->with('token-prueba', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($this->uid)
            ->andReturn($user);

        $this->app->instance(Auth::class, $auth);
    }

    private function createNews(array $extra = []): string
    {
        $response = $this->withToken('token-prueba')
            ->postJson('/api/news', array_merge([
                'title' => $this->prefix . ' noticia',
                'summary' => 'Resumen de prueba.',
                'content' => 'Contenido de prueba de BluePass.',
            ], $extra));

        $id = $response->json('news.id');

        if (is_string($id) && $id !== '') {
            $this->cleanup['news/' . $id] = [
                'news',
                $id,
            ];
        }

        $response->assertStatus(201);

        $this->assertIsString($id);

        $response->assertJsonPath(
            'news.category',
            isset($extra['category'])
                ? $this->readNews($id)['category']
                : null
        );

        return $id;
    }

    private function readNews(string $id): array
    {
        $snapshot = $this->firestore
            ->collection('news')
            ->document($id)
            ->snapshot();

        $this->assertTrue($snapshot->exists());

        return $snapshot->data();
    }

    private function seedDocument(
        string $collection,
        string $id,
        array $data
    ): void {
        $this->cleanup[$collection . '/' . $id] = [
            $collection,
            $id,
        ];

        $this->firestore
            ->collection($collection)
            ->document($id)
            ->set($data);
    }

    private function assertAudit(
        string $newsId,
        string $action
    ): void {
        $documents = $this->firestore
            ->collection('audit_logs')
            ->where('resourceId', '=', $newsId)
            ->documents();

        $found = false;

        foreach ($documents as $document) {
            $data = $document->data();

            if (
                ($data['action'] ?? null) === $action &&
                ($data['resourceType'] ?? null) === 'news' &&
                ($data['actorId'] ?? null) === $this->uid &&
                ($data['actorRole'] ?? null) === 'admin' &&
                in_array(
                    'category',
                    $data['changedFields'] ?? [],
                    true
                ) &&
                isset($data['createdAt'])
            ) {
                $found = true;
            }
        }

        $this->assertTrue(
            $found,
            'No se encontro la auditoria de category.'
        );
    }

    protected function tearDown(): void
    {
        try {
            if ($this->firestore !== null) {
                // Eliminar exclusivamente auditorias de esta prueba.
                if (isset($this->uid)) {
                    $audits = $this->firestore
                        ->collection('audit_logs')
                        ->where('actorId', '=', $this->uid)
                        ->documents();

                    foreach ($audits as $audit) {
                        $audit->reference()->delete();
                    }
                }

                // Eliminar exclusivamente documentos de esta prueba.
                foreach ($this->cleanup as [$collection, $id]) {
                    $this->firestore
                        ->collection($collection)
                        ->document($id)
                        ->delete();
                }
            }
        } finally {
            parent::tearDown();
        }
    }
}
