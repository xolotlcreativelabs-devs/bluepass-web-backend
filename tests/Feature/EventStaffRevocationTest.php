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

class EventStaffRevocationTest extends TestCase
{
    private FirestoreClient $firestore;

    private array $documents = [];

    private string $adminId;

    private string $sellerId;

    private string $staffId;

    private string $eventId;

    protected function setUp(): void
    {
        parent::setUp();

        // Ejecutar exclusivamente en Firestore Emulator.
        if (
            getenv('FIRESTORE_EMULATOR_HOST')
                !== '127.0.0.1:8080' ||
            getenv('GOOGLE_CLOUD_PROJECT')
                !== 'demo-bluepass-hu04'
        ) {
            $this->fail(
                'Debes configurar Firestore Emulator.'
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

        // Evitar conexiones con Authentication real.
        $this->app->instance(
            Auth::class,
            Mockery::mock(Auth::class)
        );

        $this->adminId = $this->createUser('admin');

        $this->sellerId = $this->createUser('seller');

        $this->staffId = $this->createUser('staff');

        $this->eventId = $this->createEvent(
            $this->sellerId
        );

        $this->createAssignment(
            $this->eventId,
            $this->sellerId,
            $this->staffId
        );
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

    private function createUser(
        string $role,
        string $status = 'active',
        array $changes = []
    ): string {
        $id = 'staff-revoke-user-' .
            bin2hex(random_bytes(8));

        $reference = $this->firestore
            ->collection('users')
            ->document($id);

        $this->documents[] = $reference;

        $now = new Timestamp(
            new DateTimeImmutable()
        );

        $reference->create(array_merge([
            'name' => 'Usuario de prueba',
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
        string $sellerId,
        array $changes = []
    ): string {
        $id = 'staff-revoke-event-' .
            bin2hex(random_bytes(8));

        $reference = $this->firestore
            ->collection('events')
            ->document($id);

        $this->documents[] = $reference;

        $now = new DateTimeImmutable();

        $reference->create(array_merge([
            'name' => 'Evento de prueba',
            'sellerId' => $sellerId,
            'venue' => 'Recinto de prueba',
            'status' => 'published',
            'visibility' => 'public',
            'timezone' => 'America/Mexico_City',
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

    private function assignmentReference(
        ?string $eventId = null,
        ?string $staffId = null
    ) {
        return $this->firestore
            ->collection('events')
            ->document(
                $eventId ?? $this->eventId
            )
            ->collection('staffAssignments')
            ->document(
                $staffId ?? $this->staffId
            );
    }

    private function createAssignment(
        string $eventId,
        string $sellerId,
        string $staffId,
        array $changes = []
    ): void {
        $reference = $this->assignmentReference(
            $eventId,
            $staffId
        );

        $this->documents[] = $reference;

        $now = new Timestamp(
            new DateTimeImmutable()
        );

        $reference->create(array_merge([
            'eventId' => $eventId,
            'sellerId' => $sellerId,
            'staffId' => $staffId,
            'assignedBy' => $this->adminId,
            'status' => 'active',
            'createdAt' => $now,
            'updatedAt' => $now,
        ], $changes));
    }

    private function authenticate(
        ?string $uid = null,
        bool $disabled = false,
        bool $emailVerified = true
    ): void {
        $uid ??= $this->adminId;

        $token = Mockery::mock(
            UnencryptedToken::class
        );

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
            ->with('staff-revoke-test-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(Auth::class, $auth);

        $this->withToken(
            'staff-revoke-test-token'
        );
    }

    private function revoke(
        ?string $eventId = null,
        ?string $staffId = null,
        array $data = []
    ) {
        $eventId ??= $this->eventId;

        $staffId ??= $this->staffId;

        return $this->patchJson(
            "/api/events/$eventId/staff/$staffId/revoke",
            $data
        );
    }

    private function readAssignment(): array
    {
        return $this->assignmentReference()
            ->snapshot()
            ->data();
    }

    private function readAudits(): array
    {
        $documents = $this->firestore
            ->collection('audit_logs')
            ->where(
                'actorId',
                '=',
                $this->adminId
            )
            ->documents();

        $audits = [];

        foreach ($documents as $document) {
            if ($document->exists()) {
                $audits[] = $document->data();
            }
        }

        return $audits;
    }

    public function test_admin_can_revoke_assignment(): void
    {
        $this->authenticate();

        $this->revoke()
            ->assertStatus(200)
            ->assertJsonPath('changed', true)
            ->assertJsonPath(
                'assignment.status',
                'inactive'
            )
            ->assertJsonPath(
                'assignment.staffId',
                $this->staffId
            );

        $data = $this->readAssignment();

        $this->assertSame(
            'inactive',
            $data['status']
        );

        $this->assertSame(
            $this->adminId,
            $data['revokedBy']
        );

        $this->assertInstanceOf(
            Timestamp::class,
            $data['revokedAt']
        );
    }

    public function test_revocation_preserves_assignment_history(): void
    {
        $this->authenticate();

        $before = $this->readAssignment();

        $this->revoke()
            ->assertStatus(200);

        $after = $this->readAssignment();

        foreach ([
            'eventId',
            'sellerId',
            'staffId',
            'assignedBy',
            'createdAt',
        ] as $field) {
            $this->assertEquals(
                $before[$field],
                $after[$field]
            );
        }
    }

    public function test_revocation_creates_audit_record(): void
    {
        $this->authenticate();

        $this->revoke()
            ->assertStatus(200);

        $audits = $this->readAudits();

        $this->assertCount(1, $audits);

        $audit = $audits[0];

        $this->assertSame(
            'revoked',
            $audit['action']
        );

        $this->assertSame(
            'staffAssignments',
            $audit['resourceType']
        );

        $this->assertSame(
            $this->eventId,
            $audit['eventId']
        );

        $this->assertSame(
            $this->sellerId,
            $audit['sellerId']
        );

        $this->assertSame(
            $this->staffId,
            $audit['staffId']
        );

        $this->assertSame(
            $this->adminId,
            $audit['actorId']
        );

        $this->assertSame(
            ['status'],
            $audit['changedFields']
        );
    }

    public function test_repeated_revocation_is_idempotent(): void
    {
        $this->authenticate();

        $this->revoke()
            ->assertStatus(200)
            ->assertJsonPath('changed', true);

        $before = $this->readAssignment();

        $this->revoke()
            ->assertStatus(200)
            ->assertJsonPath('changed', false);

        $after = $this->readAssignment();

        $this->assertEquals(
            $before,
            $after
        );

        $this->assertCount(
            1,
            $this->readAudits()
        );
    }

    public function test_guest_cannot_revoke_assignment(): void
    {
        $this->revoke()
            ->assertStatus(401);

        $this->assertSame(
            'active',
            $this->readAssignment()['status']
        );
    }

    public function test_seller_cannot_revoke_assignment(): void
    {
        $this->authenticate(
            $this->sellerId
        );

        $this->revoke()
            ->assertStatus(403);

        $this->assertSame(
            'active',
            $this->readAssignment()['status']
        );
    }

    public function test_another_seller_cannot_revoke_assignment(): void
    {
        $this->authenticate(
            $this->createUser('seller')
        );

        $this->revoke()
            ->assertStatus(403);
    }

    public function test_customer_cannot_revoke_assignment(): void
    {
        $this->authenticate(
            $this->createUser('customer')
        );

        $this->revoke()
            ->assertStatus(403);
    }

    public function test_staff_cannot_revoke_own_assignment(): void
    {
        $this->authenticate(
            $this->staffId
        );

        $this->revoke()
            ->assertStatus(403);
    }

    public function test_suspended_admin_cannot_revoke_assignment(): void
    {
        $this->authenticate(
            $this->createUser(
                'admin',
                'suspended'
            )
        );

        $this->revoke()
            ->assertStatus(403);
    }

    public function test_inactive_admin_cannot_revoke_assignment(): void
    {
        $this->authenticate(
            $this->createUser(
                'admin',
                'inactive'
            )
        );

        $this->revoke()
            ->assertStatus(403);
    }

    public function test_disabled_admin_cannot_revoke_assignment(): void
    {
        $this->authenticate(
            disabled: true
        );

        $this->revoke()
            ->assertStatus(403);
    }

    public function test_unverified_admin_cannot_revoke_assignment(): void
    {
        $this->authenticate(
            emailVerified: false
        );

        $this->revoke()
            ->assertStatus(403);
    }

    public function test_missing_event_returns_404(): void
    {
        $this->authenticate();

        $this->revoke(
            eventId: 'missing-' .
                bin2hex(random_bytes(8))
        )->assertStatus(404);
    }

    public function test_missing_assignment_returns_404(): void
    {
        $this->authenticate();

        $this->revoke(
            staffId: 'missing-' .
                bin2hex(random_bytes(8))
        )->assertStatus(404);

        $this->assertCount(
            0,
            $this->readAudits()
        );
    }

    public function test_revocation_rejects_protected_fields(): void
    {
        $this->authenticate();

        $this->revoke(data: [
            'status' => 'active',
            'revokedBy' => 'otro-admin',
        ])->assertStatus(422);

        $this->assertSame(
            'active',
            $this->readAssignment()['status']
        );
    }

    public function test_revocation_rejects_query_parameters(): void
    {
        $this->authenticate();

        $this->patchJson(
            "/api/events/{$this->eventId}/staff/" .
            "{$this->staffId}/revoke?force=true"
        )->assertStatus(422);
    }

    public function test_inconsistent_assignment_is_not_modified(): void
    {
        $this->assignmentReference()->update([
            [
                'path' => 'sellerId',
                'value' => 'otro-vendedor',
            ],
        ]);

        $this->authenticate();

        $this->revoke()
            ->assertStatus(409);

        $this->assertSame(
            'active',
            $this->readAssignment()['status']
        );

        $this->assertCount(
            0,
            $this->readAudits()
        );
    }

    public function test_unknown_assignment_status_is_rejected(): void
    {
        $this->assignmentReference()->update([
            [
                'path' => 'status',
                'value' => 'unknown',
            ],
        ]);

        $this->authenticate();

        $this->revoke()
            ->assertStatus(409);
    }

    public function test_suspended_staff_assignment_can_be_revoked(): void
    {
        $this->firestore
            ->collection('users')
            ->document($this->staffId)
            ->update([
                [
                    'path' => 'status',
                    'value' => 'suspended',
                ],
            ]);

        $this->authenticate();

        $this->revoke()
            ->assertStatus(200)
            ->assertJsonPath('changed', true);
    }

    public function test_deleted_staff_assignment_can_be_revoked(): void
    {
        $this->firestore
            ->collection('users')
            ->document($this->staffId)
            ->delete();

        $this->authenticate();

        $this->revoke()
            ->assertStatus(200)
            ->assertJsonPath('changed', true);
    }

    public function test_assignment_of_suspended_seller_can_be_revoked(): void
    {
        $this->firestore
            ->collection('users')
            ->document($this->sellerId)
            ->update([
                [
                    'path' => 'status',
                    'value' => 'suspended',
                ],
            ]);

        $this->authenticate();

        $this->revoke()
            ->assertStatus(200)
            ->assertJsonPath('changed', true);
    }

    public function test_revocation_does_not_disable_staff_account(): void
    {
        $reference = $this->firestore
            ->collection('users')
            ->document($this->staffId);

        $before = $reference
            ->snapshot()
            ->data();

        $this->authenticate();

        $this->revoke()
            ->assertStatus(200);

        $after = $reference
            ->snapshot()
            ->data();

        $this->assertEquals(
            $before,
            $after
        );
    }

    public function test_revocation_does_not_affect_other_events(): void
    {
        $secondEvent = $this->createEvent(
            $this->sellerId
        );

        $this->createAssignment(
            $secondEvent,
            $this->sellerId,
            $this->staffId
        );

        $this->authenticate();

        $this->revoke()
            ->assertStatus(200);

        $other = $this->assignmentReference(
            $secondEvent,
            $this->staffId
        )->snapshot()->data();

        $this->assertSame(
            'active',
            $other['status']
        );
    }

    public function test_revocation_does_not_affect_other_staff(): void
    {
        $secondStaff = $this->createUser(
            'staff'
        );

        $this->createAssignment(
            $this->eventId,
            $this->sellerId,
            $secondStaff
        );

        $this->authenticate();

        $this->revoke()
            ->assertStatus(200);

        $other = $this->assignmentReference(
            $this->eventId,
            $secondStaff
        )->snapshot()->data();

        $this->assertSame(
            'active',
            $other['status']
        );
    }

    public function test_revoked_event_is_removed_from_staff_panel(): void
    {
        $this->authenticate(
            $this->staffId
        );

        $this->getJson('/api/staff/events')
            ->assertStatus(200)
            ->assertJsonPath('count', 1);

        $this->authenticate(
            $this->adminId
        );

        $this->revoke()
            ->assertStatus(200);

        $this->authenticate(
            $this->staffId
        );

        $this->getJson('/api/staff/events')
            ->assertStatus(200)
            ->assertJsonPath('count', 0)
            ->assertJsonPath('events', []);
    }

    public function test_seller_can_see_revoked_assignment_without_access(): void
    {
        $this->authenticate();

        $this->revoke()
            ->assertStatus(200);

        $this->authenticate(
            $this->sellerId
        );

        $this->getJson(
            "/api/events/{$this->eventId}/staff"
        )->assertStatus(200)
            ->assertJsonPath(
                'assignments.0.status',
                'inactive'
            )
            ->assertJsonPath(
                'assignments.0.isAccessAllowed',
                false
            );
    }

    public function test_revocation_response_disables_cache(): void
    {
        $this->authenticate();

        $response = $this->revoke()
            ->assertStatus(200);

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get(
                'Cache-Control'
            )
        );
    }
}