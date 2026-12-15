<?php

namespace Tests\Feature;

use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Storage\Bucket;
use Google\Cloud\Storage\StorageObject;
use Kreait\Firebase\Auth\UserRecord;
use Kreait\Firebase\Contract\Auth;
use Kreait\Firebase\Contract\Storage;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\UnencryptedToken;
use Mockery;
use Tests\TestCase;

class PrivateEventIntegrationTest extends TestCase
{
    private ?FirestoreClient $firestore = null;

    private array $documents = [];

    private string $prefix;

    private string $sellerId;

    private string $otherSellerId;

    private string $adminId;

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

        $this->app->instance(
            Auth::class,
            Mockery::mock(Auth::class)
        );

        // Evitar cualquier conexión con Storage real.
        $this->app->instance(
            Storage::class,
            Mockery::mock(Storage::class)
        );

        $this->prefix = 'hu17-private-' .
            bin2hex(random_bytes(8));

        $this->sellerId = $this->createUser('seller');

        $this->otherSellerId = $this->createUser('seller');

        $this->adminId = $this->createUser('admin');
    }

    private function createUser(
        string $role,
        string $status = 'active',
        array $extra = []
    ): string {
        $id = $this->prefix . '-user-' .
            bin2hex(random_bytes(6));

        $reference = $this->firestore
            ->collection('users')
            ->document($id);

        $this->documents[] = $reference;

        $reference->create(array_merge([
            'name' => 'Usuario HU17',
            'email' => $id . '@example.com',
            'authSubject' => $id,
            'role' => $role,
            'status' => $status,
            'createdAt' => new Timestamp(
                new DateTimeImmutable()
            ),
            'updatedAt' => new Timestamp(
                new DateTimeImmutable()
            ),
        ], $extra));

        return $id;
    }

    private function createEvent(
        string $status = 'draft',
        ?string $sellerId = null,
        array $extra = []
    ): string {
        $sellerId ??= $this->sellerId;

        $id = $this->prefix . '-event-' .
            bin2hex(random_bytes(6));

        $reference = $this->firestore
            ->collection('events')
            ->document($id);

        $this->documents[] = $reference;

        $now = new DateTimeImmutable();

        $reference->create(array_merge([
            'sellerId' => $sellerId,
            'name' => 'Festival ' . $this->prefix,
            'description' => 'Evento privado de prueba HU17.',
            'category' => 'Música',
            'venue' => 'Auditorio de prueba',
            'timezone' => 'America/Mexico_City',
            'status' => $status,
            'visibility' => 'public',
            'isPrivate' => false,
            'imageUrl' => null,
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

    private function authenticate(
        string $uid,
        bool $disabled = false,
        bool $emailVerified = true
    ): void {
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
            'emailVerified' => $emailVerified,
            'disabled' => $disabled,
            'createdAt' => '2026-12-01T12:00:00Z',
        ]);

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->with('hu17-test-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(Auth::class, $auth);

        $this->withToken('hu17-test-token');
    }

    public function test_seller_lists_only_own_events_in_all_states(): void
    {
        $expected = [];

        foreach ([
            'draft',
            'published',
            'unpublished',
            'cancelled',
        ] as $status) {
            $expected[] = $this->createEvent($status);

            $this->createEvent(
                $status,
                $this->otherSellerId
            );
        }

        $this->authenticate($this->sellerId);

        $response = $this->getJson('/api/seller/events')
            ->assertOk()
            ->assertJsonPath('count', 4);

        $received = array_column(
            $response->json('events'),
            'id'
        );

        sort($expected);
        sort($received);

        $this->assertSame($expected, $received);

        foreach ($response->json('events') as $event) {
            $this->assertSame(
                $this->sellerId,
                $event['sellerId']
            );
        }
    }

    public function test_seller_can_consult_own_event_in_all_states(): void
    {
        $this->authenticate($this->sellerId);

        foreach ([
            'draft',
            'published',
            'unpublished',
            'cancelled',
        ] as $status) {
            $id = $this->createEvent($status);

            $this->getJson('/api/seller/events/' . $id)
                ->assertOk()
                ->assertJsonPath('event.id', $id)
                ->assertJsonPath('event.status', $status)
                ->assertJsonPath(
                    'event.sellerId',
                    $this->sellerId
                );
        }
    }

    public function test_seller_can_consult_private_published_event(): void
    {
        $id = $this->createEvent(
            'published',
            extra: [
                'visibility' => 'private',
                'isPrivate' => true,
            ]
        );

        $this->authenticate($this->sellerId);

        $this->getJson('/api/seller/events/' . $id)
            ->assertOk()
            ->assertJsonPath('event.isPrivate', true)
            ->assertJsonPath('event.visibility', 'private');
    }

    public function test_seller_cannot_consult_another_sellers_events(): void
    {
        $this->authenticate($this->sellerId);

        foreach ([
            'draft',
            'published',
            'unpublished',
            'cancelled',
        ] as $status) {
            $id = $this->createEvent(
                $status,
                $this->otherSellerId
            );

            $this->getJson('/api/seller/events/' . $id)
                ->assertStatus(404);
        }
    }

    public function test_admin_can_consult_any_event_in_all_states(): void
    {
        $this->authenticate($this->adminId);

        foreach ([
            'draft',
            'published',
            'unpublished',
            'cancelled',
        ] as $status) {
            $id = $this->createEvent(
                $status,
                $this->otherSellerId
            );

            $this->getJson('/api/admin/events/' . $id)
                ->assertOk()
                ->assertJsonPath('event.id', $id)
                ->assertJsonPath('event.status', $status)
                ->assertJsonPath(
                    'event.sellerId',
                    $this->otherSellerId
                )
                ->assertJsonPath(
                    'event.seller.id',
                    $this->otherSellerId
                );
        }
    }

    public function test_admin_can_consult_suspended_sellers_event(): void
    {
        $seller = $this->createUser(
            'seller',
            'suspended'
        );

        $id = $this->createEvent(
            'cancelled',
            $seller
        );

        $this->authenticate($this->adminId);

        $this->getJson('/api/admin/events/' . $id)
            ->assertOk()
            ->assertJsonPath('event.id', $id)
            ->assertJsonPath(
                'event.seller.status',
                'suspended'
            );
    }

    public function test_seller_can_filter_events_by_status(): void
    {
        $id = $this->createEvent('cancelled');

        $this->createEvent('draft');
        $this->createEvent('published');
        $this->createEvent('unpublished');

        $this->createEvent(
            'cancelled',
            $this->otherSellerId
        );

        $this->authenticate($this->sellerId);

        $this->getJson(
            '/api/seller/events?status=cancelled'
        )
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('events.0.id', $id);
    }

    public function test_seller_can_filter_by_category_and_search(): void
    {
        $id = $this->createEvent(
            'draft',
            extra: [
                'name' => 'Festival especial',
                'category' => 'Música',
            ]
        );

        $this->createEvent(
            'draft',
            extra: [
                'name' => 'Festival especial',
                'category' => 'Teatro',
            ]
        );

        $this->createEvent(
            'draft',
            extra: [
                'name' => 'Concierto diferente',
                'category' => 'Música',
            ]
        );

        $this->authenticate($this->sellerId);

        $query = http_build_query([
            'category' => 'MÚSICA',
            'search' => 'FESTIVAL ESPECIAL',
            'status' => 'draft',
        ]);

        $this->getJson('/api/seller/events?' . $query)
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('events.0.id', $id);
    }

    public function test_seller_cannot_override_owner_filter(): void
    {
        $this->authenticate($this->sellerId);

        $this->getJson(
            '/api/seller/events?sellerId=' .
            $this->otherSellerId
        )->assertStatus(422);
    }

    public function test_seller_cannot_use_another_sellers_cursor(): void
    {
        $id = $this->createEvent(
            'draft',
            $this->otherSellerId
        );

        $this->authenticate($this->sellerId);

        $this->getJson(
            '/api/seller/events?cursor=' . $id
        )->assertStatus(422);
    }

    public function test_invalid_filters_are_rejected(): void
    {
        $this->authenticate($this->sellerId);

        foreach ([
            'status=invalid',
            'limit=0',
            'limit=51',
            'search=x',
            'category=x',
            'cursor=missing-event',
            'unknown=true',
        ] as $query) {
            $this->getJson(
                '/api/seller/events?' . $query
            )->assertStatus(422);
        }
    }

    public function test_empty_seller_list_is_valid(): void
    {
        $this->authenticate($this->sellerId);

        $this->createEvent(
            'published',
            $this->otherSellerId
        );

        $this->getJson('/api/seller/events')
            ->assertOk()
            ->assertJsonPath('count', 0)
            ->assertJsonPath('events', [])
            ->assertJsonPath(
                'pagination.hasNextPage',
                false
            );
    }

    public function test_pagination_has_no_duplicates(): void
    {
        $expected = [];

        for ($i = 0; $i < 5; $i++) {
            $expected[] = $this->createEvent();
        }

        $this->authenticate($this->sellerId);

        $received = [];
        $cursor = null;
        $finished = false;

        for ($page = 0; $page < 10; $page++) {
            $filters = ['limit' => 2];

            if ($cursor !== null) {
                $filters['cursor'] = $cursor;
            }

            $body = $this->getJson(
                '/api/seller/events?' .
                http_build_query($filters)
            )->assertOk()->json();

            $this->assertLessThanOrEqual(
                2,
                count($body['events'])
            );

            foreach ($body['events'] as $event) {
                $this->assertNotContains(
                    $event['id'],
                    $received
                );

                $received[] = $event['id'];
            }

            if (!$body['pagination']['hasNextPage']) {
                $finished = true;

                break;
            }

            $nextCursor = $body['pagination']['nextCursor'];

            $this->assertNotNull($nextCursor);

            $this->assertNotSame(
                $cursor,
                $nextCursor
            );

            $cursor = $nextCursor;
        }

        $this->assertTrue($finished);

        sort($expected);
        sort($received);

        $this->assertSame($expected, $received);
    }

    public function test_guest_cannot_access_private_events(): void
    {
        $id = $this->createEvent();

        $this->getJson('/api/seller/events')
            ->assertStatus(401);

        $this->getJson('/api/seller/events/' . $id)
            ->assertStatus(401);

        $this->getJson('/api/admin/events/' . $id)
            ->assertStatus(401);
    }

    public function test_customer_cannot_access_private_events(): void
    {
        $id = $this->createEvent();

        $this->authenticate(
            $this->createUser('customer')
        );

        $this->getJson('/api/seller/events')
            ->assertStatus(403);

        $this->getJson('/api/seller/events/' . $id)
            ->assertStatus(403);

        $this->getJson('/api/admin/events/' . $id)
            ->assertStatus(403);
    }

    public function test_staff_cannot_access_private_events(): void
    {
        $id = $this->createEvent();

        $this->authenticate(
            $this->createUser('staff')
        );

        $this->getJson('/api/seller/events')
            ->assertStatus(403);

        $this->getJson('/api/seller/events/' . $id)
            ->assertStatus(403);

        $this->getJson('/api/admin/events/' . $id)
            ->assertStatus(403);
    }

    public function test_seller_cannot_access_admin_detail(): void
    {
        $id = $this->createEvent();

        $this->authenticate($this->sellerId);

        $this->getJson('/api/admin/events/' . $id)
            ->assertStatus(403);
    }

    public function test_admin_cannot_access_exclusive_seller_routes(): void
    {
        $id = $this->createEvent();

        $this->authenticate($this->adminId);

        $this->getJson('/api/seller/events')
            ->assertStatus(403);

        $this->getJson('/api/seller/events/' . $id)
            ->assertStatus(403);
    }

    public function test_suspended_seller_is_rejected(): void
    {
        $seller = $this->createUser(
            'seller',
            'suspended'
        );

        $id = $this->createEvent('draft', $seller);

        $this->authenticate($seller);

        $this->getJson('/api/seller/events')
            ->assertStatus(403);

        $this->getJson('/api/seller/events/' . $id)
            ->assertStatus(403);
    }

    public function test_suspended_admin_is_rejected(): void
    {
        $id = $this->createEvent();

        $admin = $this->createUser(
            'admin',
            'suspended'
        );

        $this->authenticate($admin);

        $this->getJson('/api/admin/events/' . $id)
            ->assertStatus(403);
    }

    public function test_disabled_seller_is_rejected(): void
    {
        $this->authenticate(
            $this->sellerId,
            disabled: true
        );

        $this->getJson('/api/seller/events')
            ->assertStatus(403);
    }

    public function test_unverified_seller_is_rejected(): void
    {
        $this->authenticate(
            $this->sellerId,
            emailVerified: false
        );

        $this->getJson('/api/seller/events')
            ->assertStatus(403);
    }

    public function test_missing_event_returns_404(): void
    {
        $this->authenticate($this->sellerId);

        $this->getJson(
            '/api/seller/events/' .
            $this->prefix . '-missing'
        )->assertStatus(404);
    }

    public function test_unknown_event_status_is_not_exposed(): void
    {
        $id = $this->createEvent('unknown');

        $this->authenticate($this->sellerId);

        $this->getJson('/api/seller/events')
            ->assertOk()
            ->assertJsonPath('count', 0);

        $this->getJson('/api/seller/events/' . $id)
            ->assertStatus(404);
    }

    public function test_sensitive_fields_are_not_exposed(): void
    {
        $seller = $this->createUser(
            'seller',
            extra: [
                'secret' => 'private-test-secret',
                'token' => 'private-test-token',
            ]
        );

        $id = $this->createEvent(
            'draft',
            $seller,
            [
                'internalSecret' => 'event-secret',
                'imagePath' => 'private/internal/file',
            ]
        );

        $this->authenticate($this->adminId);

        $event = $this->getJson(
            '/api/admin/events/' . $id
        )->assertOk()->json('event');

        $this->assertArrayNotHasKey(
            'internalSecret',
            $event
        );

        $this->assertArrayNotHasKey(
            'imagePath',
            $event
        );

        $this->assertArrayNotHasKey(
            'secret',
            $event['seller']
        );

        $this->assertArrayNotHasKey(
            'token',
            $event['seller']
        );

        $this->assertArrayNotHasKey(
            'email',
            $event['seller']
        );
    }

    public function test_private_responses_disable_cache(): void
    {
        $id = $this->createEvent();

        $this->authenticate($this->sellerId);

        foreach ([
            '/api/seller/events',
            '/api/seller/events/' . $id,
        ] as $url) {
            $response = $this->getJson($url)
                ->assertOk();

            $cache = $response->headers->get(
                'Cache-Control'
            );

            $this->assertStringContainsString(
                'private',
                $cache
            );

            $this->assertStringContainsString(
                'no-store',
                $cache
            );
        }
    }

    public function test_public_catalog_excludes_nonpublished_events(): void
    {
        $excluded = [];

        foreach ([
            'draft',
            'unpublished',
            'cancelled',
        ] as $status) {
            $id = $this->createEvent($status);

            $excluded[] = $id;

            $this->getJson('/api/events/' . $id)
                ->assertStatus(404);
        }

        $published = $this->createEvent('published');

        $this->getJson('/api/events/' . $published)
            ->assertOk();

        $response = $this->getJson(
            '/api/events?' . http_build_query([
                'search' => $this->prefix,
            ])
        )->assertOk();

        $ids = array_column(
            $response->json('events'),
            'id'
        );

        $this->assertContains($published, $ids);

        foreach ($excluded as $id) {
            $this->assertNotContains($id, $ids);
        }
    }

    public function test_public_detail_excludes_private_published_event(): void
    {
        $id = $this->createEvent(
            'published',
            extra: [
                'visibility' => 'private',
                'isPrivate' => true,
            ]
        );

        $this->getJson('/api/events/' . $id)
            ->assertStatus(404);
    }

    public function test_private_cover_can_be_downloaded_by_owner(): void
    {
        $id = $this->createEvent('draft');

        $path = 'events/' . $id .
            '/cover/hu17-test.png';

        $this->firestore
            ->collection('events')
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
            ]);

        $contents = 'private-image-test-content';

        $object = Mockery::mock(StorageObject::class);

        $object->shouldReceive('downloadAsString')
            ->once()
            ->andReturn($contents);

        $bucket = Mockery::mock(Bucket::class);

        $bucket->shouldReceive('object')
            ->once()
            ->with($path)
            ->andReturn($object);

        $storage = Mockery::mock(Storage::class);

        $storage->shouldReceive('getBucket')
            ->once()
            ->andReturn($bucket);

        $this->app->instance(Storage::class, $storage);

        $this->authenticate($this->sellerId);

        $url = '/api/events/' . $id . '/images/cover';

        $this->getJson('/api/seller/events/' . $id)
            ->assertOk()
            ->assertJsonPath('event.imageUrl', $url);

        $response = $this->get($url)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');

        $this->assertSame(
            $contents,
            $response->getContent()
        );
    }

    public function test_other_seller_cannot_download_private_cover(): void
    {
        $id = $this->createEvent(
            'draft',
            $this->otherSellerId
        );

        $storage = Mockery::mock(Storage::class);

        $storage->shouldNotReceive('getBucket');

        $this->app->instance(Storage::class, $storage);

        $this->authenticate($this->sellerId);

        $this->getJson(
            '/api/events/' . $id . '/images/cover'
        )->assertStatus(403);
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
