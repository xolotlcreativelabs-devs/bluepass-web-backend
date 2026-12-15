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

class SellerDirectoryIntegrationTest extends TestCase
{
    private FirestoreClient $firestore;

    private string $prefix;

    private string $sellerId;

    private string $otherSellerId;

    private string $adminId;

    private string $staffId;

    private string $customerId;

    private array $documents = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (
            getenv('FIRESTORE_EMULATOR_HOST')
                !== '127.0.0.1:8080' ||
            getenv('GOOGLE_CLOUD_PROJECT')
                !== 'demo-bluepass-hu04'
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

        $this->prefix = 'seller-directory-' .
            bin2hex(random_bytes(8));

        $this->sellerId = $this->createUser('seller');
        $this->otherSellerId = $this->createUser('seller');
        $this->adminId = $this->createUser('admin');
        $this->staffId = $this->createUser('staff');
        $this->customerId = $this->createUser('customer');
    }

    private function newId(): string
    {
        return $this->prefix . '-' .
            bin2hex(random_bytes(6));
    }

    private function timestamp(
        string $date = 'now'
    ): Timestamp {
        return new Timestamp(
            new DateTimeImmutable($date)
        );
    }

    private function createDocument(
        $collection,
        array $data,
        ?string $id = null
    ): string {
        $id ??= $this->newId();

        if (is_string($collection)) {
            $collection = $this->firestore
                ->collection($collection);
        }

        $reference = $collection->document($id);

        $reference->create($data);

        $this->documents[] = $reference;

        return $id;
    }

    private function createUser(
        string $role,
        array $overrides = []
    ): string {
        $id = $this->newId();

        return $this->createDocument(
            'users',
            array_replace([
                'authSubject' => $id,
                'name' => 'Usuario de prueba',
                'email' => $id . '@example.com',
                'role' => $role,
                'status' => 'active',
                'privateData' => 'PRIVATE_USER_DATA',
                'createdAt' => $this->timestamp(),
                'updatedAt' => $this->timestamp(),
            ], $overrides),
            $id
        );
    }

    private function userRef(string $uid)
    {
        return $this->firestore
            ->collection('users')
            ->document($uid);
    }

    private function eventRef(string $eventId)
    {
        return $this->firestore
            ->collection('events')
            ->document($eventId);
    }

    private function createEvent(
        ?string $sellerId = null,
        array $overrides = []
    ): string {
        return $this->createDocument(
            'events',
            array_replace([
                'sellerId' =>
                    $sellerId ?? $this->sellerId,
                'name' => 'Evento de prueba',
                'description' => 'Descripción pública.',
                'category' => 'Música',
                'venue' => 'Auditorio',
                'timezone' => 'America/Mexico_City',
                'status' => 'published',
                'visibility' => 'public',
                'isPrivate' => false,
                'date' => $this->timestamp('-3 days'),
                'endAt' => $this->timestamp('-2 days'),
                'createdAt' => $this->timestamp(),
                'privateData' => 'PRIVATE_EVENT_DATA',
            ], $overrides)
        );
    }

    private function createReview(
        string $eventId,
        int $rating,
        array $overrides = []
    ): string {
        $reviewId = $this->newId();

        return $this->createDocument(
            $this->eventRef($eventId)
                ->collection('reviews'),
            array_replace([
                'eventId' => $eventId,
                'sellerId' => $this->sellerId,
                'userId' => $reviewId,
                'rating' => $rating,
                'comment' => 'Reseña pública de prueba.',
                'authorName' => 'Comprador',
                'status' => 'published',
                'createdAt' => $this->timestamp(),
            ], $overrides),
            $reviewId
        );
    }

    private function createAssignment(
        string $eventId,
        ?string $staffId = null,
        array $overrides = []
    ): string {
        $staffId ??= $this->staffId;

        return $this->createDocument(
            $this->eventRef($eventId)
                ->collection('staffAssignments'),
            array_replace([
                'eventId' => $eventId,
                'sellerId' => $this->sellerId,
                'staffId' => $staffId,
                'status' => 'active',
                'assignedBy' => $this->adminId,
                'createdAt' => $this->timestamp(),
                'updatedAt' => $this->timestamp(),
            ], $overrides),
            $staffId
        );
    }

    private function authenticate(
        string $uid
    ): void {
        $token = Mockery::mock(
            UnencryptedToken::class
        );

        $token->shouldReceive('claims')
            ->andReturn(
                new DataSet(['sub' => $uid,
                'auth_time' => time() - 60,
            ], '')
            );

        $user = UserRecord::fromResponseData([
            'localId' => $uid,
            'email' => $uid . '@example.com',
            'emailVerified' => true,
            'disabled' => false,
            'createdAt' => '2026-11-12T12:00:00Z',
        ]);

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->with('seller-directory-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(Auth::class, $auth);

        $this->withToken('seller-directory-token');
    }

    private function publicEndpoint(
        ?string $sellerId = null
    ): string {
        return '/api/sellers/' .
            ($sellerId ?? $this->sellerId);
    }

    public function test_public_seller_profile_without_authentication(): void
    {
        $this->getJson($this->publicEndpoint())
            ->assertOk()
            ->assertJsonPath(
                'seller.id',
                $this->sellerId
            )
            ->assertJsonPath(
                'seller.publishedEventsCount',
                0
            )
            ->assertJsonPath(
                'seller.averageRating',
                null
            )
            ->assertJsonPath(
                'seller.reviewsCount',
                0
            )
            ->assertJsonCount(0, 'events');
    }

    public function test_public_profile_excludes_private_information(): void
    {
        $this->createEvent();

        $response = $this->getJson(
            $this->publicEndpoint()
        )->assertOk();

        $this->assertSame([
            'id',
            'name',
            'publishedEventsCount',
            'averageRating',
            'reviewsCount',
        ], array_keys($response->json('seller')));

        $response
            ->assertJsonMissingPath('seller.email')
            ->assertJsonMissingPath('seller.authSubject')
            ->assertJsonMissingPath('seller.status')
            ->assertJsonMissingPath('events.0.privateData');

        $this->assertStringNotContainsString(
            'PRIVATE_USER_DATA',
            $response->getContent()
        );

        $this->assertStringNotContainsString(
            'PRIVATE_EVENT_DATA',
            $response->getContent()
        );
    }

    public function test_only_own_public_events_are_returned(): void
    {
        $visible = $this->createEvent();

        $this->createEvent(null, [
            'status' => 'draft',
        ]);

        $this->createEvent(null, [
            'status' => 'unpublished',
        ]);

        $this->createEvent(null, [
            'visibility' => 'private',
        ]);

        $this->createEvent(null, [
            'isPrivate' => true,
        ]);

        $this->createEvent($this->otherSellerId);

        $this->getJson($this->publicEndpoint())
            ->assertOk()
            ->assertJsonPath(
                'seller.publishedEventsCount',
                1
            )
            ->assertJsonCount(1, 'events')
            ->assertJsonPath(
                'events.0.id',
                $visible
            );
    }

    public function test_average_uses_only_valid_public_reviews(): void
    {
        $event = $this->createEvent();

        $this->createReview($event, 5);
        $this->createReview($event, 4);

        $this->createReview($event, 1, [
            'status' => 'hidden',
        ]);

        $this->createReview($event, 8);

        $this->createReview($event, 1, [
            'sellerId' => $this->otherSellerId,
        ]);

        $this->createReview($event, 1, [
            'eventId' => $this->newId(),
        ]);

        $this->createReview($event, 1, [
            'userId' => $this->newId(),
        ]);

        $this->createReview($event, 1, [
            'comment' => '',
        ]);

        $this->getJson($this->publicEndpoint())
            ->assertOk()
            ->assertJsonPath(
                'seller.reviewsCount',
                2
            )
            ->assertJsonPath(
                'seller.averageRating',
                4.5
            );
    }

    public function test_reviews_from_nonpublic_or_future_events_are_excluded(): void
    {
        $hidden = $this->createEvent(null, [
            'visibility' => 'private',
        ]);

        $future = $this->createEvent(null, [
            'date' => $this->timestamp('+2 days'),
            'endAt' => $this->timestamp('+3 days'),
        ]);

        $this->createReview($hidden, 5);
        $this->createReview($future, 5);

        $this->getJson($this->publicEndpoint())
            ->assertOk()
            ->assertJsonPath(
                'seller.publishedEventsCount',
                1
            )
            ->assertJsonPath(
                'seller.reviewsCount',
                0
            )
            ->assertJsonPath(
                'seller.averageRating',
                null
            );
    }

    public function test_public_profile_rejects_unavailable_sellers(): void
    {
        $this->getJson(
            $this->publicEndpoint($this->newId())
        )->assertNotFound();

        $this->getJson(
            $this->publicEndpoint($this->customerId)
        )->assertNotFound();

        foreach ([
            'inactive',
            'suspended',
            'deletion_pending',
        ] as $status) {
            $this->userRef($this->sellerId)->update([
                [
                    'path' => 'status',
                    'value' => $status,
                ],
            ]);

            $this->getJson($this->publicEndpoint())
                ->assertNotFound();
        }
    }

    public function test_public_profile_paginates_without_changing_rating(): void
    {
        $first = $this->createEvent();

        $this->createEvent();

        $this->createReview($first, 5);

        $this->getJson(
            $this->publicEndpoint() .
                '?page=1&perPage=1'
        )
            ->assertOk()
            ->assertJsonCount(1, 'events')
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonPath(
                'pagination.hasNextPage',
                true
            )
            ->assertJsonPath(
                'seller.reviewsCount',
                1
            );

        $this->getJson(
            $this->publicEndpoint() .
                '?page=2&perPage=1'
        )
            ->assertOk()
            ->assertJsonCount(1, 'events')
            ->assertJsonPath(
                'pagination.hasNextPage',
                false
            )
            ->assertJsonPath(
                'seller.reviewsCount',
                1
            );
    }

    public function test_public_profile_rejects_invalid_parameters(): void
    {
        foreach ([
            'page=0',
            'page=10001',
            'perPage=51',
            'perPage=0',
            'page[]=1',
            'status=inactive',
            'includePrivate=true',
        ] as $query) {
            $this->getJson(
                $this->publicEndpoint() . '?' . $query
            )->assertStatus(422);
        }
    }

    public function test_seller_team_requires_authentication(): void
    {
        $this->getJson('/api/seller/staff')
            ->assertUnauthorized();
    }

    public function test_seller_team_rejects_other_roles(): void
    {
        foreach ([
            $this->customerId,
            $this->staffId,
            $this->adminId,
        ] as $uid) {
            $this->authenticate($uid);

            $this->getJson('/api/seller/staff')
                ->assertForbidden();
        }
    }

    public function test_team_groups_staff_from_multiple_own_events(): void
    {
        $first = $this->createEvent();
        $second = $this->createEvent();

        $this->createAssignment($first);
        $this->createAssignment($second);

        $this->authenticate($this->sellerId);

        $this->getJson('/api/seller/staff')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath(
                'activeAssignmentsCount',
                2
            )
            ->assertJsonPath(
                'staff.0.id',
                $this->staffId
            )
            ->assertJsonPath(
                'staff.0.eventsCount',
                2
            )
            ->assertJsonCount(2, 'staff.0.events')
            ->assertJsonMissingPath('staff.0.email')
            ->assertJsonMissingPath(
                'staff.0.authSubject'
            );
    }

    public function test_team_excludes_foreign_and_inactive_assignments(): void
    {
        $own = $this->createEvent();

        $foreign = $this->createEvent(
            $this->otherSellerId
        );

        $inactiveStaff = $this->createUser('staff');

        $foreignStaff = $this->createUser('staff');

        $this->createAssignment($own);

        $this->createAssignment(
            $own,
            $inactiveStaff,
            ['status' => 'inactive']
        );

        $this->createAssignment(
            $foreign,
            $foreignStaff,
            ['sellerId' => $this->otherSellerId]
        );

        $this->authenticate($this->sellerId);

        $this->getJson('/api/seller/staff')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath(
                'staff.0.id',
                $this->staffId
            )
            ->assertJsonPath(
                'activeAssignmentsCount',
                1
            )
            ->assertJsonMissing([
                'id' => $foreignStaff,
            ]);
    }

    public function test_team_excludes_suspended_staff_and_invalid_profiles(): void
    {
        $event = $this->createEvent();

        $suspended = $this->createUser('staff', [
            'status' => 'suspended',
        ]);

        $invalid = $this->createUser('customer');

        $this->createAssignment(
            $event,
            $suspended
        );

        $this->createAssignment(
            $event,
            $invalid
        );

        $this->authenticate($this->sellerId);

        $this->getJson('/api/seller/staff')
            ->assertOk()
            ->assertJsonPath('count', 0)
            ->assertJsonPath(
                'activeAssignmentsCount',
                0
            );
    }

    public function test_revocation_updates_authorized_team(): void
    {
        $event = $this->createEvent();

        $this->createAssignment($event);

        $this->authenticate($this->sellerId);

        $this->getJson('/api/seller/staff')
            ->assertOk()
            ->assertJsonPath('count', 1);

        $endpoint = '/api/events/' . $event .
            '/staff/' . $this->staffId . '/revoke';

        // El vendedor no puede revocar asignaciones.
        $this->patchJson($endpoint)
            ->assertForbidden();

        $this->authenticate($this->adminId);

        $this->patchJson($endpoint)
            ->assertOk()
            ->assertJsonPath('changed', true)
            ->assertJsonPath(
                'assignment.status',
                'inactive'
            );

        // La repetición no genera otra modificación.
        $this->patchJson($endpoint)
            ->assertOk()
            ->assertJsonPath('changed', false);

        $audits = $this->firestore
            ->collection('audit_logs')
            ->where('actorId', '=', $this->adminId)
            ->documents();

        $count = 0;

        foreach ($audits as $audit) {
            if (!$audit->exists()) {
                continue;
            }

            $data = $audit->data();

            if (
                ($data['action'] ?? null) === 'revoked' &&
                ($data['eventId'] ?? null) === $event &&
                ($data['staffId'] ?? null) === $this->staffId
            ) {
                $count++;
            }
        }

        $this->assertSame(1, $count);

        $this->authenticate($this->sellerId);

        $this->getJson('/api/seller/staff')
            ->assertOk()
            ->assertJsonPath('count', 0)
            ->assertJsonPath(
                'activeAssignmentsCount',
                0
            );

        $this->authenticate($this->staffId);

        $this->getJson('/api/staff/events')
            ->assertOk()
            ->assertJsonPath('count', 0);
    }

    public function test_team_rejects_suspended_seller(): void
    {
        $this->userRef($this->sellerId)->update([
            [
                'path' => 'status',
                'value' => 'suspended',
            ],
        ]);

        $this->authenticate($this->sellerId);

        $this->getJson('/api/seller/staff')
            ->assertForbidden();
    }

    public function test_team_rejects_external_seller_identifier(): void
    {
        $this->authenticate($this->sellerId);

        $this->getJson(
            '/api/seller/staff?sellerId=' .
                $this->otherSellerId
        )->assertStatus(422);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->firestore)) {
                if (isset($this->adminId)) {
                    $audits = $this->firestore
                        ->collection('audit_logs')
                        ->where(
                            'actorId',
                            '=',
                            $this->adminId
                        )
                        ->documents();

                    foreach ($audits as $audit) {
                        if ($audit->exists()) {
                            $audit->reference()->delete();
                        }
                    }
                }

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