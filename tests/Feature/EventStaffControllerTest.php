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

class EventStaffControllerTest extends TestCase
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

        // Ejecutar exclusivamente con Firestore Emulator.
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

        // Impedir conexiones con Firebase Authentication real.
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

    /**
     * Crear usuarios temporales.
     */
    private function createUser(
        string $role,
        string $status = 'active',
        array $changes = []
    ): string {
        $id = 'event-staff-user-' .
            bin2hex(random_bytes(8));

        $document = $this->firestore
            ->collection('users')
            ->document($id);

        $this->documents[] = $document;

        $now = new Timestamp(
            new DateTimeImmutable()
        );

        $document->create(array_merge([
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

    /**
     * Crear eventos temporales.
     */
    private function createEvent(
        string $sellerId,
        array $changes = []
    ): string {
        $id = 'event-staff-test-' .
            bin2hex(random_bytes(8));

        $document = $this->firestore
            ->collection('events')
            ->document($id);

        $this->documents[] = $document;

        $now = new DateTimeImmutable();

        $document->create(array_merge([
            'name' => 'Evento de prueba',
            'sellerId' => $sellerId,
            'venue' => 'Recinto de prueba',
            'status' => 'published',
            'visibility' => 'public',
            'isPrivate' => false,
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

    /**
     * Simular una identidad autenticada.
     */
    private function authenticate(
        string $uid,
        bool $disabled = false,
        bool $emailVerified = true
    ): void {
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
            ->with('event-staff-test-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(
            Auth::class,
            $auth
        );

        $this->withToken(
            'event-staff-test-token'
        );
    }

    /**
     * Obtener la referencia de una asignacion.
     */
    private function assignmentReference(
        string $eventId,
        string $staffId
    ) {
        return $this->firestore
            ->collection('events')
            ->document($eventId)
            ->collection('staffAssignments')
            ->document($staffId);
    }

    /**
     * Enviar una solicitud de asignacion.
     */
    private function assign(
        ?string $eventId = null,
        ?string $staffId = null
    ) {
        $eventId ??= $this->eventId;
        $staffId ??= $this->staffId;

        $reference = $this->assignmentReference(
            $eventId,
            $staffId
        );

        $this->documents[] = $reference;

        return $this->postJson(
            "/api/events/$eventId/staff",
            [
                'staffId' => $staffId,
            ]
        );
    }

    /**
     * Crear una asignacion temporal directamente.
     */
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
            'status' => 'active',
            'assignedBy' => $this->adminId,
            'createdAt' => $now,
            'updatedAt' => $now,
        ], $changes));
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

    public function test_guest_cannot_assign_staff(): void
    {
        $this->assign()
            ->assertStatus(401);
    }

    public function test_guest_cannot_list_staff(): void
    {
        $this->getJson(
            "/api/events/{$this->eventId}/staff"
        )->assertStatus(401);
    }

    public function test_guest_cannot_view_assigned_events(): void
    {
        $this->getJson('/api/staff/events')
            ->assertStatus(401);
    }

    public function test_admin_can_assign_staff(): void
    {
        $this->authenticate($this->adminId);

        $this->assign()
            ->assertStatus(201)
            ->assertJsonPath('created', true)
            ->assertJsonPath(
                'assignment.eventId',
                $this->eventId
            )
            ->assertJsonPath(
                'assignment.staffId',
                $this->staffId
            )
            ->assertJsonPath(
                'assignment.sellerId',
                $this->sellerId
            )
            ->assertJsonPath(
                'assignment.status',
                'active'
            );

        $snapshot = $this->assignmentReference(
            $this->eventId,
            $this->staffId
        )->snapshot();

        $this->assertTrue($snapshot->exists());

        $data = $snapshot->data();

        $this->assertSame(
            $this->adminId,
            $data['assignedBy']
        );

        $this->assertNotNull($data['createdAt']);
        $this->assertNotNull($data['updatedAt']);
    }

    public function test_assignment_creates_audit_record(): void
    {
        $this->authenticate($this->adminId);

        $this->assign()
            ->assertStatus(201);

        $audits = $this->readAudits();

        $this->assertCount(1, $audits);

        $this->assertSame(
            'created',
            $audits[0]['action']
        );

        $this->assertSame(
            'staffAssignments',
            $audits[0]['resourceType']
        );

        $this->assertSame(
            $this->eventId,
            $audits[0]['eventId']
        );

        $this->assertSame(
            $this->staffId,
            $audits[0]['staffId']
        );

        $this->assertSame(
            $this->sellerId,
            $audits[0]['sellerId']
        );

        $this->assertSame(
            $this->adminId,
            $audits[0]['actorId']
        );
    }

    public function test_repeated_assignment_is_idempotent(): void
    {
        $this->authenticate($this->adminId);

        $this->assign()
            ->assertStatus(201);

        $reference = $this->assignmentReference(
            $this->eventId,
            $this->staffId
        );

        $before = $reference->snapshot()->data();

        $this->assign()
            ->assertStatus(200)
            ->assertJsonPath('created', false);

        $after = $reference->snapshot()->data();

        $this->assertEquals($before, $after);

        $this->assertCount(
            1,
            $this->readAudits()
        );
    }

    public function test_admin_can_assign_multiple_staff(): void
    {
        $this->authenticate($this->adminId);

        $second = $this->createUser('staff');

        $this->assign()
            ->assertStatus(201);

        $this->assign(staffId: $second)
            ->assertStatus(201);

        $response = $this->getJson(
            "/api/events/{$this->eventId}/staff"
        )->assertStatus(200)
            ->assertJsonPath('count', 2);

        $ids = array_column(
            $response->json('assignments'),
            'staffId'
        );

        $this->assertContains(
            $this->staffId,
            $ids
        );

        $this->assertContains($second, $ids);
    }

    public function test_staff_can_be_assigned_to_multiple_events(): void
    {
        $this->authenticate($this->adminId);

        $secondEvent = $this->createEvent(
            $this->sellerId
        );

        $this->assign()
            ->assertStatus(201);

        $this->assign(eventId: $secondEvent)
            ->assertStatus(201);

        $this->assertTrue(
            $this->assignmentReference(
                $secondEvent,
                $this->staffId
            )->snapshot()->exists()
        );
    }

    public function test_seller_cannot_assign_staff(): void
    {
        $this->authenticate($this->sellerId);

        $this->assign()
            ->assertStatus(403);

        $this->assertFalse(
            $this->assignmentReference(
                $this->eventId,
                $this->staffId
            )->snapshot()->exists()
        );
    }

    public function test_customer_cannot_assign_staff(): void
    {
        $this->authenticate(
            $this->createUser('customer')
        );

        $this->assign()
            ->assertStatus(403);
    }

    public function test_staff_cannot_assign_itself(): void
    {
        $this->authenticate($this->staffId);

        $this->assign()
            ->assertStatus(403);
    }

    public function test_suspended_admin_cannot_assign_staff(): void
    {
        $this->authenticate(
            $this->createUser(
                'admin',
                'suspended'
            )
        );

        $this->assign()
            ->assertStatus(403);
    }

    public function test_customer_cannot_be_assigned_as_staff(): void
    {
        $this->authenticate($this->adminId);

        $customer = $this->createUser(
            'customer'
        );

        $this->assign(staffId: $customer)
            ->assertStatus(409);
    }

    public function test_seller_cannot_be_assigned_as_staff(): void
    {
        $this->authenticate($this->adminId);

        $this->assign(
            staffId: $this->sellerId
        )->assertStatus(409);
    }

    public function test_admin_cannot_be_assigned_as_staff(): void
    {
        $this->authenticate($this->adminId);

        $this->assign(
            staffId: $this->adminId
        )->assertStatus(409);
    }

    public function test_suspended_staff_cannot_be_assigned(): void
    {
        $this->authenticate($this->adminId);

        $staff = $this->createUser(
            'staff',
            'suspended'
        );

        $this->assign(staffId: $staff)
            ->assertStatus(409);

        $this->assertCount(
            0,
            $this->readAudits()
        );
    }

    public function test_inactive_staff_cannot_be_assigned(): void
    {
        $this->authenticate($this->adminId);

        $staff = $this->createUser(
            'staff',
            'inactive'
        );

        $this->assign(staffId: $staff)
            ->assertStatus(409);
    }

    public function test_missing_staff_returns_404(): void
    {
        $this->authenticate($this->adminId);

        $this->assign(
            staffId: 'missing-' .
                bin2hex(random_bytes(8))
        )->assertStatus(404);
    }

    public function test_missing_event_returns_404(): void
    {
        $this->authenticate($this->adminId);

        $this->assign(
            eventId: 'missing-' .
                bin2hex(random_bytes(8))
        )->assertStatus(404);
    }

    public function test_event_with_suspended_seller_rejects_assignment(): void
    {
        $this->authenticate($this->adminId);

        $seller = $this->createUser(
            'seller',
            'suspended'
        );

        $event = $this->createEvent($seller);

        $this->assign(eventId: $event)
            ->assertStatus(409);
    }

    public function test_event_with_invalid_seller_rejects_assignment(): void
    {
        $this->authenticate($this->adminId);

        $customer = $this->createUser(
            'customer'
        );

        $event = $this->createEvent($customer);

        $this->assign(eventId: $event)
            ->assertStatus(409);
    }

    public function test_assignment_requires_staff_id(): void
    {
        $this->authenticate($this->adminId);

        $this->postJson(
            "/api/events/{$this->eventId}/staff",
            []
        )->assertStatus(422);
    }

    public function test_assignment_rejects_invalid_staff_id(): void
    {
        $this->authenticate($this->adminId);

        $this->postJson(
            "/api/events/{$this->eventId}/staff",
            [
                'staffId' => '../invalid',
            ]
        )->assertStatus(422);
    }

    public function test_assignment_rejects_protected_fields(): void
    {
        $this->authenticate($this->adminId);

        $this->postJson(
            "/api/events/{$this->eventId}/staff",
            [
                'staffId' => $this->staffId,
                'sellerId' => 'otro-vendedor',
                'assignedBy' => 'otro-admin',
                'status' => 'active',
            ]
        )->assertStatus(422);

        $this->assertFalse(
            $this->assignmentReference(
                $this->eventId,
                $this->staffId
            )->snapshot()->exists()
        );
    }

    public function test_assignment_rejects_query_parameters(): void
    {
        $this->authenticate($this->adminId);

        $this->postJson(
            "/api/events/{$this->eventId}/staff?force=true",
            [
                'staffId' => $this->staffId,
            ]
        )->assertStatus(422);
    }

    public function test_inconsistent_assignment_is_not_overwritten(): void
    {
        $this->createAssignment(
            $this->eventId,
            $this->sellerId,
            $this->staffId,
            [
                'sellerId' => 'otro-vendedor',
            ]
        );

        $this->authenticate($this->adminId);

        $this->assign()
            ->assertStatus(409);

        $data = $this->assignmentReference(
            $this->eventId,
            $this->staffId
        )->snapshot()->data();

        $this->assertSame(
            'otro-vendedor',
            $data['sellerId']
        );

        $this->assertCount(
            0,
            $this->readAudits()
        );
    }

    public function test_inactive_assignment_is_not_reactivated_automatically(): void
    {
        $this->createAssignment(
            $this->eventId,
            $this->sellerId,
            $this->staffId,
            [
                'status' => 'inactive',
            ]
        );

        $this->authenticate($this->adminId);

        $this->assign()
            ->assertStatus(409);

        $data = $this->assignmentReference(
            $this->eventId,
            $this->staffId
        )->snapshot()->data();

        $this->assertSame(
            'inactive',
            $data['status']
        );
    }

    public function test_admin_can_list_event_staff(): void
    {
        $this->createAssignment(
            $this->eventId,
            $this->sellerId,
            $this->staffId
        );

        $this->authenticate($this->adminId);

        $this->getJson(
            "/api/events/{$this->eventId}/staff"
        )->assertStatus(200)
            ->assertJsonPath('count', 1)
            ->assertJsonPath(
                'assignments.0.staffId',
                $this->staffId
            )
            ->assertJsonPath(
                'assignments.0.isAccessAllowed',
                true
            );
    }

    public function test_seller_can_list_own_event_staff(): void
    {
        $this->createAssignment(
            $this->eventId,
            $this->sellerId,
            $this->staffId
        );

        $this->authenticate($this->sellerId);

        $this->getJson(
            "/api/events/{$this->eventId}/staff"
        )->assertStatus(200)
            ->assertJsonPath('count', 1)
            ->assertJsonPath(
                'assignments.0.staffId',
                $this->staffId
            );
    }

    public function test_seller_cannot_list_another_sellers_staff(): void
    {
        $otherSeller = $this->createUser(
            'seller'
        );

        $this->authenticate($otherSeller);

        $this->getJson(
            "/api/events/{$this->eventId}/staff"
        )->assertStatus(404);
    }

    public function test_customer_cannot_list_event_staff(): void
    {
        $this->authenticate(
            $this->createUser('customer')
        );

        $this->getJson(
            "/api/events/{$this->eventId}/staff"
        )->assertStatus(403);
    }

    public function test_staff_cannot_list_other_staff(): void
    {
        $this->authenticate($this->staffId);

        $this->getJson(
            "/api/events/{$this->eventId}/staff"
        )->assertStatus(403);
    }

    public function test_event_without_staff_returns_empty_list(): void
    {
        $this->authenticate($this->adminId);

        $this->getJson(
            "/api/events/{$this->eventId}/staff"
        )->assertStatus(200)
            ->assertJsonPath('assignments', [])
            ->assertJsonPath('count', 0);
    }

    public function test_staff_list_excludes_inconsistent_assignments(): void
    {
        $this->createAssignment(
            $this->eventId,
            $this->sellerId,
            $this->staffId,
            [
                'sellerId' => 'otro-vendedor',
            ]
        );

        $this->authenticate($this->adminId);

        $this->getJson(
            "/api/events/{$this->eventId}/staff"
        )->assertStatus(200)
            ->assertJsonPath('count', 0);
    }

    public function test_suspended_staff_is_reported_without_access(): void
    {
        $staff = $this->createUser(
            'staff',
            'suspended'
        );

        $this->createAssignment(
            $this->eventId,
            $this->sellerId,
            $staff
        );

        $this->authenticate($this->adminId);

        $this->getJson(
            "/api/events/{$this->eventId}/staff"
        )->assertStatus(200)
            ->assertJsonPath(
                'assignments.0.staff.status',
                'suspended'
            )
            ->assertJsonPath(
                'assignments.0.isAccessAllowed',
                false
            );
    }

    public function test_staff_list_does_not_expose_sensitive_fields(): void
    {
        $staff = $this->createUser(
            'staff',
            changes: [
                'password' => 'dato-ficticio',
                'token' => 'token-ficticio',
                'secret' => 'secreto-ficticio',
            ]
        );

        $this->createAssignment(
            $this->eventId,
            $this->sellerId,
            $staff
        );

        $this->authenticate($this->sellerId);

        $response = $this->getJson(
            "/api/events/{$this->eventId}/staff"
        )->assertStatus(200);

        $profile = $response->json(
            'assignments.0.staff'
        );

        $this->assertSame(
            ['id', 'name', 'status'],
            array_keys($profile)
        );
    }

    public function test_staff_can_view_assigned_events(): void
    {
        $this->createAssignment(
            $this->eventId,
            $this->sellerId,
            $this->staffId
        );

        $this->authenticate($this->staffId);

        $this->getJson('/api/staff/events')
            ->assertStatus(200)
            ->assertJsonPath('count', 1)
            ->assertJsonPath(
                'events.0.id',
                $this->eventId
            )
            ->assertJsonPath(
                'events.0.assignmentStatus',
                'active'
            );
    }

    public function test_staff_cannot_view_another_staffs_events(): void
    {
        $otherStaff = $this->createUser(
            'staff'
        );

        $this->createAssignment(
            $this->eventId,
            $this->sellerId,
            $otherStaff
        );

        $this->authenticate($this->staffId);

        $this->getJson('/api/staff/events')
            ->assertStatus(200)
            ->assertJsonPath('events', [])
            ->assertJsonPath('count', 0);
    }

    public function test_staff_without_assignments_returns_empty_list(): void
    {
        $this->authenticate($this->staffId);

        $this->getJson('/api/staff/events')
            ->assertStatus(200)
            ->assertJsonPath('events', [])
            ->assertJsonPath('count', 0);
    }

    public function test_staff_cannot_view_inactive_assignments(): void
    {
        $this->createAssignment(
            $this->eventId,
            $this->sellerId,
            $this->staffId,
            [
                'status' => 'inactive',
            ]
        );

        $this->authenticate($this->staffId);

        $this->getJson('/api/staff/events')
            ->assertStatus(200)
            ->assertJsonPath('count', 0);
    }

    public function test_staff_cannot_view_event_of_suspended_seller(): void
    {
        $seller = $this->createUser(
            'seller',
            'suspended'
        );

        $event = $this->createEvent($seller);

        $this->createAssignment(
            $event,
            $seller,
            $this->staffId
        );

        $this->authenticate($this->staffId);

        $this->getJson('/api/staff/events')
            ->assertStatus(200)
            ->assertJsonPath('count', 0);
    }

    public function test_suspended_staff_cannot_view_events(): void
    {
        $staff = $this->createUser(
            'staff',
            'suspended'
        );

        $this->authenticate($staff);

        $this->getJson('/api/staff/events')
            ->assertStatus(403);
    }

    public function test_disabled_firebase_staff_cannot_view_events(): void
    {
        $this->authenticate(
            $this->staffId,
            disabled: true
        );

        $this->getJson('/api/staff/events')
            ->assertStatus(403);
    }

    public function test_unverified_staff_cannot_view_events(): void
    {
        $this->authenticate(
            $this->staffId,
            emailVerified: false
        );

        $this->getJson('/api/staff/events')
            ->assertStatus(403);
    }

    public function test_customer_cannot_use_staff_panel(): void
    {
        $this->authenticate(
            $this->createUser('customer')
        );

        $this->getJson('/api/staff/events')
            ->assertStatus(403);
    }

    public function test_seller_cannot_use_staff_panel(): void
    {
        $this->authenticate($this->sellerId);

        $this->getJson('/api/staff/events')
            ->assertStatus(403);
    }

    public function test_admin_cannot_use_staff_panel(): void
    {
        $this->authenticate($this->adminId);

        $this->getJson('/api/staff/events')
            ->assertStatus(403);
    }

    public function test_staff_events_reject_external_user_id(): void
    {
        $this->authenticate($this->staffId);

        $this->getJson(
            '/api/staff/events?staffId=otro-usuario'
        )->assertStatus(422);
    }

    public function test_staff_events_exclude_inconsistent_assignments(): void
    {
        $this->createAssignment(
            $this->eventId,
            $this->sellerId,
            $this->staffId,
            [
                'eventId' => 'otro-evento',
            ]
        );

        $this->authenticate($this->staffId);

        $this->getJson('/api/staff/events')
            ->assertStatus(200)
            ->assertJsonPath('count', 0);
    }

    public function test_staff_events_exclude_deleted_events(): void
    {
        $this->createAssignment(
            $this->eventId,
            $this->sellerId,
            $this->staffId
        );

        $this->firestore
            ->collection('events')
            ->document($this->eventId)
            ->delete();

        $this->authenticate($this->staffId);

        $this->getJson('/api/staff/events')
            ->assertStatus(200)
            ->assertJsonPath('count', 0);
    }

    public function test_staff_responses_disable_cache(): void
    {
        $this->authenticate($this->staffId);

        $response = $this->getJson(
            '/api/staff/events'
        )->assertStatus(200);

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get(
                'Cache-Control'
            )
        );
    }
}