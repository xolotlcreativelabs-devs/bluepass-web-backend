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

class AdminSupportActionIntegrationTest extends TestCase
{
    private FirestoreClient $firestore;

    private array $documents = [];

    private array $supportIds = [];

    private string $adminId;

    private string $customerId;

    private string $otherCustomerId;

    private string $sellerId;

    private string $staffId;

    protected function setUp(): void
    {
        parent::setUp();

        if (
            getenv('FIRESTORE_EMULATOR_HOST')
                !== '127.0.0.1:8080' ||
            getenv('GOOGLE_CLOUD_PROJECT')
                !== 'demo-bluepass-hu04' ||
            !app()->environment('testing')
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

        $this->adminId = $this->createUser('admin');

        $this->customerId = $this->createUser('customer');

        $this->otherCustomerId = $this->createUser(
            'customer'
        );

        $this->sellerId = $this->createUser('seller');

        $this->staffId = $this->createUser('staff');
    }

    /**
     * Crear usuarios temporales.
     */
    private function createUser(
        string $role
    ): string {
        $id = 'hu15-' . $role . '-' .
            bin2hex(random_bytes(8));

        $now = new Timestamp(
            new DateTimeImmutable()
        );

        $reference = $this->firestore
            ->collection('users')
            ->document($id);

        $this->documents[] = $reference;

        $reference->create([
            'name' => 'Usuario de prueba HU15',
            'email' => $id . '@example.com',
            'authSubject' => $id,
            'role' => $role,
            'status' => 'active',
            'createdAt' => $now,
            'updatedAt' => $now,
        ]);

        return $id;
    }

    /**
     * Simular exclusivamente Firebase Authentication.
     */
    private function authenticate(
        string $uid
    ): void {
        $tokenValue = 'hu15-token-' . $uid;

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
            ->with($tokenValue, false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(
            Auth::class,
            $auth
        );

        $this->withToken($tokenValue);
    }

    /**
     * Crear un pedido temporal.
     */
    private function createOrder(
        string $userId
    ): string {
        $id = 'hu15-order-' .
            bin2hex(random_bytes(8));

        $reference = $this->firestore
            ->collection('orders')
            ->document($id);

        $this->documents[] = $reference;

        $reference->create([
            'userId' => $userId,
            'status' => 'paid',
            'total' => 10000,
            'currency' => 'MXN',
        ]);

        return $id;
    }

    /**
     * Crear una incidencia utilizando HU-10.
     */
    private function createSupportRequest(
        ?string $userId = null,
        ?string $orderId = null
    ): string {
        $userId ??= $this->customerId;

        $this->authenticate($userId);

        $data = [
            'category' => 'tickets',
            'description' =>
                'Tengo problemas para consultar mis boletos.',
        ];

        if ($orderId !== null) {
            $data['orderId'] = $orderId;
        }

        $response = $this->postJson(
            '/api/support/requests',
            $data
        );

        $response->assertStatus(201);

        $id = $response->json(
            'supportRequest.id'
        );

        $this->assertIsString($id);

        $this->supportIds[] = $id;

        return $id;
    }

    private function supportReference(
        string $id
    ) {
        return $this->firestore
            ->collection('support_requests')
            ->document($id);
    }

    private function supportData(
        string $id
    ): array {
        return $this->supportReference($id)
            ->snapshot()
            ->data();
    }

    private function actionUrl(
        string $id
    ): string {
        return '/api/admin/support/requests/' .
            $id . '/actions';
    }

    private function registerAction(
        string $id,
        string $status = 'in_progress',
        string $note =
            'Se inicia la revision de la incidencia.'
    ) {
        return $this->postJson(
            $this->actionUrl($id),
            [
                'status' => $status,
                'note' => $note,
            ]
        );
    }

    private function readActions(
        string $id
    ): array {
        $actions = [];

        $documents = $this->supportReference($id)
            ->collection('actions')
            ->documents();

        foreach ($documents as $document) {
            if ($document->exists()) {
                $actions[$document->id()] =
                    $document->data();
            }
        }

        return $actions;
    }

    private function readAudits(
        string $id
    ): array {
        $audits = [];

        $documents = $this->firestore
            ->collection('audit_logs')
            ->where('resourceId', '=', $id)
            ->documents();

        foreach ($documents as $document) {
            if ($document->exists()) {
                $audits[$document->id()] =
                    $document->data();
            }
        }

        return $audits;
    }

    /**
     * Comprobar que no existieron modificaciones.
     */
    private function assertNoAttention(
        string $id
    ): void {
        $this->assertSame(
            'pending',
            $this->supportData($id)['status']
        );

        $this->assertCount(
            0,
            $this->readActions($id)
        );

        $this->assertCount(
            0,
            $this->readAudits($id)
        );
    }

    public function test_reuses_incident_created_by_hu10(): void
    {
        $id = $this->createSupportRequest();

        $this->authenticate($this->adminId);

        $this->getJson(
            '/api/admin/support/requests/' . $id
        )
            ->assertOk()
            ->assertJsonPath(
                'supportRequest.id',
                $id
            )
            ->assertJsonPath(
                'supportRequest.status',
                'pending'
            );

        $this->registerAction($id)
            ->assertStatus(201)
            ->assertJsonPath(
                'supportRequest.id',
                $id
            )
            ->assertJsonPath(
                'supportRequest.status',
                'in_progress'
            );

        $this->getJson(
            '/api/admin/support/requests/' . $id
        )
            ->assertOk()
            ->assertJsonPath(
                'supportRequest.status',
                'in_progress'
            );

        $this->assertSame(
            $this->customerId,
            $this->supportData($id)['userId']
        );
    }

    public function test_admin_can_start_attention(): void
    {
        $id = $this->createSupportRequest();

        $this->authenticate($this->adminId);

        $response = $this->registerAction($id);

        $response->assertStatus(201)
            ->assertJsonPath(
                'action.previousStatus',
                'pending'
            )
            ->assertJsonPath(
                'action.status',
                'in_progress'
            )
            ->assertJsonPath(
                'action.actorId',
                $this->adminId
            );

        $data = $this->supportData($id);

        $this->assertSame(
            'in_progress',
            $data['status']
        );

        $this->assertSame(
            $this->adminId,
            $data['lastActionBy']
        );

        $this->assertInstanceOf(
            Timestamp::class,
            $data['lastActionAt']
        );

        $this->assertCount(
            1,
            $this->readActions($id)
        );
    }

    public function test_admin_can_add_attention_notes(): void
    {
        $id = $this->createSupportRequest();

        $this->authenticate($this->adminId);

        $this->registerAction($id)
            ->assertStatus(201);

        $this->registerAction(
            $id,
            'in_progress',
            'Se revisaron los datos del comprador.'
        )->assertStatus(201);

        $this->assertCount(
            2,
            $this->readActions($id)
        );

        $this->assertCount(
            2,
            $this->readAudits($id)
        );
    }

    public function test_admin_can_resolve_incident(): void
    {
        $id = $this->createSupportRequest();

        $this->authenticate($this->adminId);

        $this->registerAction($id)
            ->assertStatus(201);

        $resolution =
            'Se verificaron los boletos del comprador.';

        $this->registerAction(
            $id,
            'resolved',
            $resolution
        )->assertStatus(201);

        $data = $this->supportData($id);

        $this->assertSame(
            'resolved',
            $data['status']
        );

        $this->assertSame(
            $resolution,
            $data['resolution']
        );

        $this->assertSame(
            $this->adminId,
            $data['resolvedBy']
        );

        $this->assertInstanceOf(
            Timestamp::class,
            $data['resolvedAt']
        );
    }

    public function test_admin_can_close_resolved_incident(): void
    {
        $id = $this->createSupportRequest();

        $this->authenticate($this->adminId);

        $this->registerAction($id)
            ->assertStatus(201);

        $this->registerAction(
            $id,
            'resolved'
        )->assertStatus(201);

        $this->registerAction(
            $id,
            'closed',
            'Se confirma el cierre de la incidencia.'
        )->assertStatus(201);

        $data = $this->supportData($id);

        $this->assertSame(
            'closed',
            $data['status']
        );

        $this->assertSame(
            $this->adminId,
            $data['closedBy']
        );

        $this->assertInstanceOf(
            Timestamp::class,
            $data['closedAt']
        );

        $this->assertCount(
            3,
            $this->readActions($id)
        );
    }

    public function test_pending_incident_cannot_skip_attention(): void
    {
        $id = $this->createSupportRequest();

        $this->authenticate($this->adminId);

        $this->registerAction(
            $id,
            'resolved'
        )->assertStatus(409);

        $this->registerAction(
            $id,
            'closed'
        )->assertStatus(409);

        $this->assertNoAttention($id);
    }

    public function test_closed_incident_cannot_be_modified(): void
    {
        $id = $this->createSupportRequest();

        $this->authenticate($this->adminId);

        $this->registerAction($id)
            ->assertStatus(201);

        $this->registerAction(
            $id,
            'resolved'
        )->assertStatus(201);

        $this->registerAction(
            $id,
            'closed'
        )->assertStatus(201);

        $before = $this->supportData($id);

        $this->registerAction(
            $id,
            'in_progress'
        )->assertStatus(409);

        $this->assertEquals(
            $before,
            $this->supportData($id)
        );

        $this->assertCount(
            3,
            $this->readActions($id)
        );
    }

    public function test_preserves_customer_and_order(): void
    {
        $orderId = $this->createOrder(
            $this->customerId
        );

        $id = $this->createSupportRequest(
            $this->customerId,
            $orderId
        );

        $before = $this->supportData($id);

        $orderReference = $this->firestore
            ->collection('orders')
            ->document($orderId);

        $orderBefore = $orderReference
            ->snapshot()
            ->data();

        $this->authenticate($this->adminId);

        $this->registerAction($id)
            ->assertStatus(201);

        $this->registerAction(
            $id,
            'resolved'
        )->assertStatus(201);

        $after = $this->supportData($id);

        foreach ([
            'userId',
            'orderId',
            'category',
            'description',
            'createdAt',
        ] as $field) {
            $this->assertEquals(
                $before[$field],
                $after[$field]
            );
        }

        $this->assertEquals(
            $orderBefore,
            $orderReference->snapshot()->data()
        );
    }

    public function test_incident_without_order_can_be_resolved(): void
    {
        $id = $this->createSupportRequest();

        $this->authenticate($this->adminId);

        $this->registerAction($id)
            ->assertStatus(201);

        $this->registerAction(
            $id,
            'resolved'
        )->assertStatus(201);

        $this->assertNull(
            $this->supportData($id)['orderId']
        );

        $this->assertSame(
            'resolved',
            $this->supportData($id)['status']
        );
    }

    public function test_inconsistent_order_is_rejected(): void
    {
        $orderId = $this->createOrder(
            $this->customerId
        );

        $id = $this->createSupportRequest(
            $this->customerId,
            $orderId
        );

        $foreignOrder = $this->createOrder(
            $this->otherCustomerId
        );

        $this->supportReference($id)->update([
            [
                'path' => 'orderId',
                'value' => $foreignOrder,
            ],
        ]);

        $this->authenticate($this->adminId);

        $this->registerAction($id)
            ->assertStatus(409);

        $this->assertNoAttention($id);
    }

    public function test_missing_linked_order_is_rejected(): void
    {
        $orderId = $this->createOrder(
            $this->customerId
        );

        $id = $this->createSupportRequest(
            $this->customerId,
            $orderId
        );

        $this->firestore
            ->collection('orders')
            ->document($orderId)
            ->delete();

        $this->authenticate($this->adminId);

        $this->registerAction($id)
            ->assertStatus(409);

        $this->assertNoAttention($id);
    }

    public function test_records_actor_date_and_audit(): void
    {
        $id = $this->createSupportRequest();

        $this->authenticate($this->adminId);

        $response = $this->registerAction($id);

        $response->assertStatus(201);

        $actionId = $response->json(
            'action.id'
        );

        $actions = $this->readActions($id);

        $audits = $this->readAudits($id);

        $this->assertCount(1, $actions);

        $this->assertCount(1, $audits);

        $this->assertArrayHasKey(
            $actionId,
            $actions
        );

        $this->assertArrayHasKey(
            $actionId,
            $audits
        );

        $action = $actions[$actionId];

        $audit = $audits[$actionId];

        $this->assertSame(
            $this->adminId,
            $action['actorId']
        );

        $this->assertSame(
            'admin',
            $action['actorRole']
        );

        $this->assertInstanceOf(
            Timestamp::class,
            $action['createdAt']
        );

        $this->assertSame(
            $this->adminId,
            $audit['actorId']
        );

        $this->assertSame(
            'support_requests',
            $audit['resourceType']
        );

        $this->assertSame(
            $id,
            $audit['resourceId']
        );

        $this->assertSame(
            $actionId,
            $audit['supportActionId']
        );

        $this->assertInstanceOf(
            Timestamp::class,
            $audit['createdAt']
        );

        $this->assertArrayNotHasKey(
            'note',
            $audit
        );
    }

    public function test_each_action_records_correct_admin(): void
    {
        $id = $this->createSupportRequest();

        $secondAdmin = $this->createUser(
            'admin'
        );

        $this->authenticate($this->adminId);

        $first = $this->registerAction($id);

        $first->assertStatus(201);

        $this->authenticate($secondAdmin);

        $second = $this->registerAction(
            $id,
            'resolved'
        );

        $second->assertStatus(201);

        $actions = $this->readActions($id);

        $this->assertSame(
            $this->adminId,
            $actions[
                $first->json('action.id')
            ]['actorId']
        );

        $this->assertSame(
            $secondAdmin,
            $actions[
                $second->json('action.id')
            ]['actorId']
        );
    }

    public function test_admin_can_read_attention_history(): void
    {
        $id = $this->createSupportRequest();

        $this->authenticate($this->adminId);

        $first = $this->registerAction($id);

        $first->assertStatus(201);

        $second = $this->registerAction(
            $id,
            'resolved'
        );

        $second->assertStatus(201);

        $response = $this->getJson(
            $this->actionUrl($id)
        );

        $response->assertOk()
            ->assertJsonPath(
                'supportRequestId',
                $id
            )
            ->assertJsonPath('count', 2)
            ->assertJsonCount(2, 'actions');

        $this->assertEqualsCanonicalizing(
            [
                $first->json('action.id'),
                $second->json('action.id'),
            ],
            array_column(
                $response->json('actions'),
                'id'
            )
        );

        foreach (
            $response->json('actions') as $action
        ) {
            $this->assertNotNull(
                $action['createdAt']
            );
        }

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get(
                'Cache-Control'
            )
        );
    }

    public function test_history_isolated_between_incidents(): void
    {
        $first = $this->createSupportRequest(
            $this->customerId
        );

        $second = $this->createSupportRequest(
            $this->otherCustomerId
        );

        $this->authenticate($this->adminId);

        $this->registerAction($first)
            ->assertStatus(201);

        $this->getJson(
            $this->actionUrl($first)
        )
            ->assertOk()
            ->assertJsonPath('count', 1);

        $this->getJson(
            $this->actionUrl($second)
        )
            ->assertOk()
            ->assertJsonPath('count', 0);

        $this->assertNoAttention($second);
    }

    public function test_unauthorized_roles_cannot_manage_incidents(): void
    {
        $id = $this->createSupportRequest();

        foreach ([
            $this->customerId,
            $this->otherCustomerId,
            $this->sellerId,
            $this->staffId,
        ] as $uid) {
            $this->authenticate($uid);

            $this->registerAction($id)
                ->assertStatus(403);

            $this->getJson(
                $this->actionUrl($id)
            )->assertStatus(403);
        }

        $this->assertNoAttention($id);
    }

    public function test_requests_without_token_are_rejected(): void
    {
        $id = $this->createSupportRequest();

        $this->flushHeaders();

        $this->registerAction($id)
            ->assertStatus(401);

        $this->getJson(
            $this->actionUrl($id)
        )->assertStatus(401);

        $this->assertNoAttention($id);
    }

    public function test_suspended_admin_cannot_manage_incidents(): void
    {
        $id = $this->createSupportRequest();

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

        $this->registerAction($id)
            ->assertStatus(403);

        $this->getJson(
            $this->actionUrl($id)
        )->assertStatus(403);

        $this->assertNoAttention($id);
    }

    public function test_protected_fields_cannot_be_modified(): void
    {
        $id = $this->createSupportRequest();

        $this->authenticate($this->adminId);

        foreach ([
            'userId',
            'orderId',
            'actorId',
            'actorRole',
            'createdAt',
            'resolvedBy',
            'resolution',
            'description',
        ] as $field) {
            $this->postJson(
                $this->actionUrl($id),
                [
                    'status' => 'in_progress',
                    'note' =>
                        'Se revisa la incidencia.',
                    $field => 'valor-no-autorizado',
                ]
            )->assertStatus(422);
        }

        $this->assertNoAttention($id);
    }

    public function test_invalid_attention_data_is_rejected(): void
    {
        $id = $this->createSupportRequest();

        $this->authenticate($this->adminId);

        foreach ([
            [
                'status' => 'invalid',
                'note' => 'Observacion de prueba.',
            ],
            [
                'status' => 'pending',
                'note' => 'Observacion de prueba.',
            ],
            [
                'status' => 'in_progress',
                'note' => 'Corta',
            ],
            [
                'status' => 'in_progress',
                'note' => str_repeat(' ', 20),
            ],
            [
                'status' => 'in_progress',
                'note' => str_repeat('a', 2001),
            ],
            [
                'status' => 'in_progress',
            ],
        ] as $data) {
            $this->postJson(
                $this->actionUrl($id),
                $data
            )->assertStatus(422);
        }

        $this->assertNoAttention($id);
    }

    public function test_nonexistent_incident_returns_404(): void
    {
        $this->authenticate($this->adminId);

        $id = 'hu15-missing-' .
            bin2hex(random_bytes(8));

        $this->registerAction($id)
            ->assertStatus(404);

        $this->getJson(
            $this->actionUrl($id)
        )->assertStatus(404);

        $this->assertFalse(
            $this->supportReference($id)
                ->snapshot()
                ->exists()
        );
    }

    public function test_invalid_history_parameters_are_rejected(): void
    {
        $id = $this->createSupportRequest();

        $this->authenticate($this->adminId);

        foreach ([
            '?limit=0',
            '?limit=51',
            '?limit=abc',
            '?userId=other',
        ] as $query) {
            $this->getJson(
                $this->actionUrl($id) . $query
            )->assertStatus(422);
        }
    }

    public function test_admin_can_limit_history(): void
    {
        $id = $this->createSupportRequest();

        $this->authenticate($this->adminId);

        $this->registerAction($id)
            ->assertStatus(201);

        $this->registerAction(
            $id,
            'resolved'
        )->assertStatus(201);

        $this->getJson(
            $this->actionUrl($id) . '?limit=1'
        )
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonCount(1, 'actions');
    }

    /**
     * Eliminar exclusivamente los datos de prueba.
     */
    protected function tearDown(): void
    {
        try {
            if (isset($this->firestore)) {
                foreach (
                    $this->supportIds as $id
                ) {
                    $reference =
                        $this->supportReference($id);

                    $actions = $reference
                        ->collection('actions')
                        ->documents();

                    foreach ($actions as $action) {
                        if ($action->exists()) {
                            $action->reference()
                                ->delete();
                        }
                    }

                    $audits = $this->firestore
                        ->collection('audit_logs')
                        ->where(
                            'resourceId',
                            '=',
                            $id
                        )
                        ->documents();

                    foreach ($audits as $audit) {
                        if ($audit->exists()) {
                            $audit->reference()
                                ->delete();
                        }
                    }

                    $reference->delete();
                }

                foreach (
                    $this->documents as $document
                ) {
                    $document->delete();
                }
            }
        } finally {
            parent::tearDown();
        }
    }
}