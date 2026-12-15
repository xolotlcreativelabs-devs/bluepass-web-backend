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

class AdminUserControllerTest extends TestCase
{
    private FirestoreClient $firestore;

    private array $documents = [];

    private string $adminId;

    protected function setUp(): void
    {
        parent::setUp();

        // Impedir pruebas contra Firebase real.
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

        // Utilizar el emulador en todos los controladores.
        $this->app->instance(
            FirestoreClient::class,
            $this->firestore
        );

        // Impedir el uso de Firebase Authentication real.
        $this->app->instance(
            Auth::class,
            Mockery::mock(Auth::class)
        );

        $this->adminId = $this->createUser('admin');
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

                foreach ($this->documents as $document) {
                    $document->delete();
                }
            }
        } finally {
            parent::tearDown();
        }
    }

    /**
     * Crear un usuario temporal en el emulador.
     */
    private function createUser(
        string $role = 'customer',
        string $status = 'active',
        array $changes = []
    ): string {
        $id = 'admin-users-test-' .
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
            ->with('admin-users-test-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(Auth::class, $auth);

        $this->withToken(
            'admin-users-test-token'
        );
    }

    private function readUser(string $id): array
    {
        return $this->firestore
            ->collection('users')
            ->document($id)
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

    public function test_guest_cannot_list_users(): void
    {
        $this->getJson('/api/admin/users')
            ->assertStatus(401);
    }

    public function test_guest_cannot_update_users(): void
    {
        $id = $this->createUser();

        $this->patchJson(
            "/api/admin/users/$id/status",
            ['status' => 'suspended']
        )->assertStatus(401);

        $this->assertSame(
            'active',
            $this->readUser($id)['status']
        );
    }

    public function test_customer_cannot_list_users(): void
    {
        $this->authenticate(
            $this->createUser('customer')
        );

        $this->getJson('/api/admin/users')
            ->assertStatus(403);
    }

    public function test_seller_cannot_list_users(): void
    {
        $this->authenticate(
            $this->createUser('seller')
        );

        $this->getJson('/api/admin/users')
            ->assertStatus(403);
    }

    public function test_staff_cannot_list_users(): void
    {
        $this->authenticate(
            $this->createUser('staff')
        );

        $this->getJson('/api/admin/users')
            ->assertStatus(403);
    }

    public function test_suspended_admin_cannot_access(): void
    {
        $this->authenticate(
            $this->createUser(
                'admin',
                'suspended'
            )
        );

        $this->getJson('/api/admin/users')
            ->assertStatus(403);
    }

    public function test_inactive_admin_cannot_access(): void
    {
        $this->authenticate(
            $this->createUser(
                'admin',
                'inactive'
            )
        );

        $this->getJson('/api/admin/users')
            ->assertStatus(403);
    }

    public function test_disabled_firebase_admin_cannot_access(): void
    {
        $this->authenticate(
            $this->adminId,
            disabled: true
        );

        $this->getJson('/api/admin/users')
            ->assertStatus(403);
    }

    public function test_unverified_admin_cannot_access(): void
    {
        $this->authenticate(
            $this->adminId,
            emailVerified: false
        );

        $this->getJson('/api/admin/users')
            ->assertStatus(403);
    }

    public function test_admin_can_list_users(): void
    {
        $this->authenticate($this->adminId);

        $this->createUser();
        $this->createUser('seller');

        $this->getJson('/api/admin/users?limit=50')
            ->assertStatus(200)
            ->assertJsonStructure([
                'message',
                'users',
                'count',
                'pagination' => [
                    'limit',
                    'hasNextPage',
                    'nextCursor',
                ],
            ]);
    }

    public function test_admin_can_paginate_users(): void
    {
        $this->authenticate($this->adminId);

        $this->createUser();
        $this->createUser();

        $first = $this->getJson(
            '/api/admin/users?limit=1'
        )->assertStatus(200)
            ->assertJsonPath(
                'pagination.hasNextPage',
                true
            )
            ->json();

        $cursor = $first['pagination']['nextCursor'];

        $this->assertNotNull($cursor);

        $second = $this->getJson(
            '/api/admin/users?limit=1&cursor=' .
            urlencode($cursor)
        )->assertStatus(200)
            ->json();

        $firstIds = array_column(
            $first['users'],
            'id'
        );

        $secondIds = array_column(
            $second['users'],
            'id'
        );

        $this->assertSame(
            [],
            array_values(
                array_intersect(
                    $firstIds,
                    $secondIds
                )
            )
        );
    }

    public function test_admin_can_view_user(): void
    {
        $this->authenticate($this->adminId);

        $id = $this->createUser('seller');

        $this->getJson("/api/admin/users/$id")
            ->assertStatus(200)
            ->assertJsonPath('user.id', $id)
            ->assertJsonPath('user.role', 'seller')
            ->assertJsonPath('user.status', 'active');
    }

    public function test_sensitive_fields_are_not_exposed(): void
    {
        $this->authenticate($this->adminId);

        $id = $this->createUser(
            changes: [
                'password' => 'dato-ficticio',
                'token' => 'token-ficticio',
                'secret' => 'secreto-ficticio',
            ]
        );

        $response = $this->getJson(
            "/api/admin/users/$id"
        )->assertStatus(200);

        $user = $response->json('user');

        $this->assertArrayNotHasKey(
            'password',
            $user
        );

        $this->assertArrayNotHasKey(
            'token',
            $user
        );

        $this->assertArrayNotHasKey(
            'secret',
            $user
        );

        $this->assertArrayNotHasKey(
            'authSubject',
            $user
        );
    }

    public function test_invalid_limit_is_rejected(): void
    {
        $this->authenticate($this->adminId);

        $this->getJson('/api/admin/users?limit=100')
            ->assertStatus(422);
    }

    public function test_unknown_parameters_are_rejected(): void
    {
        $this->authenticate($this->adminId);

        $this->getJson('/api/admin/users?secret=true')
            ->assertStatus(422);
    }

    public function test_missing_user_returns_404(): void
    {
        $this->authenticate($this->adminId);

        $id = 'missing-' . bin2hex(random_bytes(8));

        $this->getJson("/api/admin/users/$id")
            ->assertStatus(404);
    }

    public function test_inconsistent_profile_is_not_exposed(): void
    {
        $this->authenticate($this->adminId);

        $id = $this->createUser(
            changes: [
                'authSubject' => 'different-uid',
            ]
        );

        $this->getJson("/api/admin/users/$id")
            ->assertStatus(404);
    }

    public function test_customer_cannot_change_roles(): void
    {
        $id = $this->createUser();

        $this->authenticate($id);

        $this->patchJson(
            "/api/admin/users/$id/role",
            ['role' => 'seller']
        )->assertStatus(403);

        $this->assertSame(
            'customer',
            $this->readUser($id)['role']
        );
    }

    public function test_admin_can_assign_seller_role(): void
    {
        $this->authenticate($this->adminId);

        $id = $this->createUser();

        $this->patchJson(
            "/api/admin/users/$id/role",
            ['role' => 'seller']
        )->assertStatus(200)
            ->assertJsonPath('changed', true)
            ->assertJsonPath('user.role', 'seller');

        $this->assertSame(
            'seller',
            $this->readUser($id)['role']
        );

        $audits = $this->readAudits();

        $this->assertCount(1, $audits);

        $this->assertSame(
            'users',
            $audits[0]['resourceType']
        );

        $this->assertSame(
            $id,
            $audits[0]['resourceId']
        );

        $this->assertSame(
            ['role'],
            $audits[0]['changedFields']
        );

        $this->assertSame(
            'customer',
            $audits[0]['previousValue']
        );

        $this->assertSame(
            'seller',
            $audits[0]['newValue']
        );
    }

    public function test_admin_can_assign_staff_role(): void
    {
        $this->authenticate($this->adminId);

        $id = $this->createUser();

        $this->patchJson(
            "/api/admin/users/$id/role",
            ['role' => 'staff']
        )->assertStatus(200)
            ->assertJsonPath('user.role', 'staff');

        $this->assertSame(
            'staff',
            $this->readUser($id)['role']
        );
    }

    public function test_admin_role_cannot_be_granted(): void
    {
        $this->authenticate($this->adminId);

        $id = $this->createUser();

        $this->patchJson(
            "/api/admin/users/$id/role",
            ['role' => 'admin']
        )->assertStatus(422);

        $this->assertSame(
            'customer',
            $this->readUser($id)['role']
        );

        $this->assertCount(
            0,
            $this->readAudits()
        );
    }

    public function test_admin_cannot_modify_own_status(): void
    {
        $this->authenticate($this->adminId);

        $this->patchJson(
            "/api/admin/users/{$this->adminId}/status",
            ['status' => 'suspended']
        )->assertStatus(403);

        $this->assertSame(
            'active',
            $this->readUser($this->adminId)['status']
        );
    }

    public function test_admin_cannot_modify_another_admin(): void
    {
        $this->authenticate($this->adminId);

        $id = $this->createUser('admin');

        $this->patchJson(
            "/api/admin/users/$id/status",
            ['status' => 'inactive']
        )->assertStatus(403);

        $this->patchJson(
            "/api/admin/users/$id/role",
            ['role' => 'customer']
        )->assertStatus(403);
    }

    public function test_admin_can_suspend_user(): void
    {
        $this->authenticate($this->adminId);

        $id = $this->createUser();

        $this->patchJson(
            "/api/admin/users/$id/status",
            ['status' => 'suspended']
        )->assertStatus(200)
            ->assertJsonPath(
                'user.status',
                'suspended'
            );

        $this->assertSame(
            'suspended',
            $this->readUser($id)['status']
        );

        $audits = $this->readAudits();

        $this->assertCount(1, $audits);

        $this->assertSame(
            ['status'],
            $audits[0]['changedFields']
        );

        $this->assertSame(
            'active',
            $audits[0]['previousValue']
        );

        $this->assertSame(
            'suspended',
            $audits[0]['newValue']
        );
    }

    public function test_admin_can_disable_seller(): void
    {
        $this->authenticate($this->adminId);

        $id = $this->createUser('seller');

        $this->patchJson(
            "/api/admin/users/$id/status",
            ['status' => 'inactive']
        )->assertStatus(200)
            ->assertJsonPath('user.status', 'inactive');

        $this->assertSame(
            'inactive',
            $this->readUser($id)['status']
        );
    }

    public function test_admin_can_reactivate_seller(): void
    {
        $this->authenticate($this->adminId);

        $id = $this->createUser(
            'seller',
            'inactive'
        );

        $this->patchJson(
            "/api/admin/users/$id/status",
            ['status' => 'active']
        )->assertStatus(200)
            ->assertJsonPath('user.status', 'active');

        $this->assertSame(
            'active',
            $this->readUser($id)['status']
        );
    }

    public function test_inactive_user_cannot_receive_role(): void
    {
        $this->authenticate($this->adminId);

        $id = $this->createUser(
            'customer',
            'inactive'
        );

        $this->patchJson(
            "/api/admin/users/$id/role",
            ['role' => 'seller']
        )->assertStatus(409);
    }

    public function test_deletion_pending_account_is_protected(): void
    {
        $this->authenticate($this->adminId);

        $id = $this->createUser(
            'customer',
            'deletion_pending'
        );

        $this->patchJson(
            "/api/admin/users/$id/status",
            ['status' => 'active']
        )->assertStatus(409);

        $this->assertSame(
            'deletion_pending',
            $this->readUser($id)['status']
        );
    }

    public function test_deletion_pending_cannot_be_assigned(): void
    {
        $this->authenticate($this->adminId);

        $id = $this->createUser();

        $this->patchJson(
            "/api/admin/users/$id/status",
            ['status' => 'deletion_pending']
        )->assertStatus(422);
    }

    public function test_seller_role_change_requires_review(): void
    {
        $this->authenticate($this->adminId);

        $id = $this->createUser('seller');

        $this->patchJson(
            "/api/admin/users/$id/role",
            ['role' => 'customer']
        )->assertStatus(409);

        $this->assertSame(
            'seller',
            $this->readUser($id)['role']
        );
    }

    public function test_protected_fields_cannot_be_updated(): void
    {
        $this->authenticate($this->adminId);

        $id = $this->createUser();

        $this->patchJson(
            "/api/admin/users/$id/status",
            [
                'status' => 'suspended',
                'role' => 'admin',
                'authSubject' => 'another-user',
            ]
        )->assertStatus(422);

        $user = $this->readUser($id);

        $this->assertSame(
            'customer',
            $user['role']
        );

        $this->assertSame(
            'active',
            $user['status']
        );
    }

    public function test_repeated_status_does_not_create_audit(): void
    {
        $this->authenticate($this->adminId);

        $id = $this->createUser();

        $this->patchJson(
            "/api/admin/users/$id/status",
            ['status' => 'active']
        )->assertStatus(200)
            ->assertJsonPath('changed', false);

        $this->assertCount(
            0,
            $this->readAudits()
        );
    }

    public function test_suspended_seller_cannot_access_profile(): void
    {
        $id = $this->createUser(
            'seller',
            'suspended'
        );

        $this->authenticate($id);

        $this->getJson('/api/users/me')
            ->assertStatus(403);
    }

    public function test_active_seller_can_access_profile(): void
    {
        $id = $this->createUser('seller');

        $this->authenticate($id);

        $this->getJson('/api/users/me')
            ->assertStatus(200)
            ->assertJsonPath('user.id', $id)
            ->assertJsonPath('user.role', 'seller');
    }

    public function test_seller_cannot_prepare_user_audit(): void
    {
        $audit = (new AuditLogger())->prepare(
            'updated',
            'users',
            'target-user',
            'seller-user',
            'seller',
            ['role']
        );

        $this->assertNull($audit);
    }

    public function test_user_audit_filters_sensitive_fields(): void
    {
        $audit = (new AuditLogger())->prepare(
            'updated',
            'users',
            'target-user',
            $this->adminId,
            'admin',
            [
                'role',
                'password',
                'status',
                'token',
                'secret',
            ]
        );

        $this->assertIsArray($audit);

        $this->assertSame(
            ['role', 'status'],
            $audit['changedFields']
        );
    }
}