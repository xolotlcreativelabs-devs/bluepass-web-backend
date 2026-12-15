<?php

namespace Tests\Feature;

use Google\Cloud\Firestore\FirestoreClient;
use Kreait\Firebase\Auth\UserRecord;
use Kreait\Firebase\Contract\Auth;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\UnencryptedToken;
use Mockery;
use Tests\TestCase;

class AuthSessionRoleTest extends TestCase
{
    private FirestoreClient $firestore;

    private string $userId;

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

        $this->userId = 'auth-session-role-' .
            bin2hex(random_bytes(8));

        $this->authenticate();
    }

    protected function tearDown(): void
    {
        try {
            if (
                isset(
                    $this->firestore,
                    $this->userId
                )
            ) {
                $this->firestore
                    ->collection('users')
                    ->document($this->userId)
                    ->delete();
            }
        } finally {
            parent::tearDown();
        }
    }

    private function authenticate(
        bool $disabled = false,
        bool $emailVerified = true
    ): void {
        $token = Mockery::mock(
            UnencryptedToken::class
        );

        $token->shouldReceive('claims')
            ->andReturn(
                new DataSet([
                    'sub' => $this->userId,
                    'auth_time' => time() - 60,
                ], '')
            );

        $user = UserRecord::fromResponseData([
            'localId' => $this->userId,
            'email' => $this->userId . '@example.com',
            'emailVerified' => $emailVerified,
            'disabled' => $disabled,
            'createdAt' => '2026-11-12T12:00:00Z',
        ]);

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->with('session-role-test-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($this->userId)
            ->andReturn($user);

        $this->app->instance(Auth::class, $auth);
    }

    private function createProfile(
        array $changes = [],
        array $removeFields = []
    ): void {
        $profile = array_merge([
            'name' => 'Usuario de prueba',
            'email' => $this->userId . '@example.com',
            'authSubject' => $this->userId,
            'role' => 'customer',
            'status' => 'active',
        ], $changes);

        foreach ($removeFields as $field) {
            unset($profile[$field]);
        }

        $this->firestore
            ->collection('users')
            ->document($this->userId)
            ->set($profile);
    }

    private function login()
    {
        return $this->postJson(
            '/api/auth/session',
            [
                'idToken' => 'session-role-test-token',
            ]
        );
    }

    private function assertAllowedRole(
        string $role
    ): void {
        $this->createProfile([
            'role' => $role,
        ]);

        $this->login()
            ->assertStatus(200)
            ->assertJsonPath(
                'user.id',
                $this->userId
            )
            ->assertJsonPath(
                'user.role',
                $role
            )
            ->assertJsonPath(
                'user.status',
                'active'
            );
    }

    public function test_customer_can_start_session(): void
    {
        $this->assertAllowedRole('customer');
    }

    public function test_seller_can_start_session(): void
    {
        $this->assertAllowedRole('seller');
    }

    public function test_staff_can_start_session(): void
    {
        $this->assertAllowedRole('staff');
    }

    public function test_admin_can_start_session(): void
    {
        $this->assertAllowedRole('admin');
    }

    public function test_unknown_role_is_rejected(): void
    {
        $this->createProfile([
            'role' => 'superadmin',
        ]);

        $this->login()->assertStatus(403);
    }

    public function test_missing_role_is_rejected(): void
    {
        $this->createProfile(
            removeFields: ['role']
        );

        $this->login()->assertStatus(403);
    }

    public function test_null_role_is_rejected(): void
    {
        $this->createProfile([
            'role' => null,
        ]);

        $this->login()->assertStatus(403);
    }

    public function test_array_role_is_rejected(): void
    {
        $this->createProfile([
            'role' => ['admin'],
        ]);

        $this->login()->assertStatus(403);
    }

    public function test_uppercase_role_is_rejected(): void
    {
        $this->createProfile([
            'role' => 'ADMIN',
        ]);

        $this->login()->assertStatus(403);
    }

    public function test_suspended_seller_cannot_start_session(): void
    {
        $this->createProfile([
            'role' => 'seller',
            'status' => 'suspended',
        ]);

        $this->login()->assertStatus(403);
    }

    public function test_inactive_staff_cannot_start_session(): void
    {
        $this->createProfile([
            'role' => 'staff',
            'status' => 'inactive',
        ]);

        $this->login()->assertStatus(403);
    }

    public function test_deletion_pending_account_cannot_start_session(): void
    {
        $this->createProfile([
            'status' => 'deletion_pending',
        ]);

        $this->login()->assertStatus(403);
    }

    public function test_disabled_admin_cannot_start_session(): void
    {
        $this->createProfile([
            'role' => 'admin',
        ]);

        $this->authenticate(
            disabled: true
        );

        $this->login()->assertStatus(403);
    }

    public function test_unverified_seller_cannot_start_session(): void
    {
        $this->createProfile([
            'role' => 'seller',
        ]);

        $this->authenticate(
            emailVerified: false
        );

        $this->login()->assertStatus(403);
    }

    public function test_inconsistent_identity_is_rejected(): void
    {
        $this->createProfile([
            'authSubject' => 'otro-usuario',
        ]);

        $this->login()->assertStatus(403);
    }

    public function test_missing_profile_is_not_created(): void
    {
        $this->login()->assertStatus(404);

        $snapshot = $this->firestore
            ->collection('users')
            ->document($this->userId)
            ->snapshot();

        $this->assertFalse(
            $snapshot->exists()
        );
    }

    public function test_missing_name_is_rejected(): void
    {
        $this->createProfile(
            removeFields: ['name']
        );

        $this->login()->assertStatus(409);
    }

    public function test_missing_email_is_rejected(): void
    {
        $this->createProfile(
            removeFields: ['email']
        );

        $this->login()->assertStatus(409);
    }

    public function test_blank_name_is_rejected(): void
    {
        $this->createProfile([
            'name' => '   ',
        ]);

        $this->login()->assertStatus(409);
    }

    public function test_sensitive_fields_are_not_exposed(): void
    {
        $this->createProfile([
            'password' => 'valor-de-prueba',
            'internalToken' => 'token-de-prueba',
            'privateNotes' => 'informacion-interna',
        ]);

        $response = $this->login()
            ->assertStatus(200);

        $user = $response->json('user');

        $this->assertEqualsCanonicalizing(
            [
                'id',
                'name',
                'email',
                'role',
                'status',
            ],
            array_keys($user)
        );
    }

    public function test_session_response_disables_cache(): void
    {
        $this->createProfile();

        $response = $this->login()
            ->assertStatus(200);

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get(
                'Cache-Control'
            )
        );
    }
}