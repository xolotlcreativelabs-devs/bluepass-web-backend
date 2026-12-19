<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\RefundEnvironment;
use Google\Cloud\Firestore\FirestoreClient;
use Kreait\Firebase\Auth\UserRecord;
use Kreait\Firebase\Contract\Auth;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\UnencryptedToken;
use Mockery;
use Tests\TestCase;

class RefundDemoIntegrationTest extends TestCase
{
    private ?FirestoreClient $firestore = null;

    private string $adminId;

    private string $sellerId;

    private string $customerId;

    private array $users = [];

    private array $originalRefunds = [];

    private array $originalAudits = [];

    protected function setUp(): void
    {
        parent::setUp();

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

        $this->firestore = app(
            FirestoreClient::class
        );

        $this->assertTrue(
            RefundEnvironment::isEmulator(
                $this->firestore
            )
        );

        config([
            'bluepass.admin_refund_demo_emulator' => true,
        ]);

        $this->app->instance(
            Auth::class,
            Mockery::mock(Auth::class)
        );

        $this->adminId = $this->createUser('admin');

        $this->sellerId = $this->createUser('seller');

        $this->customerId = $this->createUser('customer');

        $this->artisan(
            'bluepass:refunds-demo-seed',
            ['--execute' => true]
        )->assertExitCode(0);
    }

    private function createUser(
        string $role,
        string $status = 'active'
    ): string {
        $id = 'refund-demo-test-' .
            $role . '-' .
            bin2hex(random_bytes(8));

        $reference = $this->firestore
            ->collection('users')
            ->document($id);

        $reference->create([
            'name' => 'Usuario de pruebas',
            'email' => $id . '@example.test',
            'authSubject' => $id,
            'role' => $role,
            'status' => $status,
        ]);

        $this->users[] = $reference;

        return $id;
    }

    private function authenticate(
        string $uid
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
            'email' => $uid . '@example.test',
            'emailVerified' => true,
            'disabled' => false,
            'createdAt' => '2026-12-01T12:00:00Z',
        ]);

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->with('refund-demo-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(
            Auth::class,
            $auth
        );

        $this->withToken(
            'refund-demo-token'
        );
    }

    private function refundId(
        int $index
    ): string {
        $suffix = str_pad(
            (string) $index,
            2,
            '0',
            STR_PAD_LEFT
        );

        return hash(
            'sha256',
            'refund:bp-refund-demo-v1-' .
                $suffix . '-order'
        );
    }

    private function read(
        string $collection,
        string $id
    ): array {
        $snapshot = $this->firestore
            ->collection($collection)
            ->document($id)
            ->snapshot();

        $this->assertTrue(
            $snapshot->exists()
        );

        return $snapshot->data();
    }

    private function snapshotCollection(
        string $collection
    ): array {
        $result = [];

        foreach (
            $this->firestore
                ->collection($collection)
                ->documents() as $snapshot
        ) {
            if ($snapshot->exists()) {
                $result[$snapshot->id()] =
                    $snapshot->data();
            }
        }

        ksort($result);

        return $result;
    }

    private function commercialSnapshot(): array
    {
        $result = [];

        foreach ([
            'orders',
            'payments',
            'paymentReferences',
            'tickets',
            'events',
            'refunds',
            'audit_logs',
            'notifications',
            'refunds_demo_orders',
            'refunds_demo_payments',
            'refunds_demo_payment_references',
            'refunds_demo_tickets',
            'refunds_demo_events',
            'refunds_demo_users',
        ] as $collection) {
            $result[$collection] =
                $this->snapshotCollection($collection);
        }

        $adminNotifications = [];

        $admins = $this->firestore
            ->collection('users')
            ->where('role', '=', 'admin')
            ->documents();

        foreach ($admins as $admin) {
            if (!$admin->exists()) {
                continue;
            }

            $items = $this->firestore
                ->collection('admin_notifications')
                ->document($admin->id())
                ->collection('items')
                ->documents();

            $inbox = [];

            foreach ($items as $notification) {
                if ($notification->exists()) {
                    $inbox[$notification->id()] =
                        $notification->data();
                }
            }

            ksort($inbox);

            $adminNotifications[$admin->id()] = $inbox;
        }

        ksort($adminNotifications);

        $result['admin_notifications'] = $adminNotifications;

        return $result;
    }

    private function preserveDecision(
        string $id
    ): void {
        $refundRef = $this->firestore
            ->collection('refunds_demo')
            ->document($id);

        $auditRef = $this->firestore
            ->collection('refunds_demo_audit')
            ->document(
                hash(
                    'sha256',
                    'refund-decision:' . $id
                )
            );

        $refund = $refundRef->snapshot();

        $audit = $auditRef->snapshot();

        $this->originalRefunds[$id] = [
            'reference' => $refundRef,
            'data' => $refund->data(),
        ];

        $this->originalAudits[$id] = [
            'reference' => $auditRef,
            'exists' => $audit->exists(),
            'data' => $audit->exists()
                ? $audit->data()
                : null,
        ];
    }

    public function test_demo_mode_lists_twelve_refunds(): void
    {
        $this->authenticate($this->adminId);

        $response = $this->getJson(
            '/api/admin/refunds?limit=20'
        )
            ->assertOk()
            ->assertJsonPath('count', 12)
            ->assertJsonPath(
                'mode',
                'integration_demo_emulator'
            )
            ->assertJsonPath(
                'simulation',
                true
            );

        foreach (
            $response->json('refunds') as $refund
        ) {
            $this->assertTrue(
                $refund['contextAvailable']
            );

            $this->assertNotEmpty(
                $refund['buyerName']
            );

            $this->assertNotEmpty(
                $refund['eventName']
            );

            $this->assertFalse(
                $refund['refundConfirmed']
            );
        }
    }

    public function test_demo_mode_can_read_refund_detail(): void
    {
        $this->authenticate($this->adminId);

        $id = $this->refundId(1);

        $this->getJson(
            '/api/admin/refunds/' . $id
        )
            ->assertOk()
            ->assertJsonPath(
                'refund.buyerName',
                'Ana Demo'
            )
            ->assertJsonPath(
                'refund.eventName',
                'Festival BluePass (DEMO)'
            )
            ->assertJsonPath(
                'refund.amount',
                48000
            )
            ->assertJsonPath(
                'payment.providerReconciled',
                false
            )
            ->assertJsonCount(
                2,
                'tickets'
            );
    }

    public function test_demo_mode_supports_pagination(): void
    {
        $this->authenticate($this->adminId);

        $first = $this->getJson(
            '/api/admin/refunds?limit=5'
        )
            ->assertOk()
            ->assertJsonPath('count', 5)
            ->assertJsonPath(
                'pagination.hasNextPage',
                true
            );

        $cursor = $first->json(
            'pagination.nextCursor'
        );

        $second = $this->getJson(
            '/api/admin/refunds?limit=5&cursor=' .
                $cursor
        )
            ->assertOk()
            ->assertJsonPath('count', 5);

        $this->assertSame(
            [],
            array_values(
                array_intersect(
                    array_column(
                        $first->json('refunds'),
                        'id'
                    ),
                    array_column(
                        $second->json('refunds'),
                        'id'
                    )
                )
            )
        );
    }

    public function test_demo_approval_and_rejection_are_isolated(): void
    {
        $this->authenticate($this->adminId);

        $approvedId = $this->refundId(1);

        $rejectedId = $this->refundId(2);

        $this->preserveDecision($approvedId);

        $this->preserveDecision($rejectedId);

        $before = $this->commercialSnapshot();

        foreach ([
            $approvedId => 'approved',
            $rejectedId => 'rejected',
        ] as $id => $status) {
            $this->patchJson(
                '/api/admin/refunds/' .
                    $id . '/status',
                [
                    'status' => $status,
                    'reason' =>
                        'Decision administrativa de prueba.',
                ]
            )
                ->assertOk()
                ->assertJsonPath('changed', true)
                ->assertJsonPath(
                    'refund.status',
                    $status
                )
                ->assertJsonPath(
                    'refund.refundConfirmed',
                    false
                )
                ->assertJsonPath(
                    'mode',
                    'integration_demo_emulator'
                );

            $audit = $this->read(
                'refunds_demo_audit',
                hash(
                    'sha256',
                    'refund-decision:' . $id
                )
            );

            $this->assertSame(
                $this->adminId,
                $audit['actorId']
            );

            $this->assertSame(
                $status,
                $audit['newStatus']
            );

            $this->assertTrue(
                $audit['integrationDemo']
            );
        }

        $this->assertEquals(
            $before,
            $this->commercialSnapshot()
        );

        $this->artisan(
            'bluepass:refunds-demo-seed',
            ['--execute' => true]
        )->assertExitCode(0);

        $this->assertSame(
            'approved',
            $this->read(
                'refunds_demo',
                $approvedId
            )['status']
        );

        $this->assertSame(
            'rejected',
            $this->read(
                'refunds_demo',
                $rejectedId
            )['status']
        );
    }

    public function test_customer_and_seller_cannot_review_demo_refunds(): void
    {
        $id = $this->refundId(1);

        foreach ([
            $this->customerId,
            $this->sellerId,
        ] as $uid) {
            $this->authenticate($uid);

            $this->getJson(
                '/api/admin/refunds'
            )->assertForbidden();

            $this->getJson(
                '/api/admin/refunds/' . $id
            )->assertForbidden();

            $this->patchJson(
                '/api/admin/refunds/' .
                    $id . '/status',
                [
                    'status' => 'approved',
                    'reason' =>
                        'Intento de decision no autorizada.',
                ]
            )->assertForbidden();
        }
    }

    public function test_demo_mode_blocks_customer_refund_creation(): void
    {
        $this->authenticate(
            $this->customerId
        );

        $this->postJson(
            '/api/orders/demo-order/refunds',
            [
                'reason' =>
                    'Solicitud de devolucion de prueba.',
            ]
        )->assertStatus(503);

        $this->getJson(
            '/api/refunds'
        )->assertStatus(503);
    }

    public function test_demo_mode_cannot_complete_monetary_refunds(): void
    {
        $this->authenticate(
            $this->adminId
        );

        $this->patchJson(
            '/api/admin/refunds/' .
                $this->refundId(1) . '/status',
            [
                'status' => 'completed',
                'reason' =>
                    'Intento de completar una devolucion.',
            ]
        )->assertStatus(422);
    }

    private function assertAdministrativeAccessDenied(
        string $id,
        int $expectedStatus
    ): void {
        $this->getJson(
            '/api/admin/refunds'
        )->assertStatus($expectedStatus);

        $this->getJson(
            '/api/admin/refunds/' . $id
        )->assertStatus($expectedStatus);

        foreach (['approved', 'rejected'] as $status) {
            $this->patchJson(
                '/api/admin/refunds/' .
                    $id . '/status',
                [
                    'status' => $status,
                    'reason' =>
                        'Intento de decision no autorizada.',
                ]
            )->assertStatus($expectedStatus);
        }
    }

    private function refundSecuritySnapshot(
        string $id
    ): array {
        $audit = $this->firestore
            ->collection('refunds_demo_audit')
            ->document(
                hash(
                    'sha256',
                    'refund-decision:' . $id
                )
            )
            ->snapshot();

        return [
            'refund' => $this->read(
                'refunds_demo',
                $id
            ),
            'auditExists' => $audit->exists(),
            'audit' => $audit->exists()
                ? $audit->data()
                : null,
        ];
    }

    public function test_demo_security_active_staff_cannot_access_any_admin_endpoint(): void
    {
        $id = $this->refundId(1);

        $before = $this->refundSecuritySnapshot(
            $id
        );

        $staffId = $this->createUser('staff');

        $this->authenticate($staffId);

        $this->assertAdministrativeAccessDenied(
            $id,
            403
        );

        $this->assertEquals(
            $before,
            $this->refundSecuritySnapshot($id)
        );
    }

    public function test_demo_security_guest_cannot_access_any_admin_endpoint(): void
    {
        $id = $this->refundId(1);

        $before = $this->refundSecuritySnapshot(
            $id
        );

        $this->assertAdministrativeAccessDenied(
            $id,
            401
        );

        $this->assertEquals(
            $before,
            $this->refundSecuritySnapshot($id)
        );
    }

    public function test_demo_security_inactive_admin_cannot_access_any_admin_endpoint(): void
    {
        $id = $this->refundId(1);

        $before = $this->refundSecuritySnapshot(
            $id
        );

        $adminId = $this->createUser(
            'admin',
            'inactive'
        );

        $this->authenticate($adminId);

        $this->assertAdministrativeAccessDenied(
            $id,
            403
        );

        $this->assertEquals(
            $before,
            $this->refundSecuritySnapshot($id)
        );
    }

    public function test_demo_security_suspended_admin_cannot_access_any_admin_endpoint(): void
    {
        $id = $this->refundId(1);

        $before = $this->refundSecuritySnapshot(
            $id
        );

        $adminId = $this->createUser(
            'admin',
            'suspended'
        );

        $this->authenticate($adminId);

        $this->assertAdministrativeAccessDenied(
            $id,
            403
        );

        $this->assertEquals(
            $before,
            $this->refundSecuritySnapshot($id)
        );
    }

    public function test_demo_security_customer_cannot_change_refunds_or_audits(): void
    {
        $id = $this->refundId(1);

        $before = $this->refundSecuritySnapshot(
            $id
        );

        $this->authenticate($this->customerId);

        $this->assertAdministrativeAccessDenied(
            $id,
            403
        );

        $this->assertEquals(
            $before,
            $this->refundSecuritySnapshot($id)
        );
    }

    public function test_demo_security_seller_cannot_change_refunds_or_audits(): void
    {
        $id = $this->refundId(1);

        $before = $this->refundSecuritySnapshot(
            $id
        );

        $this->authenticate($this->sellerId);

        $this->assertAdministrativeAccessDenied(
            $id,
            403
        );

        $this->assertEquals(
            $before,
            $this->refundSecuritySnapshot($id)
        );
    }

    public function test_demo_security_admin_cannot_inject_monetary_refund_fields(): void
    {
        $id = $this->refundId(1);

        $before = $this->refundSecuritySnapshot(
            $id
        );

        $commercialBefore =
            $this->commercialSnapshot();

        $this->authenticate($this->adminId);

        foreach ([
            'refundConfirmed' => true,
            'reference' => 'fake-refund-reference',
            'amount' => 999999,
            'completedAt' => '2026-12-11T12:00:00Z',
            'simulation' => false,
            'commercialPolicyConfirmed' => true,
            'integrationDemo' => false,
            'providerReconciled' => true,
        ] as $field => $value) {
            $this->patchJson(
                '/api/admin/refunds/' .
                    $id . '/status',
                [
                    'status' => 'approved',
                    'reason' =>
                        'Intento de manipulacion de campos.',
                    $field => $value,
                ]
            )->assertStatus(422);
        }

        $this->assertEquals(
            $before,
            $this->refundSecuritySnapshot($id)
        );

        $this->assertEquals(
            $commercialBefore,
            $this->commercialSnapshot()
        );
    }

    public function test_demo_security_decisions_do_not_modify_inventory_or_execute_refunds(): void
    {
        $this->authenticate($this->adminId);

        $approvedId = $this->refundId(1);
        $rejectedId = $this->refundId(2);

        $this->preserveDecision($approvedId);
        $this->preserveDecision($rejectedId);

        $inventoryReferences = [];

        try {
            foreach ([
                'events',
                'refunds_demo_events',
            ] as $collection) {
                $eventId = $collection === 'events'
                    ? 'refund-security-inventory-' .
                        bin2hex(random_bytes(8))
                    : 'bp-refund-demo-v1-01-event';

                $reference = $this->firestore
                    ->collection($collection)
                    ->document($eventId)
                    ->collection('ticketTypes')
                    ->document(
                        'security-test-' .
                            bin2hex(random_bytes(8))
                    );

                $reference->create([
                    'name' => 'Inventario de prueba',
                    'capacity' => 100,
                    'sold' => 20,
                    'reserved' => 5,
                    'price' => 25000,
                    'currency' => 'MXN',
                    'status' => 'active',
                ]);

                $inventoryReferences[] = [
                    'reference' => $reference,
                    'data' => $reference
                        ->snapshot()
                        ->data(),
                ];
            }

            $before = $this->commercialSnapshot();

            foreach ([
                $approvedId => 'approved',
                $rejectedId => 'rejected',
            ] as $id => $status) {
                $this->patchJson(
                    '/api/admin/refunds/' .
                        $id . '/status',
                    [
                        'status' => $status,
                        'reason' =>
                            'Verificacion final de seguridad.',
                    ]
                )
                    ->assertOk()
                    ->assertJsonPath('changed', true)
                    ->assertJsonPath(
                        'refund.status',
                        $status
                    )
                    ->assertJsonPath(
                        'refund.refundConfirmed',
                        false
                    )
                    ->assertJsonPath(
                        'refund.reference',
                        null
                    )
                    ->assertJsonPath(
                        'refund.completedAt',
                        null
                    )
                    ->assertJsonPath(
                        'refund.simulation',
                        true
                    )
                    ->assertJsonPath(
                        'refund.commercialPolicyConfirmed',
                        false
                    );

                $this->getJson(
                    '/api/admin/refunds/' . $id
                )
                    ->assertOk()
                    ->assertJsonPath(
                        'order.status',
                        'paid'
                    )
                    ->assertJsonPath(
                        'payment.providerReconciled',
                        false
                    );

                $refund = $this->read(
                    'refunds_demo',
                    $id
                );

                $this->assertFalse(
                    $refund['refundConfirmed']
                );

                $this->assertNull(
                    $refund['reference']
                );

                $this->assertNull(
                    $refund['completedAt']
                );

                $this->assertTrue(
                    $refund['simulation']
                );

                $this->assertFalse(
                    $refund['commercialPolicyConfirmed']
                );
            }

            $this->assertEquals(
                $before,
                $this->commercialSnapshot()
            );

            foreach (
                $inventoryReferences as $inventory
            ) {
                $this->assertEquals(
                    $inventory['data'],
                    $inventory['reference']
                        ->snapshot()
                        ->data()
                );
            }

        } finally {
            foreach (
                $inventoryReferences as $inventory
            ) {
                $inventory['reference']->delete();
            }
        }
    }

    protected function tearDown(): void
    {
        try {
            if (
                $this->firestore !== null &&
                RefundEnvironment::isEmulator(
                    $this->firestore
                )
            ) {
                foreach (
                    $this->originalRefunds as $item
                ) {
                    $item['reference']->set(
                        $item['data']
                    );
                }

                foreach (
                    $this->originalAudits as $item
                ) {
                    if ($item['exists']) {
                        $item['reference']->set(
                            $item['data']
                        );
                    } else {
                        $item['reference']->delete();
                    }
                }

                foreach ($this->users as $user) {
                    $user->delete();
                }
            }

        } finally {
            parent::tearDown();
        }
    }
}