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

class SellerProfileTest extends TestCase
{
    private FirestoreClient $firestore;

    private array $documents = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Ejecutar exclusivamente con el emulador.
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

        // Evitar conexiones con Firebase Authentication real.
        $this->app->instance(
            Auth::class,
            Mockery::mock(Auth::class)
        );
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->firestore)) {
                foreach ($this->documents as $document) {
                    $document->delete();
                }
            }
        } finally {
            parent::tearDown();
        }
    }

    /**
     * Crear un perfil temporal.
     */
    private function createUser(
        string $role = 'seller',
        string $status = 'active',
        array $changes = []
    ): string {
        $id = 'seller-profile-test-' .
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
            'role' => $role,
            'status' => $status,
            'authSubject' => $id,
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
            ->with('seller-profile-test-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(Auth::class, $auth);

        $this->withToken(
            'seller-profile-test-token'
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

    public function test_guest_cannot_view_seller_profile(): void
    {
        $this->getJson('/api/seller/profile')
            ->assertStatus(401);
    }

    public function test_guest_cannot_update_seller_profile(): void
    {
        $this->patchJson('/api/seller/profile', [
            'name' => 'Nombre no autorizado',
        ])->assertStatus(401);
    }

    public function test_seller_can_view_own_profile(): void
    {
        $id = $this->createUser();

        $this->authenticate($id);

        $this->getJson('/api/seller/profile')
            ->assertStatus(200)
            ->assertJsonPath('user.id', $id)
            ->assertJsonPath('user.role', 'seller')
            ->assertJsonPath('user.status', 'active')
            ->assertJsonPath(
                'user.email',
                $id . '@example.com'
            );
    }

    public function test_seller_can_update_own_name(): void
    {
        $id = $this->createUser();

        $this->authenticate($id);

        $this->patchJson('/api/seller/profile', [
            'name' => '  Organizador actualizado  ',
        ])->assertStatus(200)
            ->assertJsonPath('user.id', $id)
            ->assertJsonPath(
                'user.name',
                'Organizador actualizado'
            );

        $profile = $this->readUser($id);

        $this->assertSame(
            'Organizador actualizado',
            $profile['name']
        );

        $this->assertSame(
            'seller',
            $profile['role']
        );

        $this->assertSame(
            'active',
            $profile['status']
        );

        $this->assertSame(
            $id,
            $profile['authSubject']
        );
    }

    public function test_customer_cannot_view_seller_profile(): void
    {
        $id = $this->createUser('customer');

        $this->authenticate($id);

        $this->getJson('/api/seller/profile')
            ->assertStatus(403);
    }

    public function test_customer_cannot_update_seller_profile(): void
    {
        $id = $this->createUser('customer');

        $this->authenticate($id);

        $this->patchJson('/api/seller/profile', [
            'name' => 'Nombre actualizado',
        ])->assertStatus(403);

        $this->assertSame(
            'Usuario de prueba',
            $this->readUser($id)['name']
        );
    }

    public function test_staff_cannot_view_seller_profile(): void
    {
        $id = $this->createUser('staff');

        $this->authenticate($id);

        $this->getJson('/api/seller/profile')
            ->assertStatus(403);
    }

    public function test_staff_cannot_update_seller_profile(): void
    {
        $id = $this->createUser('staff');

        $this->authenticate($id);

        $this->patchJson('/api/seller/profile', [
            'name' => 'Nombre actualizado',
        ])->assertStatus(403);
    }

    public function test_admin_cannot_use_seller_profile(): void
    {
        $id = $this->createUser('admin');

        $this->authenticate($id);

        $this->getJson('/api/seller/profile')
            ->assertStatus(403);

        $this->patchJson('/api/seller/profile', [
            'name' => 'Nombre actualizado',
        ])->assertStatus(403);
    }

    public function test_suspended_seller_cannot_view_profile(): void
    {
        $id = $this->createUser(
            'seller',
            'suspended'
        );

        $this->authenticate($id);

        $this->getJson('/api/seller/profile')
            ->assertStatus(403);
    }

    public function test_inactive_seller_cannot_update_profile(): void
    {
        $id = $this->createUser(
            'seller',
            'inactive'
        );

        $this->authenticate($id);

        $this->patchJson('/api/seller/profile', [
            'name' => 'Nombre actualizado',
        ])->assertStatus(403);

        $this->assertSame(
            'Usuario de prueba',
            $this->readUser($id)['name']
        );
    }

    public function test_disabled_firebase_seller_cannot_access(): void
    {
        $id = $this->createUser();

        $this->authenticate(
            $id,
            disabled: true
        );

        $this->getJson('/api/seller/profile')
            ->assertStatus(403);
    }

    public function test_unverified_seller_cannot_access(): void
    {
        $id = $this->createUser();

        $this->authenticate(
            $id,
            emailVerified: false
        );

        $this->getJson('/api/seller/profile')
            ->assertStatus(403);
    }

    public function test_seller_cannot_view_another_profile(): void
    {
        $first = $this->createUser();

        $second = $this->createUser(
            changes: [
                'name' => 'Segundo vendedor',
            ]
        );

        $this->authenticate($first);

        // Un identificador externo no cambia la identidad.
        $this->getJson(
            '/api/seller/profile?userId=' . $second
        )->assertStatus(200)
            ->assertJsonPath('user.id', $first)
            ->assertJsonPath(
                'user.name',
                'Usuario de prueba'
            );
    }

    public function test_seller_cannot_update_another_profile(): void
    {
        $first = $this->createUser();

        $second = $this->createUser(
            changes: [
                'name' => 'Segundo vendedor',
            ]
        );

        $this->authenticate($first);

        $this->patchJson('/api/seller/profile', [
            'name' => 'Cambio no autorizado',
            'userId' => $second,
        ])->assertStatus(422);

        $this->assertSame(
            'Segundo vendedor',
            $this->readUser($second)['name']
        );

        $this->assertSame(
            'Usuario de prueba',
            $this->readUser($first)['name']
        );
    }

    public function test_update_does_not_modify_other_sellers(): void
    {
        $first = $this->createUser();

        $second = $this->createUser(
            changes: [
                'name' => 'Segundo vendedor',
            ]
        );

        $this->authenticate($first);

        $this->patchJson('/api/seller/profile', [
            'name' => 'Primer vendedor actualizado',
        ])->assertStatus(200);

        $this->assertSame(
            'Primer vendedor actualizado',
            $this->readUser($first)['name']
        );

        $this->assertSame(
            'Segundo vendedor',
            $this->readUser($second)['name']
        );
    }

    public function test_seller_cannot_change_protected_fields(): void
    {
        $id = $this->createUser();

        $this->authenticate($id);

        $this->patchJson('/api/seller/profile', [
            'name' => 'Nombre actualizado',
            'role' => 'admin',
            'status' => 'active',
            'email' => 'otro@example.com',
            'authSubject' => 'otro-usuario',
        ])->assertStatus(422);

        $profile = $this->readUser($id);

        $this->assertSame(
            'seller',
            $profile['role']
        );

        $this->assertSame(
            $id,
            $profile['authSubject']
        );

        $this->assertSame(
            $id . '@example.com',
            $profile['email']
        );

        $this->assertSame(
            'Usuario de prueba',
            $profile['name']
        );
    }

    public function test_seller_cannot_use_admin_user_management(): void
    {
        $id = $this->createUser();

        $this->authenticate($id);

        $this->getJson('/api/admin/users')
            ->assertStatus(403);

        $this->patchJson(
            "/api/admin/users/$id/status",
            ['status' => 'active']
        )->assertStatus(403);

        $this->patchJson(
            "/api/admin/users/$id/role",
            ['role' => 'admin']
        )->assertStatus(403);
    }

    public function test_profile_does_not_expose_sensitive_fields(): void
    {
        $id = $this->createUser(
            changes: [
                'password' => 'dato-ficticio',
                'token' => 'token-ficticio',
                'secret' => 'secreto-ficticio',
            ]
        );

        $this->authenticate($id);

        $response = $this->getJson(
            '/api/seller/profile'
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

    public function test_seller_profile_rejects_invalid_name(): void
    {
        $id = $this->createUser();

        $this->authenticate($id);

        $this->patchJson('/api/seller/profile', [
            'name' => 'A',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['name']);
    }

    public function test_seller_profile_rejects_blank_name(): void
    {
        $id = $this->createUser();

        $this->authenticate($id);

        $this->patchJson('/api/seller/profile', [
            'name' => '   ',
        ])->assertStatus(422);
    }

    public function test_seller_profile_rejects_long_name(): void
    {
        $id = $this->createUser();

        $this->authenticate($id);

        $this->patchJson('/api/seller/profile', [
            'name' => str_repeat('A', 101),
        ])->assertStatus(422);
    }

    public function test_seller_profile_rejects_inconsistent_identity(): void
    {
        $id = $this->createUser(
            changes: [
                'authSubject' => 'another-user',
            ]
        );

        $this->authenticate($id);

        $this->getJson('/api/seller/profile')
            ->assertStatus(403);
    }
}