<?php

declare(strict_types=1);

namespace Tests\Feature;

use Google\Cloud\Firestore\FirestoreClient;
use Kreait\Firebase\Auth\UserRecord;
use Kreait\Firebase\Contract\Auth;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\UnencryptedToken;
use Mockery;
use Tests\TestCase;

class GoogleAuthIntegrationTest extends TestCase
{
    private ?FirestoreClient $firestore = null;

    private string $uid;

    private string $email;

    private const TOKEN = 'google-auth-test-token';

    protected function setUp(): void
    {
        parent::setUp();

        // Proteger Firebase real.
        if (
            !app()->environment('testing') ||
            getenv('FIRESTORE_EMULATOR_HOST')
                !== '127.0.0.1:8080' ||
            getenv('GOOGLE_CLOUD_PROJECT')
                !== 'demo-bluepass-hu04'
        ) {
            $this->fail(
                'Estas pruebas requieren Firestore Emulator.'
            );
        }

        $firestore = new FirestoreClient([
            'projectId' => 'demo-bluepass-hu04',
            'transport' => 'rest',
        ]);

        $this->assertSame(
            'projects/demo-bluepass-hu04/databases/(default)/documents/users',
            $firestore->collection('users')->name()
        );

        $this->firestore = $firestore;

        $this->app->instance(
            FirestoreClient::class,
            $firestore
        );

        $this->uid = 'google-auth-test-' .
            bin2hex(random_bytes(8));

        $this->email = $this->uid .
            '@example.test';

        $this->authenticate();
    }

    private function authenticate(
        string $provider = 'google.com',
        bool $emailVerified = true,
        bool $disabled = false,
        ?string $displayName = 'Usuario Google DEMO',
        ?string $email = null
    ): void {
        $token = Mockery::mock(
            UnencryptedToken::class
        );

        $token->shouldReceive('claims')
            ->andReturn(
                new DataSet([
                    'sub' => $this->uid,
                    'auth_time' => time() - 60,
                    'firebase' => [
                        'sign_in_provider' => $provider,
                    ],
                ], '')
            );

        $user = UserRecord::fromResponseData([
            'localId' => $this->uid,
            'email' => $email ?? $this->email,
            'emailVerified' => $emailVerified,
            'disabled' => $disabled,
            'displayName' => $displayName,
            'createdAt' => '2026-12-14T12:00:00Z',
        ]);

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->with(self::TOKEN, true)
            ->andReturn($token);

        $auth->shouldReceive('verifyIdToken')
            ->with(self::TOKEN, false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($this->uid)
            ->andReturn($user);

        $this->app->instance(Auth::class, $auth);
    }

    private function profileReference()
    {
        return $this->firestore
            ->collection('users')
            ->document($this->uid);
    }

    private function createProfile(
        array $changes = []
    ): void {
        $profile = array_merge([
            'name' => 'Usuario BluePass DEMO',
            'email' => $this->email,
            'role' => 'customer',
            'status' => 'active',
            'authSubject' => $this->uid,
        ], $changes);

        $this->profileReference()->create(
            $profile
        );
    }

    private function login(
        array $extra = []
    ) {
        return $this->postJson(
            '/api/auth/session',
            array_merge([
                'idToken' => self::TOKEN,
            ], $extra)
        );
    }

    private function register(
        array $extra = []
    ) {
        return $this->postJson(
            '/api/auth/register',
            array_merge([
                'idToken' => self::TOKEN,
                'name' => 'Usuario Google DEMO',
            ], $extra)
        );
    }

    private function auditRecords(): array
    {
        $records = [];

        $documents = $this->firestore
            ->collection('audit_logs')
            ->where('actorId', '=', $this->uid)
            ->documents();

        foreach ($documents as $document) {
            if ($document->exists()) {
                $records[$document->id()] =
                    $document->data();
            }
        }

        return $records;
    }

    public function test_existing_google_customer_can_login(): void
    {
        $this->createProfile();

        $this->login()
            ->assertOk()
            ->assertJsonPath(
                'user.id',
                $this->uid
            )
            ->assertJsonPath(
                'user.role',
                'customer'
            )
            ->assertJsonPath(
                'user.status',
                'active'
            );
    }

    public function test_google_login_preserves_original_profile(): void
    {
        $this->createProfile();

        $before = $this->profileReference()
            ->snapshot()
            ->data();

        $this->login()
            ->assertOk()
            ->assertJsonPath(
                'user.name',
                'Usuario BluePass DEMO'
            );

        $after = $this->profileReference()
            ->snapshot()
            ->data();

        $this->assertEquals(
            $before,
            $after
        );

        $this->assertCount(
            0,
            $this->auditRecords()
        );
    }

    public function test_new_google_user_requires_registration(): void
    {
        $this->login()
            ->assertStatus(404)
            ->assertJsonPath(
                'code',
                'REGISTRATION_REQUIRED'
            )
            ->assertJsonPath(
                'registrationRequired',
                true
            )
            ->assertJsonPath(
                'provider',
                'google.com'
            )
            ->assertJsonPath(
                'registrationData.name',
                'Usuario Google DEMO'
            )
            ->assertJsonPath(
                'registrationData.email',
                $this->email
            )
            ->assertJsonPath(
                'registrationData.emailVerified',
                true
            );
    }

    public function test_google_login_does_not_create_profile(): void
    {
        $this->login()
            ->assertStatus(404);

        $this->assertFalse(
            $this->profileReference()
                ->snapshot()
                ->exists()
        );

        $this->assertCount(
            0,
            $this->auditRecords()
        );
    }

    public function test_google_user_can_complete_registration(): void
    {
        $this->login()
            ->assertStatus(404);

        $this->register()
            ->assertStatus(201)
            ->assertJsonPath(
                'user.id',
                $this->uid
            )
            ->assertJsonPath(
                'user.email',
                $this->email
            )
            ->assertJsonPath(
                'user.role',
                'customer'
            )
            ->assertJsonPath(
                'user.status',
                'active'
            )
            ->assertJsonPath(
                'emailVerificationRequired',
                false
            );

        $profile = $this->profileReference()
            ->snapshot()
            ->data();

        $this->assertSame(
            $this->uid,
            $profile['authSubject']
        );

        $this->login()
            ->assertOk()
            ->assertJsonPath(
                'user.id',
                $this->uid
            );
    }

    public function test_google_registration_creates_audit(): void
    {
        $this->register()
            ->assertStatus(201);

        $records = array_values(
            $this->auditRecords()
        );

        $this->assertCount(
            1,
            $records
        );

        $audit = $records[0];

        $this->assertSame(
            'account_registration',
            $audit['action']
        );

        $this->assertSame(
            $this->uid,
            $audit['actorId']
        );

        $this->assertSame(
            $this->uid,
            $audit['resourceId']
        );

        $this->assertSame(
            'customer',
            $audit['actorRole']
        );

        $this->assertSame(
            'success',
            $audit['result']
        );
    }

    public function test_google_registration_cannot_be_duplicated(): void
    {
        $this->register()
            ->assertStatus(201);

        $this->register()
            ->assertStatus(409);

        $this->assertCount(
            1,
            $this->auditRecords()
        );
    }

    public function test_google_registration_ignores_protected_fields(): void
    {
        $this->register([
            'role' => 'admin',
            'status' => 'suspended',
            'email' => 'otro@example.test',
            'authSubject' => 'otro-usuario',
        ])
            ->assertStatus(201)
            ->assertJsonPath(
                'user.role',
                'customer'
            )
            ->assertJsonPath(
                'user.status',
                'active'
            )
            ->assertJsonPath(
                'user.email',
                $this->email
            );

        $profile = $this->profileReference()
            ->snapshot()
            ->data();

        $this->assertSame(
            $this->uid,
            $profile['authSubject']
        );
    }

    public function test_suspended_google_customer_is_denied(): void
    {
        $this->createProfile([
            'status' => 'suspended',
        ]);

        $this->login()
            ->assertStatus(403);
    }

    public function test_inactive_google_customer_is_denied(): void
    {
        $this->createProfile([
            'status' => 'inactive',
        ]);

        $this->login()
            ->assertStatus(403);
    }

    public function test_deletion_pending_google_account_is_denied(): void
    {
        $this->createProfile([
            'status' => 'deletion_pending',
        ]);

        $this->login()
            ->assertStatus(403);
    }

    public function test_disabled_google_account_is_denied(): void
    {
        $this->authenticate(
            disabled: true
        );

        $this->login()
            ->assertStatus(403);
    }

    public function test_unverified_google_email_is_denied(): void
    {
        $this->authenticate(
            emailVerified: false
        );

        $this->login()
            ->assertStatus(403);

        $this->assertFalse(
            $this->profileReference()
                ->snapshot()
                ->exists()
        );
    }

    public function test_google_user_with_invalid_role_is_denied(): void
    {
        $this->createProfile([
            'role' => 'superadmin',
        ]);

        $this->login()
            ->assertStatus(403);
    }

    public function test_google_user_with_inconsistent_identity_is_denied(): void
    {
        $this->createProfile([
            'authSubject' => 'otro-usuario',
        ]);

        $this->login()
            ->assertStatus(403);
    }

    public function test_existing_google_admin_retains_role(): void
    {
        $this->createProfile([
            'role' => 'admin',
        ]);

        $this->login()
            ->assertOk()
            ->assertJsonPath(
                'user.role',
                'admin'
            );
    }

    public function test_existing_google_seller_retains_role(): void
    {
        $this->createProfile([
            'role' => 'seller',
        ]);

        $this->login()
            ->assertOk()
            ->assertJsonPath(
                'user.role',
                'seller'
            );
    }

    public function test_existing_google_staff_retains_role(): void
    {
        $this->createProfile([
            'role' => 'staff',
        ]);

        $this->login()
            ->assertOk()
            ->assertJsonPath(
                'user.role',
                'staff'
            );
    }

    public function test_google_without_display_name_can_register(): void
    {
        $this->authenticate(
            displayName: null
        );

        $this->login()
            ->assertStatus(404)
            ->assertJsonPath(
                'registrationData.name',
                ''
            )
            ->assertJsonPath(
                'registrationData.email',
                $this->email
            );
    }

    public function test_google_display_name_is_limited(): void
    {
        $this->authenticate(
            displayName: str_repeat('A', 150)
        );

        $this->login()
            ->assertStatus(404)
            ->assertJsonPath(
                'registrationData.name',
                str_repeat('A', 100)
            );
    }

    public function test_invalid_google_email_is_rejected(): void
    {
        $this->authenticate(
            email: 'correo-invalido'
        );

        $this->login()
            ->assertStatus(422);
    }

    public function test_password_login_preserves_missing_profile_contract(): void
    {
        $this->authenticate(
            provider: 'password'
        );

        $this->login()
            ->assertStatus(404)
            ->assertJsonMissingPath(
                'registrationData'
            )
            ->assertJsonMissingPath(
                'registrationRequired'
            );
    }

    public function test_client_cannot_forge_google_provider(): void
    {
        $this->authenticate(
            provider: 'password'
        );

        $this->login([
            'provider' => 'google.com',
            'emailVerified' => true,
        ])
            ->assertStatus(404)
            ->assertJsonMissingPath(
                'registrationData'
            );
    }

    public function test_google_registration_data_is_not_cached(): void
    {
        $response = $this->login()
            ->assertStatus(404);

        $cache = $response->headers->get(
            'Cache-Control',
            ''
        );

        $this->assertStringContainsString(
            'private',
            $cache
        );

        $this->assertStringContainsString(
            'no-store',
            $cache
        );
    }

    public function test_revoked_google_token_is_rejected(): void
    {
        $now = time();

        $token = Mockery::mock(
            UnencryptedToken::class
        );

        $token->shouldReceive('claims')
            ->andReturn(new DataSet([
                'sub' => $this->uid,
                'auth_time' => $now - 600,
                'firebase' => [
                    'sign_in_provider' => 'google.com',
                ],
            ], ''));

        $user = UserRecord::fromResponseData([
            'localId' => $this->uid,
            'email' => $this->email,
            'emailVerified' => true,
            'disabled' => false,
            'createdAt' => '1700000000000',
            'validSince' => (string) ($now - 300),
        ]);

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->once()
            ->with(self::TOKEN, false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->once()
            ->with($this->uid)
            ->andReturn($user);

        $this->app->instance(
            Auth::class,
            $auth
        );

        $this->login()
            ->assertStatus(401);

        $this->assertFalse(
            $this->profileReference()
                ->snapshot()
                ->exists()
        );
    }

    public function test_google_user_without_profile_cannot_access_private_routes(): void
    {
        $this->withToken(self::TOKEN)
            ->getJson('/api/users/me')
            ->assertStatus(404);
    }

    public function test_registered_google_customer_can_access_profile(): void
    {
        $this->register()
            ->assertStatus(201);

        $this->withToken(self::TOKEN)
            ->getJson('/api/users/me')
            ->assertOk()
            ->assertJsonPath(
                'user.id',
                $this->uid
            );
    }

    public function test_google_customer_cannot_access_admin_routes(): void
    {
        $this->createProfile();

        $this->withToken(self::TOKEN)
            ->getJson('/api/admin/users')
            ->assertStatus(403);
    }

    public function test_password_and_google_preserve_same_uid_and_profile(): void
    {
        $this->createProfile();

        $before = $this->profileReference()
            ->snapshot()->data();

        $this->authenticate(provider: 'password');

        $this->login()
            ->assertOk()
            ->assertJsonPath('user.id', $this->uid)
            ->assertJsonPath('user.role', 'customer');

        $this->authenticate(provider: 'google.com');

        $this->login()
            ->assertOk()
            ->assertJsonPath('user.id', $this->uid)
            ->assertJsonPath('user.role', 'customer');

        $this->assertSame(
            $before,
            $this->profileReference()->snapshot()->data()
        );

        $this->assertCount(0, $this->auditRecords());
    }

    public function test_google_staff_cannot_delete_account(): void
    {
        $this->createProfile([
            'role' => 'staff',
        ]);

        $this->authenticate();

        $this->withToken(self::TOKEN)
            ->deleteJson('/api/users/me')
            ->assertStatus(403);

        $this->assertTrue(
            $this->profileReference()->snapshot()->exists()
        );
    }

    public function test_recent_google_authentication_allows_account_deletion(): void
    {
        $this->createProfile();

        $token = Mockery::mock(UnencryptedToken::class);

        $token->shouldReceive('claims')
            ->andReturn(new DataSet([
                'sub' => $this->uid,
                'auth_time' => time(),
                'firebase' => [
                    'sign_in_provider' => 'google.com',
                ],
            ], ''));

        $user = UserRecord::fromResponseData([
            'localId' => $this->uid,
            'email' => $this->email,
            'emailVerified' => true,
            'disabled' => false,
            'createdAt' => '2026-12-14T12:00:00Z',
        ]);

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->once()
            ->with(self::TOKEN, true)
            ->andReturn($token);

        $auth->shouldReceive('verifyIdToken')
            ->once()
            ->with(self::TOKEN, false)
            ->andReturn($token);

        $deleted = false;

        $auth->shouldReceive('getUser')
            ->with($this->uid)
            ->andReturnUsing(function () use (&$deleted, $user) {
                if ($deleted) {
                    throw new \Kreait\Firebase\Exception\Auth\UserNotFound(
                        'Identity deleted'
                    );
                }

                return $user;
            });

        $auth->shouldReceive('deleteUser')
            ->once()
            ->with($this->uid)
            ->andReturnUsing(function () use (&$deleted): void {
                $deleted = true;
            });

        $this->app->instance(Auth::class, $auth);

        $this->withToken(self::TOKEN)
            ->deleteJson('/api/users/me')
            ->assertOk();

        $this->assertFalse(
            $this->profileReference()->snapshot()->exists()
        );
    }

    public function test_old_google_authentication_prevents_account_deletion(): void
    {
        $this->createProfile();

        $token = Mockery::mock(UnencryptedToken::class);

        $token->shouldReceive('claims')
            ->andReturn(new DataSet([
                'sub' => $this->uid,
                'auth_time' => time() - 600,
                'firebase' => [
                    'sign_in_provider' => 'google.com',
                ],
            ], ''));

        $user = UserRecord::fromResponseData([
            'localId' => $this->uid,
            'email' => $this->email,
            'emailVerified' => true,
            'disabled' => false,
            'createdAt' => '2026-12-14T12:00:00Z',
        ]);

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->once()
            ->with(self::TOKEN, true)
            ->andReturn($token);

        $auth->shouldReceive('verifyIdToken')
            ->once()
            ->with(self::TOKEN, false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($this->uid)
            ->andReturn($user);

        $auth->shouldNotReceive('deleteUser');

        $this->app->instance(Auth::class, $auth);

        $this->withToken(self::TOKEN)
            ->deleteJson('/api/users/me')
            ->assertStatus(403);

        $this->assertTrue(
            $this->profileReference()->snapshot()->exists()
        );
    }

    protected function tearDown(): void
    {
        try {
            if (
                $this->firestore !== null &&
                isset($this->uid) &&
                app()->environment('testing') &&
                getenv('FIRESTORE_EMULATOR_HOST')
                    === '127.0.0.1:8080' &&
                getenv('GOOGLE_CLOUD_PROJECT')
                    === 'demo-bluepass-hu04'
            ) {
                $documents = $this->firestore
                    ->collection('audit_logs')
                    ->where(
                        'actorId',
                        '=',
                        $this->uid
                    )
                    ->documents();

                foreach ($documents as $document) {
                    if ($document->exists()) {
                        $document
                            ->reference()
                            ->delete();
                    }
                }

                $this->profileReference()
                    ->delete();
            }

        } finally {
            parent::tearDown();
        }
    }
}