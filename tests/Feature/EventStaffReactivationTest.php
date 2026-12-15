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

class EventStaffReactivationTest extends TestCase
{
    private FirestoreClient $firestore;

    private array $documents = [];

    private array $adminIds = [];

    private string $adminId;

    private string $sellerId;

    private string $staffId;

    private string $eventId;

    protected function setUp(): void
    {
        parent::setUp();

        // Impedir conexiones accidentales con Firebase real.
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
                foreach ($this->adminIds as $adminId) {
                    $audits = $this->firestore
                        ->collection('audit_logs')
                        ->where('actorId', '=', $adminId)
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
        $id = 'reactivate-user-' .
            bin2hex(random_bytes(8));

        $reference = $this->firestore
            ->collection('users')
            ->document($id);

        $this->documents[] = $reference;

        if ($role === 'admin') {
            $this->adminIds[] = $id;
        }

        $now = new Timestamp(new DateTimeImmutable());

        $reference->create(array_merge([
            'name' => 'Usuario de reactivacion',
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
        $id = 'reactivate-event-' .
            bin2hex(random_bytes(8));

        $reference = $this->firestore
            ->collection('events')
            ->document($id);

        $this->documents[] = $reference;

        $now = new DateTimeImmutable();

        $reference->create(array_merge([
            'name' => 'Evento de reactivacion',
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
            ->document($eventId ?? $this->eventId)
            ->collection('staffAssignments')
            ->document($staffId ?? $this->staffId);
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

        $now = new DateTimeImmutable();

        $reference->create(array_merge([
            'eventId' => $eventId,
            'sellerId' => $sellerId,
            'staffId' => $staffId,
            'assignedBy' => $this->adminId,
            'status' => 'inactive',
            'createdAt' => new Timestamp(
                $now->modify('-2 days')
            ),
            'updatedAt' => new Timestamp(
                $now->modify('-1 day')
            ),
            'revokedBy' => $this->adminId,
            'revokedAt' => new Timestamp(
                $now->modify('-1 day')
            ),
        ], $changes));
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
            ->with('staff-reactivate-test-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(Auth::class, $auth);

        $this->withToken(
            'staff-reactivate-test-token'
        );
    }

    private function reactivate(
        ?string $eventId = null,
        ?string $staffId = null,
        array $data = []
    ) {
        $eventId ??= $this->eventId;
        $staffId ??= $this->staffId;

        return $this->patchJson(
            "/api/events/$eventId/staff/$staffId/reactivate",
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
        $audits = [];

        foreach ($this->adminIds as $adminId) {
            $documents = $this->firestore
                ->collection('audit_logs')
                ->where('actorId', '=', $adminId)
                ->documents();

            foreach ($documents as $document) {
                if ($document->exists()) {
                    $audits[] = $document->data();
                }
            }
        }

        return $audits;
    }

    private function updateUser(
        string $uid,
        string $field,
        mixed $value
    ): void {
        $this->firestore
            ->collection('users')
            ->document($uid)
            ->update([
                [
                    'path' => $field,
                    'value' => $value,
                ],
            ]);
    }

    private function updateEvent(
        string $field,
        mixed $value
    ): void {
        $this->firestore
            ->collection('events')
            ->document($this->eventId)
            ->update([
                [
                    'path' => $field,
                    'value' => $value,
                ],
            ]);
    }

    public function test_admin_can_reactivate_assignment(): void
    {
        $this->authenticate();

        $this->reactivate()
            ->assertStatus(200)
            ->assertJsonPath('changed', true)
            ->assertJsonPath(
                'assignment.status',
                'active'
            )
            ->assertJsonPath(
                'assignment.staffId',
                $this->staffId
            );

        $data = $this->readAssignment();

        $this->assertSame(
            'active',
            $data['status']
        );

        $this->assertSame(
            $this->adminId,
            $data['reactivatedBy']
        );

        $this->assertInstanceOf(
            Timestamp::class,
            $data['reactivatedAt']
        );
    }

    public function test_reactivation_preserves_original_history(): void
    {
        $before = $this->readAssignment();

        $this->authenticate();

        $this->reactivate()
            ->assertStatus(200);

        $after = $this->readAssignment();

        foreach ([
            'eventId',
            'sellerId',
            'staffId',
            'assignedBy',
            'createdAt',
            'revokedBy',
            'revokedAt',
        ] as $field) {
            $this->assertEquals(
                $before[$field],
                $after[$field]
            );
        }
    }

    public function test_reactivation_creates_audit_record(): void
    {
        $this->authenticate();

        $this->reactivate()
            ->assertStatus(200);

        $audits = $this->readAudits();

        $this->assertCount(1, $audits);

        $audit = $audits[0];

        $this->assertSame(
            'reactivated',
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
            'inactive',
            $audit['previousStatus']
        );

        $this->assertSame(
            'active',
            $audit['newStatus']
        );

        $this->assertSame(
            ['status'],
            $audit['changedFields']
        );
    }

    public function test_repeated_reactivation_is_idempotent(): void
    {
        $this->authenticate();

        $this->reactivate()
            ->assertStatus(200)
            ->assertJsonPath('changed', true);

        $before = $this->readAssignment();

        $this->reactivate()
            ->assertStatus(200)
            ->assertJsonPath('changed', false);

        $this->assertEquals(
            $before,
            $this->readAssignment()
        );

        $this->assertCount(
            1,
            $this->readAudits()
        );
    }

    public function test_guest_cannot_reactivate(): void
    {
        $this->reactivate()
            ->assertStatus(401);

        $this->assertSame(
            'inactive',
            $this->readAssignment()['status']
        );
    }

    public function test_seller_cannot_reactivate(): void
    {
        $this->authenticate($this->sellerId);

        $this->reactivate()
            ->assertStatus(403);
    }

    public function test_customer_cannot_reactivate(): void
    {
        $this->authenticate(
            $this->createUser('customer')
        );

        $this->reactivate()
            ->assertStatus(403);
    }

    public function test_staff_cannot_reactivate_own_assignment(): void
    {
        $this->authenticate($this->staffId);

        $this->reactivate()
            ->assertStatus(403);
    }

    public function test_suspended_admin_cannot_reactivate(): void
    {
        $this->authenticate(
            $this->createUser(
                'admin',
                'suspended'
            )
        );

        $this->reactivate()
            ->assertStatus(403);
    }

    public function test_inactive_admin_cannot_reactivate(): void
    {
        $this->authenticate(
            $this->createUser(
                'admin',
                'inactive'
            )
        );

        $this->reactivate()
            ->assertStatus(403);
    }

    public function test_disabled_admin_cannot_reactivate(): void
    {
        $this->authenticate(disabled: true);

        $this->reactivate()
            ->assertStatus(403);
    }

    public function test_unverified_admin_cannot_reactivate(): void
    {
        $this->authenticate(emailVerified: false);

        $this->reactivate()
            ->assertStatus(403);
    }

    public function test_missing_event_returns_404(): void
    {
        $this->authenticate();

        $this->reactivate(
            eventId: 'missing-' .
                bin2hex(random_bytes(8))
        )->assertStatus(404);
    }

    public function test_missing_assignment_returns_404(): void
    {
        $this->authenticate();

        $this->reactivate(
            staffId: 'missing-' .
                bin2hex(random_bytes(8))
        )->assertStatus(404);
    }

    public function test_suspended_staff_is_rejected(): void
    {
        $this->updateUser(
            $this->staffId,
            'status',
            'suspended'
        );

        $this->authenticate();

        $this->reactivate()
            ->assertStatus(409);

        $this->assertSame(
            'inactive',
            $this->readAssignment()['status']
        );

        $this->assertCount(0, $this->readAudits());
    }

    public function test_inactive_staff_is_rejected(): void
    {
        $this->updateUser(
            $this->staffId,
            'status',
            'inactive'
        );

        $this->authenticate();

        $this->reactivate()
            ->assertStatus(409);
    }

    public function test_staff_with_wrong_role_is_rejected(): void
    {
        $this->updateUser(
            $this->staffId,
            'role',
            'customer'
        );

        $this->authenticate();

        $this->reactivate()
            ->assertStatus(409);
    }

    public function test_deleted_staff_is_rejected(): void
    {
        $this->firestore
            ->collection('users')
            ->document($this->staffId)
            ->delete();

        $this->authenticate();

        $this->reactivate()
            ->assertStatus(404);
    }

    public function test_suspended_seller_is_rejected(): void
    {
        $this->updateUser(
            $this->sellerId,
            'status',
            'suspended'
        );

        $this->authenticate();

        $this->reactivate()
            ->assertStatus(409);

        $this->assertCount(0, $this->readAudits());
    }

    public function test_inactive_seller_is_rejected(): void
    {
        $this->updateUser(
            $this->sellerId,
            'status',
            'inactive'
        );

        $this->authenticate();

        $this->reactivate()
            ->assertStatus(409);
    }

    public function test_cancelled_event_is_rejected(): void
    {
        $this->updateEvent(
            'status',
            'cancelled'
        );

        $this->authenticate();

        $this->reactivate()
            ->assertStatus(409);
    }

    public function test_finished_event_is_rejected(): void
    {
        $now = new DateTimeImmutable();

        $this->updateEvent(
            'date',
            new Timestamp(
                $now->modify('-2 days')
            )
        );

        $this->updateEvent(
            'endAt',
            new Timestamp(
                $now->modify('-1 day')
            )
        );

        $this->authenticate();

        $this->reactivate()
            ->assertStatus(409);
    }

    public function test_draft_event_can_prepare_staff(): void
    {
        $this->updateEvent('status', 'draft');

        $this->updateEvent('date', null);

        $this->updateEvent('endAt', null);

        $this->authenticate();

        $this->reactivate()
            ->assertStatus(200)
            ->assertJsonPath('changed', true);
    }

    public function test_published_event_requires_valid_end_date(): void
    {
        $this->updateEvent('endAt', null);

        $this->authenticate();

        $this->reactivate()
            ->assertStatus(409);
    }

    public function test_malformed_end_date_is_rejected(): void
    {
        $this->updateEvent(
            'endAt',
            'invalid-date'
        );

        $this->authenticate();

        $this->reactivate()
            ->assertStatus(409);
    }

    public function test_inconsistent_assignment_is_rejected(): void
    {
        $this->assignmentReference()->update([
            [
                'path' => 'sellerId',
                'value' => 'another-seller',
            ],
        ]);

        $this->authenticate();

        $this->reactivate()
            ->assertStatus(409);

        $this->assertCount(0, $this->readAudits());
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

        $this->reactivate()
            ->assertStatus(409);
    }

    public function test_protected_fields_cannot_be_overridden(): void
    {
        $this->authenticate();

        $this->reactivate(data: [
            'status' => 'active',
            'reactivatedBy' => 'another-admin',
        ])->assertStatus(422);

        $this->assertSame(
            'inactive',
            $this->readAssignment()['status']
        );
    }

    public function test_query_parameters_are_rejected(): void
    {
        $this->authenticate();

        $this->patchJson(
            "/api/events/{$this->eventId}/staff/" .
            "{$this->staffId}/reactivate?force=true"
        )->assertStatus(422);
    }

    public function test_reactivation_restores_staff_event_listing(): void
    {
        $this->authenticate($this->staffId);

        $this->getJson('/api/staff/events')
            ->assertStatus(200)
            ->assertJsonPath('count', 0);

        $this->authenticate($this->adminId);

        $this->reactivate()
            ->assertStatus(200);

        $this->authenticate($this->staffId);

        $this->getJson('/api/staff/events')
            ->assertStatus(200)
            ->assertJsonPath('count', 1)
            ->assertJsonPath(
                'events.0.id',
                $this->eventId
            );
    }

    public function test_seller_can_see_reactivated_assignment(): void
    {
        $this->authenticate();

        $this->reactivate()
            ->assertStatus(200);

        $this->authenticate($this->sellerId);

        $this->getJson(
            "/api/events/{$this->eventId}/staff"
        )->assertStatus(200)
            ->assertJsonPath(
                'assignments.0.status',
                'active'
            )
            ->assertJsonPath(
                'assignments.0.isAccessAllowed',
                true
            );
    }

    public function test_reactivation_does_not_modify_staff_account(): void
    {
        $reference = $this->firestore
            ->collection('users')
            ->document($this->staffId);

        $before = $reference->snapshot()->data();

        $this->authenticate();

        $this->reactivate()
            ->assertStatus(200);

        $this->assertEquals(
            $before,
            $reference->snapshot()->data()
        );
    }

    public function test_reactivation_does_not_affect_other_events(): void
    {
        $otherEvent = $this->createEvent(
            $this->sellerId
        );

        $this->createAssignment(
            $otherEvent,
            $this->sellerId,
            $this->staffId
        );

        $this->authenticate();

        $this->reactivate()
            ->assertStatus(200);

        $other = $this->assignmentReference(
            $otherEvent,
            $this->staffId
        )->snapshot()->data();

        $this->assertSame(
            'inactive',
            $other['status']
        );
    }

    public function test_reactivation_does_not_affect_other_staff(): void
    {
        $otherStaff = $this->createUser('staff');

        $this->createAssignment(
            $this->eventId,
            $this->sellerId,
            $otherStaff
        );

        $this->authenticate();

        $this->reactivate()
            ->assertStatus(200);

        $other = $this->assignmentReference(
            $this->eventId,
            $otherStaff
        )->snapshot()->data();

        $this->assertSame(
            'inactive',
            $other['status']
        );
    }

    public function test_assignment_can_be_revoked_again(): void
    {
        $this->authenticate();

        $this->reactivate()
            ->assertStatus(200);

        $this->patchJson(
            "/api/events/{$this->eventId}/staff/" .
            "{$this->staffId}/revoke"
        )->assertStatus(200)
            ->assertJsonPath('changed', true);

        $this->assertSame(
            'inactive',
            $this->readAssignment()['status']
        );

        $audits = $this->readAudits();

        $this->assertCount(2, $audits);

        $actions = array_column($audits, 'action');

        $this->assertContains(
            'reactivated',
            $actions
        );

        $this->assertContains(
            'revoked',
            $actions
        );
    }

    public function test_existing_post_does_not_reactivate_assignment(): void
    {
        $this->authenticate();

        $this->postJson(
            "/api/events/{$this->eventId}/staff",
            [
                'staffId' => $this->staffId,
            ]
        )->assertStatus(409);

        $this->assertSame(
            'inactive',
            $this->readAssignment()['status']
        );
    }

    public function test_reactivation_response_disables_cache(): void
    {
        $this->authenticate();

        $response = $this->reactivate()
            ->assertStatus(200);

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get('Cache-Control')
        );
    }
}