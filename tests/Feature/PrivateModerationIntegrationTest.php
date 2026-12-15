<?php

namespace Tests\Feature;

use App\Services\AuditLogger;
use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Kreait\Firebase\Auth\UserRecord;
use Kreait\Firebase\Contract\Auth;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\UnencryptedToken;
use Mockery;
use Tests\TestCase;

class PrivateModerationIntegrationTest extends TestCase
{
    private ?FirestoreClient $firestore = null;

    private array $documents = [];

    private array $resources = [];

    private string $prefix;

    private string $adminId;

    private string $sellerId;

    private string $otherSellerId;

    protected function setUp(): void
    {
        parent::setUp();

        // Impedir cualquier escritura en Firebase real.
        $this->assertSame('testing', app()->environment());

        $this->assertSame(
            '127.0.0.1:8080',
            getenv('FIRESTORE_EMULATOR_HOST')
        );

        $this->assertSame(
            'demo-bluepass-hu04',
            getenv('GOOGLE_CLOUD_PROJECT')
        );

        $db = app(FirestoreClient::class);

        $this->assertSame(
            'projects/demo-bluepass-hu04/databases/(default)/documents/events',
            $db->collection('events')->name()
        );

        $this->firestore = $db;

        $this->prefix = 'hu17-moderation-' .
            bin2hex(random_bytes(8));

        $this->app->instance(
            Auth::class,
            Mockery::mock(Auth::class)
        );

        $this->adminId = $this->createUser('admin');

        $this->sellerId = $this->createUser('seller');

        $this->otherSellerId = $this->createUser('seller');
    }

    private function seedDocument(
        string $collection,
        string $id,
        array $data
    ): void {
        $reference = $this->firestore
            ->collection($collection)
            ->document($id);

        $this->documents[] = $reference;

        $reference->create($data);
    }

    private function createUser(
        string $role,
        string $status = 'active'
    ): string {
        $id = $this->prefix . '-user-' .
            bin2hex(random_bytes(5));

        $this->seedDocument('users', $id, [
            'name' => 'Usuario HU17',
            'email' => $id . '@example.com',
            'authSubject' => $id,
            'role' => $role,
            'status' => $status,
        ]);

        return $id;
    }

    private function createEvent(
        string $status = 'draft',
        ?string $sellerId = null,
        array $extra = []
    ): string {
        $id = $this->prefix . '-event-' .
            bin2hex(random_bytes(5));

        $now = new DateTimeImmutable();

        $this->resources[$id] = 'events';

        $this->seedDocument('events', $id, array_merge([
            'sellerId' => $sellerId ?? $this->sellerId,
            'name' => 'Evento ' . $this->prefix,
            'description' => 'Evento de moderación HU17.',
            'category' => 'Música',
            'venue' => 'Auditorio de prueba',
            'timezone' => 'America/Mexico_City',
            'status' => $status,
            'visibility' => 'public',
            'isPrivate' => false,
            'imageUrl' => 'https://example.com/event-cover.png',
            'date' => new Timestamp(
                $now->modify('+10 days')
            ),
            'endAt' => new Timestamp(
                $now->modify('+10 days +4 hours')
            ),
            'createdAt' => new Timestamp($now),
            'updatedAt' => new Timestamp($now),
        ], $extra));

        return $id;
    }

    private function createPublicationTicketType(
        string $eventId,
        array $extra = []
    ): void {
        $reference = $this->firestore
            ->collection('events')
            ->document($eventId)
            ->collection('ticketTypes')
            ->document('publication-general');

        $this->documents[] = $reference;

        $reference->create(array_merge([
            'name' => 'General',
            'description' => 'Entrada general.',
            'status' => 'active',
            'capacity' => 100,
            'sold' => 0,
            'reserved' => 0,
            'price' => 50000,
            'currency' => 'MXN',
        ], $extra));
    }

    private function createNews(
        string $status = 'draft'
    ): string {
        $id = $this->prefix . '-news-' .
            bin2hex(random_bytes(5));

        $now = new Timestamp(new DateTimeImmutable());

        $this->resources[$id] = 'news';

        $this->seedDocument('news', $id, [
            'authorId' => $this->adminId,
            'title' => 'Noticia ' . $this->prefix,
            'content' => 'Contenido de prueba HU17.',
            'summary' => 'Resumen de prueba.',
            'category' => 'Música',
            'status' => $status,
            'imageUrl' => null,
            'imagePath' => null,
            'imageMimeType' => null,
            'createdAt' => $now,
            'updatedAt' => $now,
            'publishedAt' => $status === 'draft'
                ? null
                : $now,
        ]);

        return $id;
    }

    private function authenticate(string $uid): void
    {
        $token = Mockery::mock(
            UnencryptedToken::class
        );

        $token->shouldReceive('claims')
            ->andReturn(new DataSet([
                'sub' => $uid,
                'auth_time' => time() - 60,
            ], ''));

        $user = UserRecord::fromResponseData([
            'localId' => $uid,
            'email' => $uid . '@example.com',
            'emailVerified' => true,
            'disabled' => false,
            'createdAt' => '2026-12-01T12:00:00Z',
        ]);

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->with('hu17-moderation-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(Auth::class, $auth);

        $this->withToken('hu17-moderation-token');
    }

    private function read(
        string $collection,
        string $id
    ): array {
        $snapshot = $this->firestore
            ->collection($collection)
            ->document($id)
            ->snapshot();

        $this->assertTrue($snapshot->exists());

        return $snapshot->data();
    }

    private function readAudits(string $id): array
    {
        $audits = [];

        foreach (
            $this->firestore
                ->collection('audit_logs')
                ->where('resourceId', '=', $id)
                ->documents() as $document
        ) {
            $audits[] = $document->data();
        }

        return $audits;
    }

    private function assertAudit(
        string $id,
        string $resource,
        string $action,
        string $actorId,
        string $actorRole = 'admin'
    ): void {
        $matching = array_values(array_filter(
            $this->readAudits($id),
            fn ($audit) =>
                ($audit['action'] ?? null) === $action &&
                ($audit['resourceType'] ?? null) === $resource
        ));

        $this->assertCount(1, $matching);

        $audit = $matching[0];

        $this->assertSame(
            $id,
            $audit['resourceId']
        );

        $this->assertSame(
            $actorId,
            $audit['actorId']
        );

        $this->assertSame(
            $actorRole,
            $audit['actorRole']
        );

        $this->assertSame(
            ['status'],
            $audit['changedFields']
        );

        $this->assertSame(
            'success',
            $audit['result']
        );

        $this->assertSame(
            1,
            $audit['schemaVersion']
        );

        $this->assertInstanceOf(
            Timestamp::class,
            $audit['createdAt']
        );
    }

    // ACTIVIDAD 2: MODERACIÓN DE EVENTOS.

    public function test_admin_can_publish_another_sellers_event(): void
    {
        $id = $this->createEvent(
            'draft',
            $this->otherSellerId
        );

        $this->createPublicationTicketType($id);

        $this->authenticate($this->adminId);

        $this->patchJson(
            '/api/events/' . $id . '/status',
            ['status' => 'published']
        )
            ->assertOk()
            ->assertJsonPath(
                'event.status',
                'published'
            );

        $stored = $this->read('events', $id);

        $this->assertSame(
            'published',
            $stored['status']
        );

        $this->assertSame(
            $this->otherSellerId,
            $stored['sellerId']
        );

        $this->assertAudit(
            $id,
            'events',
            'published',
            $this->adminId
        );

        $this->getJson('/api/events/' . $id)
            ->assertOk();
    }

    public function test_admin_can_unpublish_another_sellers_event(): void
    {
        $id = $this->createEvent(
            'published',
            $this->otherSellerId
        );

        $this->authenticate($this->adminId);

        $this->patchJson(
            '/api/events/' . $id . '/status',
            ['status' => 'unpublished']
        )->assertOk();

        $stored = $this->read('events', $id);

        $this->assertSame(
            'unpublished',
            $stored['status']
        );

        $this->assertSame(
            $this->otherSellerId,
            $stored['sellerId']
        );

        $this->assertAudit(
            $id,
            'events',
            'unpublished',
            $this->adminId
        );

        $this->getJson('/api/events/' . $id)
            ->assertStatus(404);

        $this->getJson('/api/admin/events/' . $id)
            ->assertOk()
            ->assertJsonPath(
                'event.status',
                'unpublished'
            );
    }

    public function test_admin_can_republish_event(): void
    {
        $id = $this->createEvent('unpublished');

        $this->createPublicationTicketType($id);

        $this->authenticate($this->adminId);

        $this->patchJson(
            '/api/events/' . $id . '/status',
            ['status' => 'published']
        )->assertOk();

        $this->assertSame(
            'published',
            $this->read('events', $id)['status']
        );

        $this->assertAudit(
            $id,
            'events',
            'published',
            $this->adminId
        );
    }

    public function test_cancelled_event_cannot_be_republished(): void
    {
        $id = $this->createEvent('cancelled');

        $this->authenticate($this->adminId);

        $this->patchJson(
            '/api/events/' . $id . '/status',
            ['status' => 'published']
        )->assertStatus(422);

        $this->assertSame(
            'cancelled',
            $this->read('events', $id)['status']
        );

        $this->assertCount(
            0,
            $this->readAudits($id)
        );
    }

    public function test_invalid_transition_preserves_event(): void
    {
        $id = $this->createEvent('draft');

        $this->authenticate($this->adminId);

        $this->patchJson(
            '/api/events/' . $id . '/status',
            ['status' => 'unpublished']
        )->assertStatus(422);

        $this->assertSame(
            'draft',
            $this->read('events', $id)['status']
        );

        $this->assertCount(
            0,
            $this->readAudits($id)
        );
    }

    public function test_repeated_status_does_not_create_audit(): void
    {
        $id = $this->createEvent('published');

        $this->authenticate($this->adminId);

        $this->patchJson(
            '/api/events/' . $id . '/status',
            ['status' => 'published']
        )->assertStatus(409);

        $this->assertCount(
            0,
            $this->readAudits($id)
        );
    }

    public function test_seller_cannot_moderate_another_sellers_event(): void
    {
        $id = $this->createEvent(
            'published',
            $this->otherSellerId
        );

        $this->authenticate($this->sellerId);

        $this->patchJson(
            '/api/events/' . $id . '/status',
            ['status' => 'unpublished']
        )->assertStatus(403);

        $this->assertSame(
            'published',
            $this->read('events', $id)['status']
        );

        $this->assertCount(
            0,
            $this->readAudits($id)
        );
    }

    public function test_seller_can_publish_own_event(): void
    {
        $id = $this->createEvent('draft');

        $this->createPublicationTicketType($id);

        $this->authenticate($this->sellerId);

        $this->patchJson(
            '/api/events/' . $id . '/status',
            ['status' => 'published']
        )->assertOk();

        $this->assertAudit(
            $id,
            'events',
            'published',
            $this->sellerId,
            'seller'
        );
    }

    public function test_customer_cannot_moderate_event(): void
    {
        $id = $this->createEvent('published');

        $this->authenticate(
            $this->createUser('customer')
        );

        $this->patchJson(
            '/api/events/' . $id . '/status',
            ['status' => 'unpublished']
        )->assertStatus(403);

        $this->assertSame(
            'published',
            $this->read('events', $id)['status']
        );

        $this->assertCount(
            0,
            $this->readAudits($id)
        );
    }

    public function test_staff_cannot_moderate_event(): void
    {
        $id = $this->createEvent('published');

        $this->authenticate(
            $this->createUser('staff')
        );

        $this->patchJson(
            '/api/events/' . $id . '/status',
            ['status' => 'unpublished']
        )->assertStatus(403);

        $this->assertSame(
            'published',
            $this->read('events', $id)['status']
        );

        $this->assertCount(
            0,
            $this->readAudits($id)
        );
    }

    public function test_suspended_admin_cannot_moderate_event(): void
    {
        $id = $this->createEvent('published');

        $this->authenticate(
            $this->createUser(
                'admin',
                'suspended'
            )
        );

        $this->patchJson(
            '/api/events/' . $id . '/status',
            ['status' => 'unpublished']
        )->assertStatus(403);

        $this->assertSame(
            'published',
            $this->read('events', $id)['status']
        );

        $this->assertCount(
            0,
            $this->readAudits($id)
        );
    }

    public function test_failed_audit_prevents_event_status_change(): void
    {
        $id = $this->createEvent('published');

        $this->authenticate($this->adminId);

        $logger = Mockery::mock(AuditLogger::class);

        $logger->shouldReceive('prepare')
            ->once()
            ->andReturn(null);

        $this->app->instance(
            AuditLogger::class,
            $logger
        );

        $this->patchJson(
            '/api/events/' . $id . '/status',
            ['status' => 'unpublished']
        )->assertStatus(500);

        $this->assertSame(
            'published',
            $this->read('events', $id)['status']
        );

        $this->assertCount(
            0,
            $this->readAudits($id)
        );
    }

    // ACTIVIDAD 3: NOTICIAS PRIVADAS.

    public function test_admin_can_list_and_consult_draft_news(): void
    {
        $id = $this->createNews('draft');

        $this->authenticate($this->adminId);

        $query = http_build_query([
            'authorId' => $this->adminId,
            'status' => 'draft',
        ]);

        $this->getJson('/api/admin/news?' . $query)
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('news.0.id', $id)
            ->assertJsonPath('news.0.status', 'draft');

        $this->getJson('/api/admin/news/' . $id)
            ->assertOk()
            ->assertJsonPath('news.status', 'draft');

        $this->getJson('/api/news/' . $id)
            ->assertStatus(404);
    }

    public function test_admin_can_list_unpublished_news(): void
    {
        $id = $this->createNews('unpublished');

        $this->createNews('draft');

        $this->createNews('published');

        $this->authenticate($this->adminId);

        $query = http_build_query([
            'authorId' => $this->adminId,
            'status' => 'unpublished',
        ]);

        $this->getJson('/api/admin/news?' . $query)
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('news.0.id', $id)
            ->assertJsonPath(
                'news.0.status',
                'unpublished'
            );

        $this->getJson('/api/admin/news/' . $id)
            ->assertOk()
            ->assertJsonPath(
                'news.status',
                'unpublished'
            );

        $this->getJson('/api/news/' . $id)
            ->assertStatus(404);
    }

    public function test_admin_can_unpublish_news_and_preserve_content(): void
    {
        $id = $this->createNews('published');

        $before = $this->read('news', $id);

        $this->authenticate($this->adminId);

        $this->patchJson(
            '/api/news/' . $id . '/status',
            ['status' => 'unpublished']
        )->assertOk();

        $after = $this->read('news', $id);

        $this->assertSame(
            'unpublished',
            $after['status']
        );

        foreach ([
            'title',
            'content',
            'category',
            'authorId',
        ] as $field) {
            $this->assertSame(
                $before[$field],
                $after[$field]
            );
        }

        $this->assertEquals(
            $before['publishedAt'],
            $after['publishedAt']
        );

        $this->assertAudit(
            $id,
            'news',
            'unpublished',
            $this->adminId
        );

        $this->getJson('/api/news/' . $id)
            ->assertStatus(404);

        $this->getJson('/api/admin/news/' . $id)
            ->assertOk()
            ->assertJsonPath(
                'news.status',
                'unpublished'
            );
    }

    public function test_republishing_news_preserves_original_date(): void
    {
        $id = $this->createNews('unpublished');

        $before = $this->read('news', $id);

        $this->authenticate($this->adminId);

        $this->patchJson(
            '/api/news/' . $id . '/status',
            ['status' => 'published']
        )->assertOk();

        $after = $this->read('news', $id);

        $this->assertSame(
            'published',
            $after['status']
        );

        $this->assertEquals(
            $before['publishedAt'],
            $after['publishedAt']
        );

        $this->assertAudit(
            $id,
            'news',
            'published',
            $this->adminId
        );

        $this->getJson('/api/news/' . $id)
            ->assertOk();
    }

    public function test_public_news_list_excludes_private_states(): void
    {
        $draft = $this->createNews('draft');

        $unpublished = $this->createNews('unpublished');

        $published = $this->createNews('published');

        $response = $this->getJson('/api/news')
            ->assertOk();

        $ids = array_column(
            $response->json('news'),
            'id'
        );

        $this->assertNotContains($draft, $ids);

        $this->assertNotContains($unpublished, $ids);

        foreach ($response->json('news') as $news) {
            $this->assertSame(
                'published',
                $news['status']
            );
        }

        $this->getJson('/api/news/' . $published)
            ->assertOk();

        $this->getJson('/api/news/' . $draft)
            ->assertStatus(404);

        $this->getJson('/api/news/' . $unpublished)
            ->assertStatus(404);
    }

    public function test_seller_cannot_access_or_unpublish_private_news(): void
    {
        $id = $this->createNews('published');

        $this->authenticate($this->sellerId);

        $this->getJson('/api/admin/news')
            ->assertStatus(403);

        $this->getJson('/api/admin/news/' . $id)
            ->assertStatus(403);

        $this->patchJson(
            '/api/news/' . $id . '/status',
            ['status' => 'unpublished']
        )->assertStatus(403);

        $this->assertSame(
            'published',
            $this->read('news', $id)['status']
        );

        $this->assertCount(
            0,
            $this->readAudits($id)
        );
    }

    public function test_customer_cannot_access_private_news(): void
    {
        $id = $this->createNews('unpublished');

        $this->authenticate(
            $this->createUser('customer')
        );

        $this->getJson('/api/admin/news')
            ->assertStatus(403);

        $this->getJson('/api/admin/news/' . $id)
            ->assertStatus(403);

        $this->getJson('/api/news/' . $id)
            ->assertStatus(404);
    }

    public function test_guest_cannot_access_private_news(): void
    {
        $id = $this->createNews('draft');

        $this->getJson('/api/admin/news')
            ->assertStatus(401);

        $this->getJson('/api/admin/news/' . $id)
            ->assertStatus(401);

        $this->getJson('/api/news/' . $id)
            ->assertStatus(404);
    }

    public function test_failed_audit_prevents_news_status_change(): void
    {
        $id = $this->createNews('published');

        $this->authenticate($this->adminId);

        $logger = Mockery::mock(AuditLogger::class);

        $logger->shouldReceive('prepare')
            ->once()
            ->andReturn(null);

        $this->app->instance(
            AuditLogger::class,
            $logger
        );

        $this->patchJson(
            '/api/news/' . $id . '/status',
            ['status' => 'unpublished']
        )->assertStatus(500);

        $this->assertSame(
            'published',
            $this->read('news', $id)['status']
        );

        $this->assertCount(
            0,
            $this->readAudits($id)
        );
    }

    public function test_admin_can_archive_published_news(): void
    {
        $id = $this->createNews('published');

        $before = $this->read('news', $id);

        $this->authenticate($this->adminId);

        $this->patchJson(
            '/api/news/' . $id . '/status',
            ['status' => 'archived']
        )
            ->assertOk()
            ->assertJsonPath('news.status', 'archived');

        $after = $this->read('news', $id);

        $this->assertSame('archived', $after['status']);

        foreach ([
            'title',
            'content',
            'summary',
            'category',
            'authorId',
            'imagePath',
            'imageMimeType',
            'imageUrl',
        ] as $field) {
            $this->assertSame(
                $before[$field],
                $after[$field]
            );
        }

        $this->assertEquals(
            $before['publishedAt'],
            $after['publishedAt']
        );

        $this->assertAudit(
            $id,
            'news',
            'archived',
            $this->adminId
        );
    }

    public function test_admin_can_filter_archived_news(): void
    {
        $id = $this->createNews('archived');

        $this->createNews('draft');
        $this->createNews('unpublished');
        $this->createNews('published');

        $this->authenticate($this->adminId);

        $query = http_build_query([
            'authorId' => $this->adminId,
            'status' => 'archived',
        ]);

        $this->getJson('/api/admin/news?' . $query)
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('news.0.id', $id)
            ->assertJsonPath('news.0.status', 'archived')
            ->assertJsonStructure([
                'summary' => ['archived'],
            ]);

        $this->getJson('/api/admin/news/' . $id)
            ->assertOk()
            ->assertJsonPath('news.status', 'archived');
    }

    public function test_archived_news_is_excluded_from_public_queries(): void
    {
        $id = $this->createNews('archived');

        $this->getJson('/api/news/' . $id)
            ->assertStatus(404);

        $this->getJson('/api/news/' . $id . '/images/cover')
            ->assertStatus(404);

        $response = $this->getJson('/api/news')
            ->assertOk();

        $this->assertNotContains(
            $id,
            array_column($response->json('news'), 'id')
        );
    }

    public function test_admin_can_republish_archived_news(): void
    {
        $id = $this->createNews('archived');

        $before = $this->read('news', $id);

        $this->authenticate($this->adminId);

        $this->patchJson(
            '/api/news/' . $id . '/status',
            ['status' => 'published']
        )->assertOk();

        $after = $this->read('news', $id);

        $this->assertSame(
            'published',
            $after['status']
        );

        $this->assertEquals(
            $before['publishedAt'],
            $after['publishedAt']
        );

        $this->assertAudit(
            $id,
            'news',
            'published',
            $this->adminId
        );

        $this->getJson('/api/news/' . $id)
            ->assertOk();
    }

    public function test_admin_can_archive_legacy_unpublished_news(): void
    {
        $id = $this->createNews('unpublished');

        $this->authenticate($this->adminId);

        $this->patchJson(
            '/api/news/' . $id . '/status',
            ['status' => 'archived']
        )->assertOk();

        $this->assertSame(
            'archived',
            $this->read('news', $id)['status']
        );

        $this->assertAudit(
            $id,
            'news',
            'archived',
            $this->adminId
        );
    }

    public function test_draft_cannot_be_archived_directly(): void
    {
        $id = $this->createNews('draft');

        $this->authenticate($this->adminId);

        $this->patchJson(
            '/api/news/' . $id . '/status',
            ['status' => 'archived']
        )->assertStatus(422);

        $this->assertSame(
            'draft',
            $this->read('news', $id)['status']
        );

        $this->assertCount(
            0,
            $this->readAudits($id)
        );
    }

    public function test_seller_cannot_archive_news(): void
    {
        $id = $this->createNews('published');

        $this->authenticate($this->sellerId);

        $this->patchJson(
            '/api/news/' . $id . '/status',
            ['status' => 'archived']
        )->assertStatus(403);

        $this->assertSame(
            'published',
            $this->read('news', $id)['status']
        );

        $this->assertCount(
            0,
            $this->readAudits($id)
        );
    }

    public function test_repeated_archive_does_not_create_audit(): void
    {
        $id = $this->createNews('archived');

        $this->authenticate($this->adminId);

        $this->patchJson(
            '/api/news/' . $id . '/status',
            ['status' => 'archived']
        )->assertStatus(409);

        $this->assertCount(
            0,
            $this->readAudits($id)
        );
    }

    public function test_archive_audit_requires_admin_and_news(): void
    {
        $logger = new AuditLogger();

        $this->assertNull($logger->prepare(
            'archived',
            'news',
            'news-test',
            $this->sellerId,
            'seller',
            ['status']
        ));

        $this->assertNull($logger->prepare(
            'archived',
            'events',
            'event-test',
            $this->adminId,
            'admin',
            ['status']
        ));

        $this->assertNull($logger->prepare(
            'archived',
            'news',
            'news-test',
            $this->adminId,
            'admin',
            ['title']
        ));

        $this->assertIsArray($logger->prepare(
            'archived',
            'news',
            'news-test',
            $this->adminId,
            'admin',
            ['status']
        ));
    }

    public function test_failed_archive_audit_preserves_news(): void
    {
        $id = $this->createNews('published');

        $this->authenticate($this->adminId);

        $logger = Mockery::mock(AuditLogger::class);

        $logger->shouldReceive('prepare')
            ->once()
            ->andReturn(null);

        $this->app->instance(
            AuditLogger::class,
            $logger
        );

        $this->patchJson(
            '/api/news/' . $id . '/status',
            ['status' => 'archived']
        )->assertStatus(500);

        $this->assertSame(
            'published',
            $this->read('news', $id)['status']
        );

        $this->assertCount(
            0,
            $this->readAudits($id)
        );
    }

    public function test_admin_can_download_archived_news_cover(): void
    {
        $id = $this->createNews('published');

        $path = 'news/' . $id . '/cover/test-cover.png';

        $this->firestore
            ->collection('news')
            ->document($id)
            ->update([
                [
                    'path' => 'imagePath',
                    'value' => $path,
                ],
                [
                    'path' => 'imageMimeType',
                    'value' => 'image/png',
                ],
                [
                    'path' => 'imageUrl',
                    'value' => '/api/news/' . $id . '/images/cover',
                ],
            ]);

        $contents = 'archived-cover-test-content';

        $object = Mockery::mock(
            \Google\Cloud\Storage\StorageObject::class
        );

        $object->shouldReceive('exists')
            ->once()
            ->andReturn(true);

        $object->shouldReceive('downloadAsString')
            ->once()
            ->andReturn($contents);

        $bucket = Mockery::mock(
            \Google\Cloud\Storage\Bucket::class
        );

        $bucket->shouldReceive('object')
            ->once()
            ->with($path)
            ->andReturn($object);

        $storage = Mockery::mock(
            \Kreait\Firebase\Contract\Storage::class
        );

        $storage->shouldReceive('getBucket')
            ->once()
            ->andReturn($bucket);

        $this->app->instance(
            \Kreait\Firebase\Contract\Storage::class,
            $storage
        );

        $this->authenticate($this->adminId);

        $this->patchJson(
            '/api/news/' . $id . '/status',
            ['status' => 'archived']
        )->assertOk();

        $stored = $this->read('news', $id);

        $this->assertSame(
            $path,
            $stored['imagePath']
        );

        $this->assertSame(
            'image/png',
            $stored['imageMimeType']
        );

        $url = '/api/admin/news/' . $id . '/images/cover';

        $this->getJson('/api/admin/news/' . $id)
            ->assertOk()
            ->assertJsonPath('news.status', 'archived')
            ->assertJsonPath('news.imageUrl', $url);

        $response = $this->get($url)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');

        $this->assertSame(
            $contents,
            $response->getContent()
        );

        $this->assertStringContainsString(
            'private',
            $response->headers->get('Cache-Control')
        );

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get('Cache-Control')
        );

        $this->getJson(
            '/api/news/' . $id . '/images/cover'
        )->assertStatus(404);
    }

    public function test_seller_cannot_download_archived_news_cover(): void
    {
        $id = $this->createNews('archived');

        $this->firestore
            ->collection('news')
            ->document($id)
            ->update([
                [
                    'path' => 'imagePath',
                    'value' => 'news/' . $id . '/cover/test.png',
                ],
                [
                    'path' => 'imageMimeType',
                    'value' => 'image/png',
                ],
            ]);

        $storage = Mockery::mock(
            \Kreait\Firebase\Contract\Storage::class
        );

        $storage->shouldNotReceive('getBucket');

        $this->app->instance(
            \Kreait\Firebase\Contract\Storage::class,
            $storage
        );

        $this->authenticate($this->sellerId);

        $this->getJson(
            '/api/admin/news/' . $id . '/images/cover'
        )->assertStatus(403);
    }

    public function test_guest_cannot_download_archived_news_cover(): void
    {
        $id = $this->createNews('archived');

        $storage = Mockery::mock(
            \Kreait\Firebase\Contract\Storage::class
        );

        $storage->shouldNotReceive('getBucket');

        $this->app->instance(
            \Kreait\Firebase\Contract\Storage::class,
            $storage
        );

        $this->getJson(
            '/api/admin/news/' . $id . '/images/cover'
        )->assertStatus(401);
    }

    public function test_admin_can_cancel_published_event(): void
    {
        $id = $this->createEvent(
            'published',
            $this->otherSellerId
        );

        $before = $this->read('events', $id);

        $this->authenticate($this->adminId);

        $this->patchJson(
            '/api/events/' . $id . '/status',
            ['status' => 'cancelled']
        )
            ->assertOk()
            ->assertJsonPath('event.status', 'cancelled');

        $after = $this->read('events', $id);

        $this->assertSame('cancelled', $after['status']);

        foreach ([
            'sellerId',
            'name',
            'description',
            'category',
            'venue',
            'timezone',
            'imageUrl',
        ] as $field) {
            $this->assertSame(
                $before[$field],
                $after[$field]
            );
        }

        $this->assertEquals(
            $before['date'],
            $after['date']
        );

        $this->assertEquals(
            $before['endAt'],
            $after['endAt']
        );

        $this->assertAudit(
            $id,
            'events',
            'cancelled',
            $this->adminId
        );

        $this->getJson('/api/events/' . $id)
            ->assertStatus(404);

        $this->getJson('/api/admin/events/' . $id)
            ->assertOk()
            ->assertJsonPath(
                'event.status',
                'cancelled'
            );
    }

    public function test_seller_cannot_cancel_own_event(): void
    {
        $id = $this->createEvent('published');

        $this->authenticate($this->sellerId);

        $this->patchJson(
            '/api/events/' . $id . '/status',
            ['status' => 'cancelled']
        )->assertStatus(403);

        $this->assertSame(
            'published',
            $this->read('events', $id)['status']
        );

        $this->assertCount(
            0,
            $this->readAudits($id)
        );
    }

    public function test_seller_cannot_cancel_another_event(): void
    {
        $id = $this->createEvent(
            'published',
            $this->otherSellerId
        );

        $this->authenticate($this->sellerId);

        $this->patchJson(
            '/api/events/' . $id . '/status',
            ['status' => 'cancelled']
        )->assertStatus(403);

        $this->assertSame(
            'published',
            $this->read('events', $id)['status']
        );

        $this->assertCount(
            0,
            $this->readAudits($id)
        );
    }

    public function test_customer_cannot_cancel_event(): void
    {
        $id = $this->createEvent('published');

        $this->authenticate(
            $this->createUser('customer')
        );

        $this->patchJson(
            '/api/events/' . $id . '/status',
            ['status' => 'cancelled']
        )->assertStatus(403);

        $this->assertSame(
            'published',
            $this->read('events', $id)['status']
        );

        $this->assertCount(
            0,
            $this->readAudits($id)
        );
    }

    public function test_draft_event_cannot_be_cancelled(): void
    {
        $id = $this->createEvent('draft');

        $this->authenticate($this->adminId);

        $this->patchJson(
            '/api/events/' . $id . '/status',
            ['status' => 'cancelled']
        )->assertStatus(422);

        $this->assertSame(
            'draft',
            $this->read('events', $id)['status']
        );

        $this->assertCount(
            0,
            $this->readAudits($id)
        );
    }

    public function test_unpublished_event_cannot_be_cancelled_directly(): void
    {
        $id = $this->createEvent('unpublished');

        $this->authenticate($this->adminId);

        $this->patchJson(
            '/api/events/' . $id . '/status',
            ['status' => 'cancelled']
        )->assertStatus(422);

        $this->assertSame(
            'unpublished',
            $this->read('events', $id)['status']
        );

        $this->assertCount(
            0,
            $this->readAudits($id)
        );
    }

    public function test_repeated_cancellation_does_not_duplicate_audit(): void
    {
        $id = $this->createEvent('published');

        $this->authenticate($this->adminId);

        $url = '/api/events/' . $id . '/status';

        $this->patchJson(
            $url,
            ['status' => 'cancelled']
        )->assertOk();

        $this->patchJson(
            $url,
            ['status' => 'cancelled']
        )->assertStatus(409);

        $this->assertCount(
            1,
            $this->readAudits($id)
        );

        $this->assertAudit(
            $id,
            'events',
            'cancelled',
            $this->adminId
        );
    }

    public function test_cancelled_event_cannot_be_unpublished(): void
    {
        $id = $this->createEvent('cancelled');

        $this->authenticate($this->adminId);

        $this->patchJson(
            '/api/events/' . $id . '/status',
            ['status' => 'unpublished']
        )->assertStatus(422);

        $this->assertSame(
            'cancelled',
            $this->read('events', $id)['status']
        );

        $this->assertCount(
            0,
            $this->readAudits($id)
        );
    }

    public function test_failed_cancellation_audit_preserves_event(): void
    {
        $id = $this->createEvent('published');

        $this->authenticate($this->adminId);

        $logger = Mockery::mock(AuditLogger::class);

        $logger->shouldReceive('prepare')
            ->once()
            ->andReturn(null);

        $this->app->instance(
            AuditLogger::class,
            $logger
        );

        $this->patchJson(
            '/api/events/' . $id . '/status',
            ['status' => 'cancelled']
        )->assertStatus(500);

        $this->assertSame(
            'published',
            $this->read('events', $id)['status']
        );

        $this->assertCount(
            0,
            $this->readAudits($id)
        );
    }

    public function test_cancellation_audit_requires_admin_and_event(): void
    {
        $logger = new AuditLogger();

        $this->assertNull($logger->prepare(
            'cancelled',
            'events',
            'event-test',
            $this->sellerId,
            'seller',
            ['status']
        ));

        $this->assertNull($logger->prepare(
            'cancelled',
            'news',
            'news-test',
            $this->adminId,
            'admin',
            ['status']
        ));

        $this->assertNull($logger->prepare(
            'cancelled',
            'events',
            'event-test',
            $this->adminId,
            'admin',
            ['name']
        ));

        $this->assertIsArray($logger->prepare(
            'cancelled',
            'events',
            'event-test',
            $this->adminId,
            'admin',
            ['status']
        ));
    }

    public function test_cancelled_event_preserves_historical_records(): void
    {
        $id = $this->createEvent('published');

        $buyer = $this->createUser('customer');

        $orderId = $this->prefix . '-order';
        $ticketId = $this->prefix . '-ticket';

        $this->seedDocument('orders', $orderId, [
            'eventId' => $id,
            'sellerId' => $this->sellerId,
            'userId' => $buyer,
            'status' => 'paid',
            'quantity' => 1,
            'total' => 50000,
            'currency' => 'MXN',
        ]);

        $this->seedDocument('tickets', $ticketId, [
            'eventId' => $id,
            'orderId' => $orderId,
            'userId' => $buyer,
            'status' => 'valid',
        ]);

        $orderBefore = $this->read(
            'orders',
            $orderId
        );

        $ticketBefore = $this->read(
            'tickets',
            $ticketId
        );

        $this->authenticate($this->adminId);

        $this->patchJson(
            '/api/events/' . $id . '/status',
            ['status' => 'cancelled']
        )->assertOk();

        $this->assertEquals(
            $orderBefore,
            $this->read('orders', $orderId)
        );

        $this->assertEquals(
            $ticketBefore,
            $this->read('tickets', $ticketId)
        );

        $this->assertSame(
            'cancelled',
            $this->read('events', $id)['status']
        );
    }

    public function test_cancelled_event_blocks_traditional_ticket_issuance(): void
    {
        $this->verifyCancelledEventIssuance(false);
    }

    public function test_cancelled_event_blocks_multiple_ticket_issuance(): void
    {
        $this->verifyCancelledEventIssuance(true);
    }

    private function verifyCancelledEventIssuance(
        bool $multiple
    ): void {
        $eventId = $this->createEvent('published');
        $buyerId = $this->createUser('customer');

        $orderId = $this->prefix . '-issuance-order';
        $reservationId = $this->prefix . '-reservation';
        $typeId = 'general';

        $paymentReference = $this->prefix . '-payment';

        $now = new DateTimeImmutable();

        $expiresAt = new Timestamp(
            $now->modify('+15 minutes')
        );

        $order = [
            'eventId' => $eventId,
            'sellerId' => $this->sellerId,
            'userId' => $buyerId,
            'channel' => 'online',
            'reservationId' => $reservationId,
            'quantity' => 1,
            'status' => 'pending',
            'currency' => 'MXN',
            'subtotal' => 50000,
            'fees' => 0,
            'total' => 50000,
            'expiresAt' => $expiresAt,
        ];

        $reservation = [
            'eventId' => $eventId,
            'userId' => $buyerId,
            'orderId' => $orderId,
            'quantity' => 1,
            'status' => 'active',
            'currency' => 'MXN',
            'expiresAt' => $expiresAt,
        ];

        if ($multiple) {
            $order['items'] = [
                [
                    'ticketTypeId' => $typeId,
                    'quantity' => 1,
                    'unitPrice' => 50000,
                    'subtotal' => 50000,
                ],
            ];

            $reservation['items'] = [
                [
                    'ticketTypeId' => $typeId,
                    'quantity' => 1,
                    'unitPrice' => 50000,
                    'currency' => 'MXN',
                ],
            ];
        } else {
            $order['ticketTypeId'] = $typeId;
            $order['unitPrice'] = 50000;

            $reservation['ticketTypeId'] = $typeId;
            $reservation['unitPrice'] = 50000;
        }

        $this->seedDocument(
            'orders',
            $orderId,
            $order
        );

        $eventRef = $this->firestore
            ->collection('events')
            ->document($eventId);

        $reservationRef = $eventRef
            ->collection('reservations')
            ->document($reservationId);

        $inventoryRef = $eventRef
            ->collection('ticketTypes')
            ->document($typeId);

        $this->documents[] = $reservationRef;
        $this->documents[] = $inventoryRef;

        $reservationRef->create($reservation);

        $inventoryRef->create([
            'name' => 'General',
            'status' => 'active',
            'capacity' => 100,
            'sold' => 0,
            'reserved' => 1,
            'price' => 50000,
            'currency' => 'MXN',
        ]);

        $orderBefore = $this->read(
            'orders',
            $orderId
        );

        $reservationBefore = $reservationRef
            ->snapshot()
            ->data();

        $inventoryBefore = $inventoryRef
            ->snapshot()
            ->data();

        $paymentRef = $this->firestore
            ->collection('paymentReferences')
            ->document(hash('sha256', $paymentReference));

        $this->documents[] = $paymentRef;

        $ticketIds = app(
            \App\Services\TicketIdGenerator::class
        )->generateForOrder($orderId, 1);

        $ticketRefs = [];

        foreach ($ticketIds as $ticketId) {
            $ticketRef = $this->firestore
                ->collection('tickets')
                ->document($ticketId);

            $ticketRefs[] = $ticketRef;
            $this->documents[] = $ticketRef;
        }

        // Cancelar el evento utilizando el endpoint administrativo.
        $this->authenticate($this->adminId);

        $this->patchJson(
            '/api/events/' . $eventId . '/status',
            ['status' => 'cancelled']
        )->assertOk();

        $service = $multiple
            ? app(\App\Services\MultiTicketIssuanceService::class)
            : app(\App\Services\TicketIssuanceService::class);

        try {
            $service->issueForVerifiedPayment(
                $orderId,
                $paymentReference
            );

            $this->fail(
                'La emision debio ser rechazada.'
            );

        } catch (\DomainException $exception) {
            $this->assertSame(
                409,
                $exception->getCode()
            );

            $this->assertSame(
                'No se pueden emitir boletos para un evento cancelado.',
                $exception->getMessage()
            );
        }

        // No modificar el pedido pendiente.
        $this->assertEquals(
            $orderBefore,
            $this->read('orders', $orderId)
        );

        // No confirmar ni consumir la reserva.
        $this->assertEquals(
            $reservationBefore,
            $reservationRef->snapshot()->data()
        );

        // No convertir inventario reservado en vendido.
        $this->assertEquals(
            $inventoryBefore,
            $inventoryRef->snapshot()->data()
        );

        // No registrar una referencia de pago.
        $this->assertFalse(
            $paymentRef->snapshot()->exists()
        );

        // No emitir boletos.
        foreach ($ticketRefs as $ticketRef) {
            $this->assertFalse(
                $ticketRef->snapshot()->exists()
            );
        }

        $this->assertSame(
            'cancelled',
            $this->read('events', $eventId)['status']
        );
    }

    public function test_event_without_ticket_types_cannot_be_published(): void
    {
        $id = $this->createEvent('draft');

        $this->authenticate($this->adminId);

        $this->patchJson(
            '/api/events/' . $id . '/status',
            ['status' => 'published']
        )
            ->assertStatus(422)
            ->assertJsonValidationErrors(['ticketTypes']);

        $this->assertSame(
            'draft',
            $this->read('events', $id)['status']
        );

        $this->assertCount(0, $this->readAudits($id));
    }

    public function test_event_with_inactive_ticket_types_cannot_be_published(): void
    {
        $id = $this->createEvent('draft');

        $this->createPublicationTicketType($id, [
            'status' => 'inactive',
        ]);

        $this->authenticate($this->adminId);

        $this->patchJson(
            '/api/events/' . $id . '/status',
            ['status' => 'published']
        )
            ->assertStatus(422)
            ->assertJsonValidationErrors(['ticketTypes']);

        $this->assertSame(
            'draft',
            $this->read('events', $id)['status']
        );

        $this->assertCount(0, $this->readAudits($id));
    }

    public function test_event_with_zero_capacity_cannot_be_published(): void
    {
        $id = $this->createEvent('draft');

        $this->createPublicationTicketType($id, [
            'capacity' => 0,
        ]);

        $this->authenticate($this->adminId);

        $this->patchJson(
            '/api/events/' . $id . '/status',
            ['status' => 'published']
        )
            ->assertStatus(422)
            ->assertJsonValidationErrors(['ticketTypes']);

        $this->assertSame(
            'draft',
            $this->read('events', $id)['status']
        );

        $this->assertCount(0, $this->readAudits($id));
    }

    public function test_event_with_negative_capacity_cannot_be_published(): void
    {
        $id = $this->createEvent('draft');

        $this->createPublicationTicketType($id, [
            'capacity' => -10,
        ]);

        $this->authenticate($this->adminId);

        $this->patchJson(
            '/api/events/' . $id . '/status',
            ['status' => 'published']
        )
            ->assertStatus(422)
            ->assertJsonValidationErrors(['ticketTypes']);

        $this->assertSame(
            'draft',
            $this->read('events', $id)['status']
        );

        $this->assertCount(0, $this->readAudits($id));
    }

    public function test_event_with_inconsistent_inventory_cannot_be_published(): void
    {
        $id = $this->createEvent('draft');

        $this->createPublicationTicketType($id, [
            'capacity' => 100,
            'sold' => 90,
            'reserved' => 20,
        ]);

        $this->authenticate($this->adminId);

        $this->patchJson(
            '/api/events/' . $id . '/status',
            ['status' => 'published']
        )
            ->assertStatus(422)
            ->assertJsonValidationErrors(['ticketTypes']);

        $this->assertSame(
            'draft',
            $this->read('events', $id)['status']
        );

        $this->assertCount(0, $this->readAudits($id));
    }

    public function test_event_with_incomplete_information_cannot_be_published(): void
    {
        $id = $this->createEvent('draft', null, [
            'name' => '',
            'description' => '',
            'category' => '',
            'venue' => '',
        ]);

        $this->createPublicationTicketType($id);

        $this->authenticate($this->adminId);

        $this->patchJson(
            '/api/events/' . $id . '/status',
            ['status' => 'published']
        )
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'name',
                'description',
                'category',
                'venue',
            ]);

        $this->assertSame(
            'draft',
            $this->read('events', $id)['status']
        );

        $this->assertCount(0, $this->readAudits($id));
    }

    public function test_sold_out_event_can_be_republished(): void
    {
        $id = $this->createEvent('unpublished');

        $this->createPublicationTicketType($id, [
            'capacity' => 100,
            'sold' => 100,
            'reserved' => 0,
        ]);

        $this->authenticate($this->adminId);

        $this->patchJson(
            '/api/events/' . $id . '/status',
            ['status' => 'published']
        )
            ->assertOk()
            ->assertJsonPath('event.status', 'published');

        $this->assertAudit(
            $id,
            'events',
            'published',
            $this->adminId
        );
    }

    public function test_event_with_valid_capacity_can_be_published(): void
    {
        $id = $this->createEvent('draft');

        $this->createPublicationTicketType($id, [
            'capacity' => 100,
            'sold' => 10,
            'reserved' => 20,
        ]);

        $this->authenticate($this->sellerId);

        $this->patchJson(
            '/api/events/' . $id . '/status',
            ['status' => 'published']
        )
            ->assertOk()
            ->assertJsonPath('event.status', 'published');

        $this->assertSame(
            'published',
            $this->read('events', $id)['status']
        );

        $this->assertAudit(
            $id,
            'events',
            'published',
            $this->sellerId,
            'seller'
        );
    }

    public function test_event_without_cover_cannot_be_published(): void
    {
        $id = $this->createEvent('draft', null, [
            'imageUrl' => null,
        ]);

        $this->createPublicationTicketType($id);

        $this->authenticate($this->adminId);

        $this->patchJson(
            '/api/events/' . $id . '/status',
            ['status' => 'published']
        )
            ->assertStatus(422)
            ->assertJsonValidationErrors(['imageUrl']);

        $this->assertSame(
            'draft',
            $this->read('events', $id)['status']
        );

        $this->assertCount(
            0,
            $this->readAudits($id)
        );
    }

    private function createAdminQueryTicketType(
        string $eventId,
        string $typeId,
        array $extra = []
    ): array {
        $reference = $this->firestore
            ->collection('events')
            ->document($eventId)
            ->collection('ticketTypes')
            ->document($typeId);

        $data = array_merge([
            'name' => 'General',
            'description' => 'Entrada general al evento.',
            'category' => 'general',
            'price' => 50000,
            'currency' => 'MXN',
            'capacity' => 100,
            'sold' => 10,
            'reserved' => 5,
            'status' => 'active',
            'saleStartAt' => new Timestamp(
                new DateTimeImmutable('2026-12-01T10:00:00-06:00')
            ),
            'saleEndAt' => new Timestamp(
                new DateTimeImmutable('2027-01-01T18:00:00-06:00')
            ),
        ], $extra);

        $this->documents[] = $reference;

        $reference->create($data);

        return $data;
    }

    private function adminTicketTypesUrl(
        string $eventId
    ): string {
        return '/api/admin/events/'
            . $eventId
            . '/ticket-types';
    }

    private function verifyAdminTicketTypesEventStatus(
        string $status
    ): void {
        $id = $this->createEvent($status);

        $this->createAdminQueryTicketType(
            $id,
            'general'
        );

        $this->createAdminQueryTicketType(
            $id,
            'vip',
            [
                'name' => 'VIP',
                'category' => 'vip',
                'price' => 120000,
                'status' => 'inactive',
            ]
        );

        $this->authenticate($this->adminId);

        $this->getJson(
            $this->adminTicketTypesUrl($id)
        )
            ->assertOk()
            ->assertJsonPath('eventId', $id)
            ->assertJsonPath('eventStatus', $status)
            ->assertJsonPath('count', 2)
            ->assertJsonPath(
                'ticketTypes.0.status',
                'active'
            )
            ->assertJsonPath(
                'ticketTypes.1.status',
                'inactive'
            );
    }

    public function test_admin_ticket_types_lists_published_event(): void
    {
        $this->verifyAdminTicketTypesEventStatus(
            'published'
        );
    }

    public function test_admin_ticket_types_lists_draft_event(): void
    {
        $this->verifyAdminTicketTypesEventStatus(
            'draft'
        );
    }

    public function test_admin_ticket_types_lists_unpublished_event(): void
    {
        $this->verifyAdminTicketTypesEventStatus(
            'unpublished'
        );
    }

    public function test_admin_ticket_types_lists_cancelled_event(): void
    {
        $this->verifyAdminTicketTypesEventStatus(
            'cancelled'
        );
    }

    public function test_admin_ticket_types_returns_expected_fields(): void
    {
        $id = $this->createEvent('draft');

        $this->createAdminQueryTicketType(
            $id,
            'general',
            ['privateField' => 'private-test-value']
        );

        $this->authenticate($this->adminId);

        $response = $this->getJson(
            $this->adminTicketTypesUrl($id)
        );

        $response
            ->assertOk()
            ->assertJsonPath('ticketTypes.0.id', 'general')
            ->assertJsonPath('ticketTypes.0.eventId', $id)
            ->assertJsonPath('ticketTypes.0.name', 'General')
            ->assertJsonPath(
                'ticketTypes.0.description',
                'Entrada general al evento.'
            )
            ->assertJsonPath(
                'ticketTypes.0.category',
                'general'
            )
            ->assertJsonPath('ticketTypes.0.price', 50000)
            ->assertJsonPath('ticketTypes.0.currency', 'MXN')
            ->assertJsonPath('ticketTypes.0.capacity', 100)
            ->assertJsonPath('ticketTypes.0.status', 'active')
            ->assertJsonMissing([
                'privateField' => 'private-test-value',
            ]);

        $ticket = $response->json('ticketTypes.0');

        $this->assertCount(11, $ticket);

        $this->assertIsString(
            $ticket['saleStartAt']
        );

        $this->assertIsString(
            $ticket['saleEndAt']
        );

        $this->assertArrayNotHasKey(
            'maxPerUser',
            $ticket
        );
    }

    public function test_admin_ticket_types_supports_missing_description(): void
    {
        $id = $this->createEvent('draft');

        $this->createAdminQueryTicketType(
            $id,
            'general',
            ['description' => null]
        );

        $this->authenticate($this->adminId);

        $this->getJson(
            $this->adminTicketTypesUrl($id)
        )
            ->assertOk()
            ->assertJsonPath(
                'ticketTypes.0.description',
                null
            );
    }

    public function test_admin_ticket_types_returns_empty_list(): void
    {
        $id = $this->createEvent('draft');

        $this->authenticate($this->adminId);

        $this->getJson(
            $this->adminTicketTypesUrl($id)
        )
            ->assertOk()
            ->assertJsonPath('ticketTypes', [])
            ->assertJsonPath('count', 0);
    }

    public function test_admin_ticket_types_rejects_missing_event(): void
    {
        $this->authenticate($this->adminId);

        $this->getJson(
            $this->adminTicketTypesUrl(
                $this->prefix . '-missing-event'
            )
        )->assertNotFound();
    }

    public function test_admin_ticket_types_rejects_seller(): void
    {
        $id = $this->createEvent('draft');

        $this->authenticate($this->sellerId);

        $this->getJson(
            $this->adminTicketTypesUrl($id)
        )->assertForbidden();
    }

    public function test_admin_ticket_types_rejects_customer(): void
    {
        $id = $this->createEvent('published');

        $customerId = $this->createUser('customer');

        $this->authenticate($customerId);

        $this->getJson(
            $this->adminTicketTypesUrl($id)
        )->assertForbidden();
    }

    public function test_admin_ticket_types_rejects_staff(): void
    {
        $id = $this->createEvent('published');

        $staffId = $this->createUser('staff');

        $this->authenticate($staffId);

        $this->getJson(
            $this->adminTicketTypesUrl($id)
        )->assertForbidden();
    }

    public function test_admin_ticket_types_rejects_guest(): void
    {
        $id = $this->createEvent('draft');

        $this->getJson(
            $this->adminTicketTypesUrl($id)
        )->assertUnauthorized();
    }

    public function test_admin_ticket_types_rejects_suspended_admin(): void
    {
        $id = $this->createEvent('draft');

        $this->firestore
            ->collection('users')
            ->document($this->adminId)
            ->update([
                [
                    'path' => 'status',
                    'value' => 'suspended',
                ],
            ]);

        $this->authenticate($this->adminId);

        $this->getJson(
            $this->adminTicketTypesUrl($id)
        )->assertForbidden();
    }

    public function test_admin_ticket_types_supports_pagination(): void
    {
        $id = $this->createEvent('draft');

        foreach (['a', 'b', 'c'] as $typeId) {
            $this->createAdminQueryTicketType(
                $id,
                $typeId
            );
        }

        $this->authenticate($this->adminId);

        $this->getJson(
            $this->adminTicketTypesUrl($id)
            . '?limit=2'
        )
            ->assertOk()
            ->assertJsonPath('count', 2)
            ->assertJsonPath('ticketTypes.0.id', 'a')
            ->assertJsonPath('ticketTypes.1.id', 'b')
            ->assertJsonPath(
                'pagination.hasNextPage',
                true
            )
            ->assertJsonPath(
                'pagination.nextCursor',
                'b'
            );

        $this->authenticate($this->adminId);

        $this->getJson(
            $this->adminTicketTypesUrl($id)
            . '?limit=2&cursor=b'
        )
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('ticketTypes.0.id', 'c')
            ->assertJsonPath(
                'pagination.hasNextPage',
                false
            )
            ->assertJsonPath(
                'pagination.nextCursor',
                null
            );
    }

    public function test_admin_ticket_types_rejects_invalid_cursor(): void
    {
        $id = $this->createEvent('draft');

        $this->authenticate($this->adminId);

        $this->getJson(
            $this->adminTicketTypesUrl($id)
            . '?cursor=missing-type'
        )->assertStatus(422);
    }

    public function test_admin_ticket_types_rejects_unknown_parameters(): void
    {
        $id = $this->createEvent('draft');

        $this->authenticate($this->adminId);

        $this->getJson(
            $this->adminTicketTypesUrl($id)
            . '?sellerId=another-seller'
        )->assertStatus(422);
    }

    public function test_admin_ticket_types_does_not_modify_documents(): void
    {
        $id = $this->createEvent('unpublished');

        $this->createAdminQueryTicketType(
            $id,
            'general'
        );

        $reference = $this->firestore
            ->collection('events')
            ->document($id)
            ->collection('ticketTypes')
            ->document('general');

        $beforeTicket = $reference
            ->snapshot()
            ->data();

        $beforeEvent = $this->read('events', $id);

        $beforeAudits = $this->readAudits($id);

        $this->authenticate($this->adminId);

        $this->getJson(
            $this->adminTicketTypesUrl($id)
        )
            ->assertOk()
            ->assertHeader(
                'Cache-Control',
                'no-store, private'
            );

        $this->assertEquals(
            $beforeTicket,
            $reference->snapshot()->data()
        );

        $this->assertEquals(
            $beforeEvent,
            $this->read('events', $id)
        );

        $this->assertEquals(
            $beforeAudits,
            $this->readAudits($id)
        );
    }

    private function hu18UpdateUrl(
        string $eventId,
        string $typeId = 'general'
    ): string {
        return '/api/events/' . $eventId
            . '/ticket-types/' . $typeId;
    }

    private function hu18SellerUrl(
        string $eventId
    ): string {
        return '/api/seller/events/'
            . $eventId . '/ticket-types';
    }

    private function hu18CreateTicket(
        array $extra = [],
        string $status = 'draft',
        ?string $sellerId = null
    ): string {
        $id = $this->createEvent(
            $status,
            $sellerId
        );

        $this->createAdminQueryTicketType(
            $id,
            'general',
            $extra
        );

        return $id;
    }

    private function hu18ReadTicket(
        string $eventId,
        string $typeId = 'general'
    ): array {
        return $this->firestore
            ->collection('events')
            ->document($eventId)
            ->collection('ticketTypes')
            ->document($typeId)
            ->snapshot()
            ->data();
    }

    private function hu18Audits(
        string $eventId
    ): array {
        $result = [];

        $documents = $this->firestore
            ->collection('audit_logs')
            ->where('eventId', '=', $eventId)
            ->documents();

        foreach ($documents as $document) {
            if (!$document->exists()) {
                continue;
            }

            $data = $document->data();

            if (($data['resourceType'] ?? null) === 'ticketTypes') {
                $this->documents[] = $document->reference();

                $result[] = $data;
            }
        }

        return $result;
    }

    public function test_hu18_seller_can_increase_capacity(): void
    {
        $id = $this->hu18CreateTicket();

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['capacity' => 200]
        )
            ->assertOk()
            ->assertJsonPath('changed', true)
            ->assertJsonPath('ticketType.capacity', 200)
            ->assertJsonPath('ticketType.sold', 10)
            ->assertJsonPath('ticketType.reserved', 5)
            ->assertJsonPath('ticketType.available', 185);

        $ticket = $this->hu18ReadTicket($id);

        $this->assertSame(200, $ticket['capacity']);
        $this->assertSame(10, $ticket['sold']);
        $this->assertSame(5, $ticket['reserved']);

        $audits = $this->hu18Audits($id);

        $this->assertCount(1, $audits);
        $this->assertSame(
            'updated',
            $audits[0]['action']
        );
        $this->assertSame(
            $this->sellerId,
            $audits[0]['actorId']
        );
        $this->assertSame(
            'seller',
            $audits[0]['actorRole']
        );
        $this->assertSame(
            ['capacity'],
            $audits[0]['changedFields']
        );
        $this->assertSame(
            100,
            $audits[0]['previousValues']['capacity']
        );
        $this->assertSame(
            200,
            $audits[0]['newValues']['capacity']
        );
    }

    public function test_hu18_seller_can_reduce_capacity(): void
    {
        $id = $this->hu18CreateTicket();

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['capacity' => 50]
        )
            ->assertOk()
            ->assertJsonPath('ticketType.capacity', 50)
            ->assertJsonPath('ticketType.available', 35);

        $this->assertSame(
            50,
            $this->hu18ReadTicket($id)['capacity']
        );

        $this->assertCount(1, $this->hu18Audits($id));
    }

    public function test_hu18_accepts_exact_minimum_capacity(): void
    {
        $id = $this->hu18CreateTicket();

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['capacity' => 15]
        )
            ->assertOk()
            ->assertJsonPath('ticketType.capacity', 15)
            ->assertJsonPath('ticketType.available', 0);

        $this->assertCount(1, $this->hu18Audits($id));
    }

    public function test_hu18_rejects_capacity_below_sold(): void
    {
        $id = $this->hu18CreateTicket();

        $before = $this->hu18ReadTicket($id);

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['capacity' => 9]
        )
            ->assertStatus(409)
            ->assertJsonPath(
                'inventory.minimumCapacity',
                15
            );

        $this->assertEquals(
            $before,
            $this->hu18ReadTicket($id)
        );

        $this->assertCount(0, $this->hu18Audits($id));
    }

    public function test_hu18_rejects_capacity_below_reserved_inventory(): void
    {
        $id = $this->hu18CreateTicket();

        $before = $this->hu18ReadTicket($id);

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['capacity' => 14]
        )
            ->assertStatus(409)
            ->assertJsonPath(
                'inventory.minimumCapacity',
                15
            );

        $this->assertEquals(
            $before,
            $this->hu18ReadTicket($id)
        );

        $this->assertCount(0, $this->hu18Audits($id));
    }

    public function test_hu18_rejects_invalid_capacities(): void
    {
        $id = $this->hu18CreateTicket();

        foreach ([0, -1, 15.5, 1000001, null, 'abc'] as $value) {
            $this->authenticate($this->sellerId);

            $this->patchJson(
                $this->hu18UpdateUrl($id),
                ['capacity' => $value]
            )->assertStatus(422);
        }

        $this->assertSame(
            100,
            $this->hu18ReadTicket($id)['capacity']
        );

        $this->assertCount(0, $this->hu18Audits($id));
    }

    public function test_hu18_accepts_mxn_currency(): void
    {
        $id = $this->hu18CreateTicket();

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['currency' => 'MXN']
        )
            ->assertOk()
            ->assertJsonPath('changed', false)
            ->assertJsonPath('ticketType.currency', 'MXN');

        $this->assertCount(0, $this->hu18Audits($id));
    }

    public function test_hu18_can_restore_missing_currency(): void
    {
        $id = $this->hu18CreateTicket([
            'currency' => null,
        ]);

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['currency' => 'MXN']
        )
            ->assertOk()
            ->assertJsonPath('changed', true)
            ->assertJsonPath('ticketType.currency', 'MXN');

        $this->assertSame(
            'MXN',
            $this->hu18ReadTicket($id)['currency']
        );

        $this->assertCount(1, $this->hu18Audits($id));
    }

    public function test_hu18_rejects_unsupported_currencies(): void
    {
        $id = $this->hu18CreateTicket();

        foreach (['USD', 'EUR', 'BTC', null] as $currency) {
            $this->authenticate($this->sellerId);

            $this->patchJson(
                $this->hu18UpdateUrl($id),
                ['currency' => $currency]
            )->assertStatus(422);
        }

        $this->assertSame(
            'MXN',
            $this->hu18ReadTicket($id)['currency']
        );

        $this->assertCount(0, $this->hu18Audits($id));
    }

    public function test_hu18_can_deactivate_without_reservations(): void
    {
        $id = $this->hu18CreateTicket([
            'reserved' => 0,
        ]);

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['status' => 'inactive']
        )
            ->assertOk()
            ->assertJsonPath('ticketType.status', 'inactive')
            ->assertJsonPath('ticketType.sold', 10);

        $ticket = $this->hu18ReadTicket($id);

        $this->assertSame('inactive', $ticket['status']);
        $this->assertSame(10, $ticket['sold']);

        $this->assertCount(1, $this->hu18Audits($id));
    }

    public function test_hu18_rejects_deactivation_with_reservations(): void
    {
        $id = $this->hu18CreateTicket();

        $before = $this->hu18ReadTicket($id);

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['status' => 'inactive']
        )->assertStatus(409);

        $this->assertEquals(
            $before,
            $this->hu18ReadTicket($id)
        );

        $this->assertCount(0, $this->hu18Audits($id));
    }

    public function test_hu18_can_reactivate_ticket_type(): void
    {
        $id = $this->hu18CreateTicket([
            'status' => 'inactive',
            'reserved' => 0,
        ]);

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['status' => 'active']
        )
            ->assertOk()
            ->assertJsonPath('ticketType.status', 'active');

        $this->assertSame(
            'active',
            $this->hu18ReadTicket($id)['status']
        );

        $this->assertCount(1, $this->hu18Audits($id));
    }

    public function test_hu18_rejects_deactivation_of_last_active_type(): void
    {
        $id = $this->hu18CreateTicket(
            ['reserved' => 0],
            'published'
        );

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['status' => 'inactive']
        )->assertStatus(409);

        $this->assertSame(
            'active',
            $this->hu18ReadTicket($id)['status']
        );

        $this->assertCount(0, $this->hu18Audits($id));
    }

    public function test_hu18_can_deactivate_when_another_type_is_active(): void
    {
        $id = $this->hu18CreateTicket(
            ['reserved' => 0],
            'published'
        );

        $this->createAdminQueryTicketType(
            $id,
            'vip',
            [
                'name' => 'VIP',
                'status' => 'active',
            ]
        );

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['status' => 'inactive']
        )
            ->assertOk()
            ->assertJsonPath('ticketType.status', 'inactive');

        $this->assertSame(
            'active',
            $this->hu18ReadTicket($id, 'vip')['status']
        );

        $this->assertCount(1, $this->hu18Audits($id));
    }

    public function test_hu18_rejects_invalid_ticket_status(): void
    {
        $id = $this->hu18CreateTicket();

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['status' => 'deleted']
        )->assertStatus(422);

        $this->assertCount(0, $this->hu18Audits($id));
    }

    public function test_hu18_rejects_cancelled_event_updates(): void
    {
        $id = $this->hu18CreateTicket(
            [],
            'cancelled'
        );

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['capacity' => 200]
        )->assertStatus(409);

        $this->assertSame(
            100,
            $this->hu18ReadTicket($id)['capacity']
        );

        $this->assertCount(0, $this->hu18Audits($id));
    }

    public function test_hu18_rejects_unauthorized_inventory_fields(): void
    {
        $id = $this->hu18CreateTicket();

        $before = $this->hu18ReadTicket($id);

        foreach ([
            'sold',
            'reserved',
            'sellerId',
            'eventId',
            'price',
        ] as $field) {
            $this->authenticate($this->sellerId);

            $this->patchJson(
                $this->hu18UpdateUrl($id),
                [$field => 0]
            )->assertStatus(422);
        }

        $this->assertEquals(
            $before,
            $this->hu18ReadTicket($id)
        );

        $this->assertCount(0, $this->hu18Audits($id));
    }

    public function test_hu18_rejects_other_seller(): void
    {
        $id = $this->hu18CreateTicket(
            [],
            'draft',
            $this->otherSellerId
        );

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['capacity' => 200]
        )->assertNotFound();

        $this->assertSame(
            100,
            $this->hu18ReadTicket($id)['capacity']
        );

        $this->assertCount(0, $this->hu18Audits($id));
    }

    public function test_hu18_rejects_admin_update(): void
    {
        $id = $this->hu18CreateTicket();

        $this->authenticate($this->adminId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['capacity' => 200]
        )->assertForbidden();

        $this->assertCount(0, $this->hu18Audits($id));
    }

    public function test_hu18_rejects_customer_update(): void
    {
        $id = $this->hu18CreateTicket();

        $customer = $this->createUser('customer');

        $this->authenticate($customer);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['capacity' => 200]
        )->assertForbidden();

        $this->assertCount(0, $this->hu18Audits($id));
    }

    public function test_hu18_rejects_staff_update(): void
    {
        $id = $this->hu18CreateTicket();

        $staff = $this->createUser('staff');

        $this->authenticate($staff);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['capacity' => 200]
        )->assertForbidden();

        $this->assertCount(0, $this->hu18Audits($id));
    }

    public function test_hu18_rejects_guest_update(): void
    {
        $id = $this->hu18CreateTicket();

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['capacity' => 200]
        )->assertUnauthorized();

        $this->assertCount(0, $this->hu18Audits($id));
    }

    public function test_hu18_rejects_suspended_seller(): void
    {
        $id = $this->hu18CreateTicket();

        $this->firestore
            ->collection('users')
            ->document($this->sellerId)
            ->update([
                [
                    'path' => 'status',
                    'value' => 'suspended',
                ],
            ]);

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['capacity' => 200]
        )->assertForbidden();

        $this->assertCount(0, $this->hu18Audits($id));
    }

    public function test_hu18_rejects_missing_ticket_type(): void
    {
        $id = $this->hu18CreateTicket();

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id, 'missing'),
            ['capacity' => 200]
        )->assertNotFound();

        $this->assertCount(0, $this->hu18Audits($id));
    }

    public function test_hu18_rejects_empty_update(): void
    {
        $id = $this->hu18CreateTicket();

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            []
        )->assertStatus(422);

        $this->assertCount(0, $this->hu18Audits($id));
    }

    public function test_hu18_repeated_update_does_not_duplicate_audit(): void
    {
        $id = $this->hu18CreateTicket();

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['capacity' => 200]
        )
            ->assertOk()
            ->assertJsonPath('changed', true);

        $before = $this->hu18ReadTicket($id);

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['capacity' => 200]
        )
            ->assertOk()
            ->assertJsonPath('changed', false);

        $this->assertEquals(
            $before,
            $this->hu18ReadTicket($id)
        );

        $this->assertCount(1, $this->hu18Audits($id));
    }

    public function test_hu18_updates_multiple_fields_atomically(): void
    {
        $id = $this->hu18CreateTicket([
            'reserved' => 0,
            'currency' => null,
        ]);

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            [
                'capacity' => 200,
                'currency' => 'MXN',
                'status' => 'inactive',
            ]
        )
            ->assertOk()
            ->assertJsonPath('ticketType.capacity', 200)
            ->assertJsonPath('ticketType.currency', 'MXN')
            ->assertJsonPath('ticketType.status', 'inactive');

        $audits = $this->hu18Audits($id);

        $this->assertCount(1, $audits);

        $this->assertEqualsCanonicalizing(
            ['capacity', 'currency', 'status'],
            $audits[0]['changedFields']
        );
    }

    public function test_hu18_rejects_invalid_combined_update_without_changes(): void
    {
        $id = $this->hu18CreateTicket();

        $before = $this->hu18ReadTicket($id);

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            [
                'capacity' => 200,
                'status' => 'inactive',
            ]
        )->assertStatus(409);

        $this->assertEquals(
            $before,
            $this->hu18ReadTicket($id)
        );

        $this->assertCount(0, $this->hu18Audits($id));
    }

    public function test_hu18_seller_lists_active_and_inactive_types(): void
    {
        $id = $this->hu18CreateTicket();

        $this->createAdminQueryTicketType(
            $id,
            'vip',
            [
                'name' => 'VIP',
                'status' => 'inactive',
            ]
        );

        $this->authenticate($this->sellerId);

        $this->getJson(
            $this->hu18SellerUrl($id)
        )
            ->assertOk()
            ->assertJsonPath('eventId', $id)
            ->assertJsonPath('eventStatus', 'draft')
            ->assertJsonPath('count', 2)
            ->assertJsonPath('ticketTypes.0.status', 'active')
            ->assertJsonPath('ticketTypes.1.status', 'inactive');
    }

    public function test_hu18_seller_cannot_list_another_sellers_types(): void
    {
        $id = $this->hu18CreateTicket(
            [],
            'draft',
            $this->otherSellerId
        );

        $this->authenticate($this->sellerId);

        $this->getJson(
            $this->hu18SellerUrl($id)
        )->assertNotFound();
    }

    public function test_hu18_admin_cannot_use_seller_ticket_directory(): void
    {
        $id = $this->hu18CreateTicket();

        $this->authenticate($this->adminId);

        $this->getJson(
            $this->hu18SellerUrl($id)
        )->assertForbidden();
    }

    public function test_hu18_public_directory_excludes_deactivated_type(): void
    {
        $id = $this->hu18CreateTicket(
            ['reserved' => 0],
            'published'
        );

        $this->createAdminQueryTicketType(
            $id,
            'vip'
        );

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['status' => 'inactive']
        )->assertOk();

        $this->getJson(
            '/api/events/' . $id . '/ticket-types'
        )
            ->assertOk()
            ->assertJsonCount(1, 'ticketTypes')
            ->assertJsonPath('ticketTypes.0.id', 'vip');

        $this->assertCount(1, $this->hu18Audits($id));
    }

    public function test_hu18_rejects_inconsistent_existing_inventory(): void
    {
        $id = $this->hu18CreateTicket([
            'capacity' => 10,
            'sold' => 10,
            'reserved' => 5,
        ]);

        $before = $this->hu18ReadTicket($id);

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['capacity' => 200]
        )->assertStatus(409);

        $this->assertEquals(
            $before,
            $this->hu18ReadTicket($id)
        );

        $this->assertCount(0, $this->hu18Audits($id));
    }

    private function hu18CreateCommercialEvent(): string
    {
        $now = new DateTimeImmutable();

        return $this->hu18CreateTicket([
            'capacity' => 20,
            'sold' => 10,
            'reserved' => 0,
            'saleStartAt' => new Timestamp(
                $now->modify('-1 day')
            ),
            'saleEndAt' => new Timestamp(
                $now->modify('+5 days')
            ),
        ], 'published');
    }

    private function hu18ReserveTickets(
        string $eventId,
        string $customerId,
        bool $multiple = false
    ): string {
        $this->authenticate($customerId);

        $payload = $multiple
            ? [
                'items' => [
                    [
                        'ticketTypeId' => 'general',
                        'quantity' => 5,
                    ],
                ],
            ]
            : [
                'ticketTypeId' => 'general',
                'quantity' => 5,
            ];

        $response = $this->postJson(
            '/api/events/' . $eventId . '/reservations',
            $payload
        );

        $response->assertCreated();

        $reservationId = $response->json(
            'reservation.id'
        );

        $this->assertIsString($reservationId);

        $reference = $this->firestore
            ->collection('events')
            ->document($eventId)
            ->collection('reservations')
            ->document($reservationId);

        $this->documents[] = $reference;

        return $reservationId;
    }

    public function test_hu18_real_reservation_protects_capacity(): void
    {
        $id = $this->hu18CreateCommercialEvent();

        $customer = $this->createUser('customer');

        $reservationId = $this->hu18ReserveTickets(
            $id,
            $customer
        );

        $this->assertSame(
            5,
            $this->hu18ReadTicket($id)['reserved']
        );

        $reference = $this->firestore
            ->collection('events')
            ->document($id)
            ->collection('reservations')
            ->document($reservationId);

        $beforeReservation = $reference
            ->snapshot()
            ->data();

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['capacity' => 14]
        )
            ->assertStatus(409)
            ->assertJsonPath(
                'inventory.minimumCapacity',
                15
            );

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['capacity' => 15]
        )
            ->assertOk()
            ->assertJsonPath(
                'ticketType.available',
                0
            );

        $this->assertEquals(
            $beforeReservation,
            $reference->snapshot()->data()
        );

        $this->assertCount(
            1,
            $this->hu18Audits($id)
        );

        $this->authenticate($customer);

        $this->postJson(
            '/api/events/' . $id . '/reservations',
            [
                'ticketTypeId' => 'general',
                'quantity' => 1,
            ]
        )->assertStatus(409);
    }

    public function test_hu18_multiple_reservation_protects_capacity(): void
    {
        $id = $this->hu18CreateCommercialEvent();

        $customer = $this->createUser('customer');

        $this->hu18ReserveTickets(
            $id,
            $customer,
            true
        );

        $this->assertSame(
            5,
            $this->hu18ReadTicket($id)['reserved']
        );

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['capacity' => 14]
        )->assertStatus(409);

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['status' => 'inactive']
        )->assertStatus(409);

        $this->assertSame(
            'active',
            $this->hu18ReadTicket($id)['status']
        );

        $this->assertCount(
            0,
            $this->hu18Audits($id)
        );
    }

    public function test_hu18_release_allows_capacity_reduction(): void
    {
        $id = $this->hu18CreateCommercialEvent();

        $customer = $this->createUser('customer');

        $reservationId = $this->hu18ReserveTickets(
            $id,
            $customer
        );

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['capacity' => 10]
        )->assertStatus(409);

        $this->authenticate($customer);

        $this->deleteJson(
            '/api/events/' . $id
            . '/reservations/' . $reservationId
        )->assertSuccessful();

        $this->assertSame(
            0,
            $this->hu18ReadTicket($id)['reserved']
        );

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['capacity' => 10]
        )
            ->assertOk()
            ->assertJsonPath('ticketType.capacity', 10)
            ->assertJsonPath('ticketType.sold', 10)
            ->assertJsonPath('ticketType.reserved', 0)
            ->assertJsonPath('ticketType.available', 0);

        $this->assertCount(
            1,
            $this->hu18Audits($id)
        );
    }

    public function test_hu18_expired_reservation_requires_release(): void
    {
        $id = $this->hu18CreateCommercialEvent();

        $customer = $this->createUser('customer');

        $reservationId = $this->hu18ReserveTickets(
            $id,
            $customer
        );

        $reference = $this->firestore
            ->collection('events')
            ->document($id)
            ->collection('reservations')
            ->document($reservationId);

        $reference->update([
            [
                'path' => 'expiresAt',
                'value' => new Timestamp(
                    (new DateTimeImmutable())
                        ->modify('-1 minute')
                ),
            ],
        ]);

        // Una reserva vencida todavía ocupa inventario
        // hasta que el servicio existente la libera.
        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['capacity' => 10]
        )->assertStatus(409);

        $this->assertSame(
            5,
            $this->hu18ReadTicket($id)['reserved']
        );

        // Ejecutar exclusivamente en Firestore Emulator.
        $this->artisan('reservations:expire')
            ->assertExitCode(0);

        $this->assertSame(
            'expired',
            $reference->snapshot()->data()['status']
        );

        $this->assertSame(
            0,
            $this->hu18ReadTicket($id)['reserved']
        );

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['capacity' => 10]
        )
            ->assertOk()
            ->assertJsonPath('ticketType.capacity', 10)
            ->assertJsonPath('ticketType.available', 0);

        $this->assertCount(
            1,
            $this->hu18Audits($id)
        );
    }

    public function test_hu18_inactive_type_rejects_new_reservations(): void
    {
        $id = $this->hu18CreateCommercialEvent();

        $now = new DateTimeImmutable();

        $this->createAdminQueryTicketType(
            $id,
            'vip',
            [
                'status' => 'active',
                'reserved' => 0,
                'saleStartAt' => new Timestamp(
                    $now->modify('-1 day')
                ),
                'saleEndAt' => new Timestamp(
                    $now->modify('+5 days')
                ),
            ]
        );

        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->hu18UpdateUrl($id),
            ['status' => 'inactive']
        )->assertOk();

        $customer = $this->createUser('customer');

        $this->authenticate($customer);

        $this->postJson(
            '/api/events/' . $id . '/reservations',
            [
                'ticketTypeId' => 'general',
                'quantity' => 1,
            ]
        )->assertStatus(409);

        $this->authenticate($customer);

        $this->postJson(
            '/api/events/' . $id . '/reservations',
            [
                'items' => [
                    [
                        'ticketTypeId' => 'general',
                        'quantity' => 1,
                    ],
                ],
            ]
        )->assertStatus(409);

        $this->assertSame(
            0,
            $this->hu18ReadTicket($id)['reserved']
        );

        $this->assertCount(
            1,
            $this->hu18Audits($id)
        );
    }

    private function hu18RunTogether(
        string $eventId,
        array $operations
    ): array {
        $barrier = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'bluepass-hu18-'
            . bin2hex(random_bytes(8));

        $this->assertTrue(mkdir($barrier));

        $processes = [];
        $results = [];

        try {
            foreach ($operations as $index => $operation) {
                $process = new \Symfony\Component\Process\Process(
                    [
                        PHP_BINARY,
                        base_path(
                            'tests/Support/Hu18ConcurrencyWorker.php'
                        ),
                        $operation['operation'],
                        $eventId,
                        $operation['userId'],
                        $operation['typeId'],
                        $barrier,
                        (string) ($index + 1),
                    ],
                    base_path(),
                    [
                        'APP_ENV' => 'testing',
                        'FIRESTORE_EMULATOR_HOST' =>
                            '127.0.0.1:8080',
                        'GOOGLE_CLOUD_PROJECT' =>
                            'demo-bluepass-hu04',
                    ]
                );

                $process->setTimeout(90);

                $processes[] = $process;

                $process->start();
            }

            $deadline = microtime(true) + 30;

            while (true) {
                clearstatcache();

                if (
                    is_file($barrier . '/ready-1') &&
                    is_file($barrier . '/ready-2')
                ) {
                    break;
                }

                foreach ($processes as $process) {
                    if (!$process->isRunning()) {
                        $this->fail(
                            'El proceso termino antes de iniciar: '
                            . $process->getErrorOutput()
                            . $process->getOutput()
                        );
                    }
                }

                if (microtime(true) >= $deadline) {
                    $this->fail(
                        'Tiempo de sincronizacion agotado.'
                    );
                }

                usleep(10000);
            }

            $this->assertNotFalse(
                file_put_contents(
                    $barrier . '/start',
                    'start'
                )
            );

            foreach ($processes as $process) {
                $process->wait();

                $this->assertTrue(
                    $process->isSuccessful(),
                    $process->getErrorOutput()
                        . $process->getOutput()
                );

                $results[] = json_decode(
                    trim($process->getOutput()),
                    true,
                    512,
                    JSON_THROW_ON_ERROR
                );
            }

            return $results;

        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }

            // Registrar documentos generados para su limpieza.
            $event = $this->firestore
                ->collection('events')
                ->document($eventId);

            foreach (
                $event->collection('reservations')
                    ->documents() as $reservation
            ) {
                if ($reservation->exists()) {
                    $this->documents[] =
                        $reservation->reference();
                }
            }

            $this->hu18Audits($eventId);

            foreach (
                ['ready-1', 'ready-2', 'start']
                as $filename
            ) {
                $path = $barrier
                    . DIRECTORY_SEPARATOR
                    . $filename;

                if (is_file($path)) {
                    unlink($path);
                }
            }

            if (is_dir($barrier)) {
                rmdir($barrier);
            }
        }
    }

    public function test_hu18_concurrent_reservation_and_capacity_reduction(): void
    {
        $id = $this->hu18CreateCommercialEvent();

        $customer = $this->createUser('customer');

        $results = $this->hu18RunTogether(
            $id,
            [
                [
                    'operation' => 'reduce',
                    'userId' => $this->sellerId,
                    'typeId' => 'general',
                ],
                [
                    'operation' => 'reserve',
                    'userId' => $customer,
                    'typeId' => 'general',
                ],
            ]
        );

        $codes = array_column(
            $results,
            'httpStatus'
        );

        sort($codes);

        $this->assertContains(
            $codes,
            [
                [200, 409],
                [201, 409],
            ],
            json_encode($results)
        );

        $inventory = $this->hu18ReadTicket($id);

        $this->assertSame(10, $inventory['sold']);

        $this->assertLessThanOrEqual(
            $inventory['capacity'],
            $inventory['sold']
                + $inventory['reserved']
        );

        $reservations = $this->firestore
            ->collection('events')
            ->document($id)
            ->collection('reservations')
            ->documents();

        if ($results[0]['httpStatus'] === 200) {
            $this->assertSame(
                12,
                $inventory['capacity']
            );

            $this->assertSame(
                0,
                $inventory['reserved']
            );

            $this->assertSame(
                0,
                $reservations->size()
            );

            $this->assertCount(
                1,
                $this->hu18Audits($id)
            );
        } else {
            $this->assertSame(
                20,
                $inventory['capacity']
            );

            $this->assertSame(
                5,
                $inventory['reserved']
            );

            $this->assertSame(
                1,
                $reservations->size()
            );

            $this->assertCount(
                0,
                $this->hu18Audits($id)
            );
        }
    }

    public function test_hu18_concurrent_deactivations_preserve_active_type(): void
    {
        $id = $this->hu18CreateTicket(
            ['reserved' => 0],
            'published'
        );

        $this->createAdminQueryTicketType(
            $id,
            'vip',
            [
                'status' => 'active',
                'reserved' => 0,
            ]
        );

        $results = $this->hu18RunTogether(
            $id,
            [
                [
                    'operation' => 'deactivate',
                    'userId' => $this->sellerId,
                    'typeId' => 'general',
                ],
                [
                    'operation' => 'deactivate',
                    'userId' => $this->sellerId,
                    'typeId' => 'vip',
                ],
            ]
        );

        $codes = array_column(
            $results,
            'httpStatus'
        );

        sort($codes);

        $this->assertSame(
            [200, 409],
            $codes,
            json_encode($results)
        );

        $statuses = [
            $this->hu18ReadTicket($id)['status'],
            $this->hu18ReadTicket($id, 'vip')['status'],
        ];

        sort($statuses);

        $this->assertSame(
            ['active', 'inactive'],
            $statuses
        );

        $this->assertSame(
            'published',
            $this->read('events', $id)['status']
        );

        $this->assertCount(
            1,
            $this->hu18Audits($id)
        );
    }

    public function test_hu18_concurrent_identical_updates_create_one_audit(): void
    {
        $id = $this->hu18CreateTicket();

        $operation = [
            'operation' => 'increase',
            'userId' => $this->sellerId,
            'typeId' => 'general',
        ];

        $results = $this->hu18RunTogether(
            $id,
            [$operation, $operation]
        );

        $this->assertSame(
            [200, 200],
            array_column($results, 'httpStatus'),
            json_encode($results)
        );

        $changes = array_map(
            static fn (array $result): bool =>
                $result['body']['changed'],
            $results
        );

        sort($changes);

        $this->assertSame(
            [false, true],
            $changes
        );

        $inventory = $this->hu18ReadTicket($id);

        $this->assertSame(
            200,
            $inventory['capacity']
        );

        $this->assertSame(
            10,
            $inventory['sold']
        );

        $this->assertSame(
            5,
            $inventory['reserved']
        );

        $this->assertCount(
            1,
            $this->hu18Audits($id)
        );
    }

    public function test_hu18_audit_conflict_rolls_back_update(): void
    {
        $id = $this->hu18CreateTicket();

        $before = $this->hu18ReadTicket($id);

        // Preparar una auditoria existente para provocar
        // un conflicto real al ejecutar transaction->create.
        $audit = $this->firestore
            ->collection('audit_logs')
            ->newDocument();

        $this->documents[] = $audit;

        $existingAudit = [
            'action' => 'test_conflict',
            'resourceType' => 'ticketTypes',
            'resourceId' => $id . ':general',
            'eventId' => $id,
        ];

        $audit->create($existingAudit);

        $auditCollection = \Mockery::mock(
            \Google\Cloud\Firestore\CollectionReference::class
        );

        $auditCollection
            ->shouldReceive('newDocument')
            ->once()
            ->andReturn($audit);

        // Las lecturas y transacciones se ejecutan
        // sobre la instancia real del emulador.
        $firestore = \Mockery::mock(
            \Google\Cloud\Firestore\FirestoreClient::class
        );

        $firestore
            ->shouldReceive('collection')
            ->with('audit_logs')
            ->once()
            ->andReturn($auditCollection);

        foreach (['users', 'events'] as $collection) {
            $firestore
                ->shouldReceive('collection')
                ->with($collection)
                ->once()
                ->andReturn(
                    $this->firestore
                        ->collection($collection)
                );
        }

        $firestore
            ->shouldReceive('runTransaction')
            ->once()
            ->andReturnUsing(
                function ($callback) {
                    return $this->firestore
                        ->runTransaction($callback);
                }
            );

        $request = \Illuminate\Http\Request::create(
            $this->hu18UpdateUrl($id),
            'PATCH',
            ['capacity' => 200]
        );

        $request->attributes->set(
            'firebase_uid',
            $this->sellerId
        );

        $request->attributes->set(
            'firebase_role',
            'seller'
        );

        $response = app(
            \App\Http\Controllers\Api\SellerTicketTypeUpdateController::class
        )->update(
            $request,
            $id,
            'general',
            $firestore
        );

        $this->assertSame(
            500,
            $response->getStatusCode()
        );

        // La actualizacion de capacidad debe revertirse.
        $this->assertEquals(
            $before,
            $this->hu18ReadTicket($id)
        );

        // La auditoria original tampoco debe modificarse.
        $this->assertEquals(
            $existingAudit,
            $audit->snapshot()->data()
        );

        $this->assertCount(
            1,
            $this->hu18Audits($id)
        );
    }

    protected function tearDown(): void
    {
        try {
            if (
                $this->firestore !== null &&
                app()->environment('testing') &&
                getenv('FIRESTORE_EMULATOR_HOST') ===
                    '127.0.0.1:8080' &&
                getenv('GOOGLE_CLOUD_PROJECT') ===
                    'demo-bluepass-hu04'
            ) {
                // Eliminar únicamente auditorías de esta prueba.
                foreach ($this->resources as $id => $resource) {
                    foreach (
                        $this->firestore
                            ->collection('audit_logs')
                            ->where('resourceId', '=', $id)
                            ->documents() as $audit
                    ) {
                        $data = $audit->data();

                        if (
                            ($data['resourceType'] ?? null)
                                === $resource &&
                            str_starts_with(
                                $id,
                                $this->prefix . '-'
                            )
                        ) {
                            $audit->reference()->delete();
                        }
                    }
                }

                // Eliminar únicamente documentos creados.
                foreach (
                    array_reverse($this->documents)
                    as $document
                ) {
                    $document->delete();
                }
            }
        } finally {
            parent::tearDown();
        }
    }
}
