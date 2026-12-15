<?php

namespace Tests\Feature;

use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Kreait\Firebase\Auth\UserRecord;
use Kreait\Firebase\Contract\Auth;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\UnencryptedToken;
use Mockery;
use Tests\TestCase;

class AdminEventDirectoryTest extends TestCase
{
    private FirestoreClient $firestore;

    private array $documents = [];

    private string $adminId;

    private string $sellerId;

    private string $prefix;

    protected function setUp(): void
    {
        parent::setUp();

        // Ejecutar exclusivamente en Firestore Emulator.
        if (
            getenv('FIRESTORE_EMULATOR_HOST') !== '127.0.0.1:8080' ||
            getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-bluepass-hu04'
        ) {
            $this->fail(
                'Estas pruebas requieren Firestore Emulator.'
            );
        }

        $this->firestore = new FirestoreClient([
            'projectId' => 'demo-bluepass-hu04',
            'transport' => 'rest',
        ]);

        $this->app->instance(
            FirestoreClient::class,
            $this->firestore
        );

        $this->app->instance(
            Auth::class,
            Mockery::mock(Auth::class)
        );

        $this->prefix = 'admin-events-' .
            bin2hex(random_bytes(8));

        $this->adminId = $this->createUser('admin');

        $this->sellerId = $this->createUser('seller');
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->firestore)) {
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

    private function createUser(
        string $role,
        string $status = 'active',
        array $changes = []
    ): string {
        $id = $this->prefix . '-user-' .
            bin2hex(random_bytes(6));

        $reference = $this->firestore
            ->collection('users')
            ->document($id);

        $this->documents[] = $reference;

        $now = new Timestamp(new DateTimeImmutable());

        $reference->create(array_merge([
            'name' => 'Usuario ' . $this->prefix,
            'email' => $id . '@example.com',
            'authSubject' => $id,
            'role' => $role,
            'status' => $status,
            'createdAt' => $now,
            'updatedAt' => $now,
        ], $changes));

        return $id;
    }

    private function createEvent(
        ?string $sellerId = null,
        array $changes = []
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
            'description' => 'Evento administrativo de prueba.',
            'category' => 'Musica',
            'venue' => 'Recinto de prueba',
            'timezone' => 'America/Mexico_City',
            'status' => 'published',
            'visibility' => 'public',
            'imageUrl' => null,
            'date' => new Timestamp(
                $now->modify('+10 days')
            ),
            'endAt' => new Timestamp(
                $now->modify('+10 days +4 hours')
            ),
            'createdAt' => new Timestamp($now),
            'updatedAt' => new Timestamp($now),
        ], $changes));

        return $id;
    }

    private function authenticate(
        ?string $uid = null,
        bool $disabled = false,
        bool $emailVerified = true
    ): void {
        $uid ??= $this->adminId;

        $token = Mockery::mock(UnencryptedToken::class);

        $token->shouldReceive('claims')
            ->andReturn(
                new DataSet([
                    'sub' => $uid,
                    'auth_time' => time() - 60,
                ], '')
            );

        $user = UserRecord::fromResponseData([
            'localId' => $uid,
            'email' => $uid . '@example.com',
            'emailVerified' => $emailVerified,
            'disabled' => $disabled,
            'createdAt' => '2026-11-12T12:00:00Z',
        ]);

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->with('admin-events-test-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(Auth::class, $auth);

        $this->withToken('admin-events-test-token');
    }

    private function directoryUrl(
        array $filters = []
    ): string {
        return '/api/admin/events?' .
            http_build_query($filters);
    }

    private function sellerUrl(
        ?string $sellerId = null,
        array $filters = []
    ): string {
        $sellerId ??= $this->sellerId;

        return "/api/admin/sellers/$sellerId/events?" .
            http_build_query($filters);
    }

    public function test_admin_can_consult_events(): void
    {
        $this->authenticate();

        $eventId = $this->createEvent();

        $response = $this->getJson(
            $this->directoryUrl([
                'search' => $this->prefix,
            ])
        )->assertStatus(200);

        $this->assertContains(
            $eventId,
            array_column(
                $response->json('events'),
                'id'
            )
        );
    }

    public function test_directory_includes_all_event_statuses(): void
    {
        $this->authenticate();

        $expected = [];

        foreach ([
            'draft',
            'published',
            'cancelled',
            'unpublished',
        ] as $status) {
            $expected[] = $this->createEvent(
                changes: [
                    'status' => $status,
                ]
            );
        }

        $response = $this->getJson(
            $this->sellerUrl()
        )->assertStatus(200)
            ->assertJsonPath('count', 4);

        $received = array_column(
            $response->json('events'),
            'id'
        );

        sort($expected);
        sort($received);

        $this->assertSame($expected, $received);
    }

    public function test_private_events_are_visible_to_admin(): void
    {
        $this->authenticate();

        $eventId = $this->createEvent(
            changes: [
                'visibility' => 'private',
            ]
        );

        $this->getJson($this->sellerUrl())
            ->assertStatus(200)
            ->assertJsonPath('events.0.id', $eventId)
            ->assertJsonPath(
                'events.0.visibility',
                'private'
            );
    }

    public function test_finished_events_are_included(): void
    {
        $this->authenticate();

        $now = new DateTimeImmutable();

        $eventId = $this->createEvent(
            changes: [
                'date' => new Timestamp(
                    $now->modify('-10 days')
                ),
                'endAt' => new Timestamp(
                    $now->modify('-9 days')
                ),
            ]
        );

        $this->getJson($this->sellerUrl())
            ->assertStatus(200)
            ->assertJsonPath('events.0.id', $eventId);
    }

    public function test_suspended_seller_events_are_visible(): void
    {
        $this->authenticate();

        $sellerId = $this->createUser(
            'seller',
            'suspended'
        );

        $eventId = $this->createEvent($sellerId);

        $this->getJson($this->sellerUrl($sellerId))
            ->assertStatus(200)
            ->assertJsonPath('seller.status', 'suspended')
            ->assertJsonPath('events.0.id', $eventId)
            ->assertJsonPath(
                'events.0.seller.status',
                'suspended'
            );
    }

    public function test_inactive_seller_events_are_visible(): void
    {
        $this->authenticate();

        $sellerId = $this->createUser(
            'seller',
            'inactive'
        );

        $eventId = $this->createEvent($sellerId);

        $this->getJson($this->sellerUrl($sellerId))
            ->assertStatus(200)
            ->assertJsonPath('seller.status', 'inactive')
            ->assertJsonPath('events.0.id', $eventId);
    }

    public function test_seller_directory_excludes_other_events(): void
    {
        $this->authenticate();

        $own = $this->createEvent();

        $otherSeller = $this->createUser('seller');

        $other = $this->createEvent($otherSeller);

        $response = $this->getJson(
            $this->sellerUrl()
        )->assertStatus(200)
            ->assertJsonPath('count', 1);

        $ids = array_column(
            $response->json('events'),
            'id'
        );

        $this->assertContains($own, $ids);

        $this->assertNotContains($other, $ids);
    }

    public function test_directory_can_filter_by_seller(): void
    {
        $this->authenticate();

        $eventId = $this->createEvent();

        $this->createEvent(
            $this->createUser('seller')
        );

        $this->getJson(
            $this->directoryUrl([
                'sellerId' => $this->sellerId,
            ])
        )->assertStatus(200)
            ->assertJsonPath('count', 1)
            ->assertJsonPath('events.0.id', $eventId);
    }

    public function test_directory_can_filter_by_status(): void
    {
        $this->authenticate();

        $draft = $this->createEvent(
            changes: [
                'status' => 'draft',
            ]
        );

        $this->createEvent(
            changes: [
                'status' => 'published',
            ]
        );

        $this->getJson(
            $this->directoryUrl([
                'sellerId' => $this->sellerId,
                'status' => 'draft',
            ])
        )->assertStatus(200)
            ->assertJsonPath('count', 1)
            ->assertJsonPath('events.0.id', $draft);
    }

    public function test_directory_can_filter_unpublished_events(): void
    {
        $this->authenticate();

        $unpublished = $this->createEvent(
            changes: [
                'status' => 'unpublished',
            ]
        );

        foreach (['draft', 'published', 'cancelled'] as $status) {
            $this->createEvent(
                changes: [
                    'status' => $status,
                ]
            );
        }

        $this->getJson(
            $this->directoryUrl([
                'search' => $this->prefix,
                'status' => 'unpublished',
            ])
        )->assertStatus(200)
            ->assertJsonPath('count', 1)
            ->assertJsonPath('events.0.id', $unpublished)
            ->assertJsonPath('events.0.status', 'unpublished');
    }

    public function test_seller_directory_can_filter_unpublished_events(): void
    {
        $this->authenticate();

        $unpublished = $this->createEvent(
            changes: [
                'status' => 'unpublished',
                'visibility' => 'private',
            ]
        );

        foreach (['draft', 'published', 'cancelled'] as $status) {
            $this->createEvent(
                changes: [
                    'status' => $status,
                ]
            );
        }

        $otherSeller = $this->createUser('seller');

        $this->createEvent(
            $otherSeller,
            [
                'status' => 'unpublished',
            ]
        );

        $this->getJson(
            $this->sellerUrl(filters: [
                'status' => 'unpublished',
            ])
        )->assertStatus(200)
            ->assertJsonPath('count', 1)
            ->assertJsonPath('events.0.id', $unpublished)
            ->assertJsonPath('events.0.status', 'unpublished')
            ->assertJsonPath('events.0.visibility', 'private');
    }

    public function test_search_matches_event_name(): void
    {
        $this->authenticate();

        $name = 'Concierto especial ' . $this->prefix;

        $eventId = $this->createEvent(
            changes: [
                'name' => $name,
            ]
        );

        $this->getJson(
            $this->sellerUrl(filters: [
                'search' => strtoupper($name),
            ])
        )->assertStatus(200)
            ->assertJsonPath('count', 1)
            ->assertJsonPath('events.0.id', $eventId);
    }

    public function test_search_matches_seller_name(): void
    {
        $this->authenticate();

        $name = 'Organizador ' . $this->prefix;

        $sellerId = $this->createUser(
            'seller',
            changes: [
                'name' => $name,
            ]
        );

        $eventId = $this->createEvent($sellerId);

        $this->getJson(
            $this->sellerUrl($sellerId, [
                'search' => strtoupper($name),
            ])
        )->assertStatus(200)
            ->assertJsonPath('events.0.id', $eventId);
    }

    public function test_search_matches_venue(): void
    {
        $this->authenticate();

        $venue = 'Auditorio ' . $this->prefix;

        $eventId = $this->createEvent(
            changes: [
                'venue' => $venue,
            ]
        );

        $this->getJson(
            $this->sellerUrl(filters: [
                'search' => $venue,
            ])
        )->assertStatus(200)
            ->assertJsonPath('events.0.id', $eventId);
    }

    public function test_empty_seller_directory_is_valid(): void
    {
        $this->authenticate();

        $this->getJson($this->sellerUrl())
            ->assertStatus(200)
            ->assertJsonPath('count', 0)
            ->assertJsonPath('events', [])
            ->assertJsonPath(
                'pagination.hasNextPage',
                false
            );
    }

    public function test_search_without_matches_returns_empty(): void
    {
        $this->authenticate();

        $this->createEvent();

        $this->getJson(
            $this->sellerUrl(filters: [
                'search' => 'missing-' .
                    bin2hex(random_bytes(8)),
            ])
        )->assertStatus(200)
            ->assertJsonPath('count', 0)
            ->assertJsonPath('events', []);
    }

    public function test_pagination_returns_all_events_without_duplicates(): void
    {
        $this->authenticate();

        $expected = [];

        for ($i = 0; $i < 5; $i++) {
            $expected[] = $this->createEvent();
        }

        $received = [];
        $cursor = null;
        $finished = false;

        for ($page = 0; $page < 10; $page++) {
            $filters = [
                'limit' => 2,
            ];

            if ($cursor !== null) {
                $filters['cursor'] = $cursor;
            }

            $body = $this->getJson(
                $this->sellerUrl(filters: $filters)
            )->assertStatus(200)->json();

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

            $nextCursor =
                $body['pagination']['nextCursor'];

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

    public function test_missing_seller_returns_404(): void
    {
        $this->authenticate();

        $this->getJson(
            $this->sellerUrl(
                'missing-' . bin2hex(random_bytes(8))
            )
        )->assertStatus(404);
    }

    public function test_customer_is_not_a_valid_seller(): void
    {
        $this->authenticate();

        $customer = $this->createUser('customer');

        $this->getJson(
            $this->sellerUrl($customer)
        )->assertStatus(404);
    }

    public function test_seller_filter_cannot_be_overridden(): void
    {
        $this->authenticate();

        $this->getJson(
            $this->sellerUrl(filters: [
                'sellerId' => $this->createUser('seller'),
            ])
        )->assertStatus(422);
    }

    public function test_invalid_status_is_rejected(): void
    {
        $this->authenticate();

        $this->getJson(
            $this->directoryUrl([
                'status' => 'unknown',
            ])
        )->assertStatus(422)
            ->assertJsonValidationErrors(['status']);
    }

    public function test_invalid_limit_is_rejected(): void
    {
        $this->authenticate();

        foreach ([0, 51, -1] as $limit) {
            $this->getJson(
                $this->sellerUrl(filters: [
                    'limit' => $limit,
                ])
            )->assertStatus(422);
        }
    }

    public function test_unknown_parameter_is_rejected(): void
    {
        $this->authenticate();

        $this->getJson(
            $this->directoryUrl([
                'includeSecrets' => 'true',
            ])
        )->assertStatus(422);
    }

    public function test_missing_cursor_is_rejected(): void
    {
        $this->authenticate();

        $this->getJson(
            $this->sellerUrl(filters: [
                'cursor' => 'missing-cursor',
            ])
        )->assertStatus(422);
    }

    public function test_cursor_from_other_seller_is_rejected(): void
    {
        $this->authenticate();

        $other = $this->createEvent(
            $this->createUser('seller')
        );

        $this->getJson(
            $this->sellerUrl(filters: [
                'cursor' => $other,
            ])
        )->assertStatus(422);
    }

    public function test_sensitive_fields_are_not_exposed(): void
    {
        $this->authenticate();

        $sellerId = $this->createUser(
            'seller',
            changes: [
                'secret' => 'private-test-value',
                'token' => 'private-test-token',
            ]
        );

        $this->createEvent(
            $sellerId,
            [
                'internalSecret' => 'private-event-value',
                'imagePath' => 'private/local/file',
            ]
        );

        $response = $this->getJson(
            $this->sellerUrl($sellerId)
        )->assertStatus(200);

        $event = $response->json('events.0');
        $seller = $response->json('seller');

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
            $seller
        );

        $this->assertArrayNotHasKey(
            'token',
            $seller
        );

        $this->assertArrayNotHasKey(
            'email',
            $seller
        );
    }

    public function test_guest_cannot_access_admin_events(): void
    {
        $this->getJson('/api/admin/events')
            ->assertStatus(401);

        $this->getJson($this->sellerUrl())
            ->assertStatus(401);
    }

    public function test_customer_cannot_access_admin_events(): void
    {
        $this->authenticate(
            $this->createUser('customer')
        );

        $this->getJson('/api/admin/events')
            ->assertStatus(403);

        $this->getJson($this->sellerUrl())
            ->assertStatus(403);
    }

    public function test_seller_cannot_access_admin_events(): void
    {
        $this->authenticate($this->sellerId);

        $this->getJson('/api/admin/events')
            ->assertStatus(403);

        $this->getJson($this->sellerUrl())
            ->assertStatus(403);
    }

    public function test_staff_cannot_access_admin_events(): void
    {
        $this->authenticate(
            $this->createUser('staff')
        );

        $this->getJson('/api/admin/events')
            ->assertStatus(403);

        $this->getJson($this->sellerUrl())
            ->assertStatus(403);
    }

    public function test_suspended_admin_is_rejected(): void
    {
        $this->authenticate(
            $this->createUser(
                'admin',
                'suspended'
            )
        );

        $this->getJson('/api/admin/events')
            ->assertStatus(403);

        $this->getJson($this->sellerUrl())
            ->assertStatus(403);
    }

    public function test_disabled_admin_is_rejected(): void
    {
        $this->authenticate(disabled: true);

        $this->getJson('/api/admin/events')
            ->assertStatus(403);
    }

    public function test_unverified_admin_is_rejected(): void
    {
        $this->authenticate(emailVerified: false);

        $this->getJson('/api/admin/events')
            ->assertStatus(403);
    }

    public function test_response_disables_cache(): void
    {
        $this->authenticate();

        $response = $this->getJson(
            $this->sellerUrl()
        )->assertStatus(200);

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get('Cache-Control')
        );
    }
}