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

class CustomerRoleProtectionTest extends TestCase
{
    private FirestoreClient $firestore;

    private array $documents = [];

    private string $adminId;

    private string $customerId;

    protected function setUp(): void
    {
        parent::setUp();

        // Ejecutar exclusivamente en el emulador.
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

        $this->app->instance(
            Auth::class,
            Mockery::mock(Auth::class)
        );

        $this->adminId = $this->createUser('admin');

        $this->customerId = $this->createUser('customer');

        $this->authenticate();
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
        string $status = 'active'
    ): string {
        $id = 'role-protection-user-' .
            bin2hex(random_bytes(8));

        $reference = $this->firestore
            ->collection('users')
            ->document($id);

        $this->documents[] = $reference;

        $now = new Timestamp(
            new DateTimeImmutable()
        );

        $reference->create([
            'name' => 'Usuario de prueba',
            'email' => $id . '@example.com',
            'authSubject' => $id,
            'role' => $role,
            'status' => $status,
            'createdAt' => $now,
            'updatedAt' => $now,
        ]);

        return $id;
    }

    private function authenticate(
        ?string $uid = null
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
            'emailVerified' => true,
            'disabled' => false,
            'createdAt' => '2026-11-12T12:00:00Z',
        ]);

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->with('role-protection-test-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(
            Auth::class,
            $auth
        );

        $this->withToken(
            'role-protection-test-token'
        );
    }

    /**
     * Crear un recurso temporal asociado a un comprador.
     */
    private function createResource(
        string $collection,
        ?string $userId = null,
        array $changes = []
    ) {
        $userId ??= $this->customerId;

        $reference = $this->firestore
            ->collection($collection)
            ->document(
                'role-protection-resource-' .
                bin2hex(random_bytes(8))
            );

        $this->documents[] = $reference;

        $reference->create(array_merge([
            'userId' => $userId,
            'status' => 'active',
            'createdAt' => new Timestamp(
                new DateTimeImmutable()
            ),
        ], $changes));

        return $reference;
    }

    /**
     * Crear una reserva temporal dentro de un evento.
     */
    private function createReservation(
        ?string $userId = null,
        string $status = 'active'
    ) {
        $userId ??= $this->customerId;

        $eventId = 'role-protection-event-' .
            bin2hex(random_bytes(8));

        $event = $this->firestore
            ->collection('events')
            ->document($eventId);

        $this->documents[] = $event;

        $event->create([
            'name' => 'Evento temporal',
            'status' => 'published',
        ]);

        $reference = $event
            ->collection('reservations')
            ->document(
                'role-protection-reservation-' .
                bin2hex(random_bytes(8))
            );

        $this->documents[] = $reference;

        $reference->create([
            'userId' => $userId,
            'eventId' => $eventId,
            'status' => $status,
            'createdAt' => new Timestamp(
                new DateTimeImmutable()
            ),
        ]);

        return $reference;
    }

    private function changeRole(
        string $role = 'seller',
        ?string $userId = null
    ) {
        $userId ??= $this->customerId;

        return $this->patchJson(
            "/api/admin/users/$userId/role",
            [
                'role' => $role,
            ]
        );
    }

    private function readCustomer(): array
    {
        return $this->firestore
            ->collection('users')
            ->document($this->customerId)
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

    /**
     * Verificar que una operacion rechazada no modifique el perfil.
     */
    private function assertRoleChangeBlocked(
        string $role = 'seller'
    ): void {
        $before = $this->readCustomer();

        $this->changeRole($role)
            ->assertStatus(409)
            ->assertJsonPath(
                'reason',
                'customer_has_associated_resources'
            );

        $after = $this->readCustomer();

        $this->assertEquals(
            $before,
            $after
        );

        $this->assertSame(
            'customer',
            $after['role']
        );

        $this->assertCount(
            0,
            $this->readAudits()
        );
    }

    public function test_customer_without_resources_can_become_seller(): void
    {
        $this->changeRole('seller')
            ->assertStatus(200)
            ->assertJsonPath('changed', true)
            ->assertJsonPath(
                'user.role',
                'seller'
            );

        $this->assertSame(
            'seller',
            $this->readCustomer()['role']
        );

        $this->assertCount(
            1,
            $this->readAudits()
        );
    }

    public function test_customer_without_resources_can_become_staff(): void
    {
        $this->changeRole('staff')
            ->assertStatus(200)
            ->assertJsonPath('changed', true)
            ->assertJsonPath(
                'user.role',
                'staff'
            );

        $this->assertSame(
            'staff',
            $this->readCustomer()['role']
        );

        $this->assertCount(
            1,
            $this->readAudits()
        );
    }

    public function test_customer_with_paid_order_cannot_become_seller(): void
    {
        $this->createResource(
            'orders',
            changes: [
                'status' => 'paid',
            ]
        );

        $this->assertRoleChangeBlocked('seller');
    }

    public function test_customer_with_pending_order_cannot_become_staff(): void
    {
        $this->createResource(
            'orders',
            changes: [
                'status' => 'pending',
            ]
        );

        $this->assertRoleChangeBlocked('staff');
    }

    public function test_cancelled_order_is_also_protected(): void
    {
        $this->createResource(
            'orders',
            changes: [
                'status' => 'cancelled',
            ]
        );

        $this->assertRoleChangeBlocked();
    }

    public function test_customer_with_ticket_cannot_change_role(): void
    {
        $this->createResource(
            'tickets',
            changes: [
                'status' => 'valid',
            ]
        );

        $this->assertRoleChangeBlocked();
    }

    public function test_used_ticket_is_also_protected(): void
    {
        $this->createResource(
            'tickets',
            changes: [
                'status' => 'used',
            ]
        );

        $this->assertRoleChangeBlocked('staff');
    }

    public function test_customer_with_active_reservation_cannot_change_role(): void
    {
        $this->createReservation();

        $this->assertRoleChangeBlocked();
    }

    public function test_expired_reservation_is_also_protected(): void
    {
        $this->createReservation(
            status: 'expired'
        );

        $this->assertRoleChangeBlocked();
    }

    public function test_cancelled_reservation_is_also_protected(): void
    {
        $this->createReservation(
            status: 'cancelled'
        );

        $this->assertRoleChangeBlocked('staff');
    }

    public function test_confirmed_reservation_is_also_protected(): void
    {
        $this->createReservation(
            status: 'confirmed'
        );

        $this->assertRoleChangeBlocked();
    }

    public function test_customer_with_notification_cannot_change_role(): void
    {
        $this->createResource('notifications');

        $this->assertRoleChangeBlocked();
    }

    public function test_customer_with_purchase_email_cannot_change_role(): void
    {
        $this->createResource(
            'purchaseEmailOutbox'
        );

        $this->assertRoleChangeBlocked();
    }

    public function test_customer_with_support_request_cannot_change_role(): void
    {
        $this->createResource(
            'support_requests'
        );

        $this->assertRoleChangeBlocked();
    }

    public function test_resources_of_another_customer_do_not_block_role_change(): void
    {
        $otherCustomer = $this->createUser(
            'customer'
        );

        foreach ([
            'orders',
            'tickets',
            'notifications',
            'purchaseEmailOutbox',
            'support_requests',
        ] as $collection) {
            $this->createResource(
                $collection,
                $otherCustomer
            );
        }

        $this->createReservation(
            $otherCustomer
        );

        $this->changeRole('seller')
            ->assertStatus(200)
            ->assertJsonPath(
                'user.role',
                'seller'
            );
    }

    public function test_resources_are_not_modified_when_role_change_is_rejected(): void
    {
        $resources = [
            $this->createResource('orders'),
            $this->createResource('tickets'),
            $this->createReservation(),
        ];

        $before = [];

        foreach ($resources as $reference) {
            $before[] = $reference
                ->snapshot()
                ->data();
        }

        $this->assertRoleChangeBlocked();

        foreach ($resources as $index => $reference) {
            $snapshot = $reference->snapshot();

            $this->assertTrue(
                $snapshot->exists()
            );

            $this->assertEquals(
                $before[$index],
                $snapshot->data()
            );
        }
    }

    public function test_same_role_is_idempotent_even_with_resources(): void
    {
        $this->createResource('orders');

        $before = $this->readCustomer();

        $this->changeRole('customer')
            ->assertStatus(200)
            ->assertJsonPath('changed', false)
            ->assertJsonPath(
                'user.role',
                'customer'
            );

        $this->assertEquals(
            $before,
            $this->readCustomer()
        );

        $this->assertCount(
            0,
            $this->readAudits()
        );
    }

    public function test_status_management_still_works_with_associated_resources(): void
    {
        $this->createResource('orders');

        $this->patchJson(
            "/api/admin/users/{$this->customerId}/status",
            [
                'status' => 'suspended',
            ]
        )->assertStatus(200)
            ->assertJsonPath(
                'user.status',
                'suspended'
            )
            ->assertJsonPath(
                'user.role',
                'customer'
            );

        $this->assertCount(
            1,
            $this->readAudits()
        );
    }

    public function test_successful_role_change_records_previous_and_new_role(): void
    {
        $this->changeRole('seller')
            ->assertStatus(200);

        $audits = $this->readAudits();

        $this->assertCount(
            1,
            $audits
        );

        $audit = $audits[0];

        $this->assertSame(
            'updated',
            $audit['action']
        );

        $this->assertSame(
            'users',
            $audit['resourceType']
        );

        $this->assertSame(
            $this->customerId,
            $audit['resourceId']
        );

        $this->assertSame(
            'customer',
            $audit['previousValue']
        );

        $this->assertSame(
            'seller',
            $audit['newValue']
        );

        $this->assertSame(
            ['role'],
            $audit['changedFields']
        );
    }

    public function test_repeated_rejected_role_changes_do_not_create_audits(): void
    {
        $this->createResource('tickets');

        $this->assertRoleChangeBlocked('seller');

        $this->assertRoleChangeBlocked('staff');

        $this->assertCount(
            0,
            $this->readAudits()
        );
    }
}