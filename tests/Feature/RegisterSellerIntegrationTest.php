<?php

namespace Tests\Feature;

use Google\Cloud\Firestore\FirestoreClient;
use Kreait\Firebase\Auth\UserRecord;
use Kreait\Firebase\Contract\Auth;
use Kreait\Firebase\Exception\Auth\RevokedIdToken;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\UnencryptedToken;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RegisterSellerIntegrationTest extends TestCase
{
    private ?FirestoreClient $firestore = null;

    private string $uid;

    private const ENDPOINT = '/api/auth/register/seller';

    protected function setUp(): void
    {
        parent::setUp();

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

        $this->firestore = app(
            FirestoreClient::class
        );

        $this->assertStringStartsWith(
            'projects/demo-bluepass-hu04/databases/',
            $this->firestore->collection('users')->name()
        );

        $this->uid = 'hu20-seller-' .
            bin2hex(random_bytes(12));

        // No permitir operaciones contra Firebase Auth real.
        $this->app->instance(
            Auth::class,
            Mockery::mock(Auth::class)
        );
    }

    private function authenticate(
        bool $verified = true,
        bool $disabled = false,
        bool $withEmail = true
    ): void {
        $token = Mockery::mock(
            UnencryptedToken::class
        );

        $token->shouldReceive('claims')
            ->andReturn(
                new DataSet([
                    'sub' => $this->uid,
                    'auth_time' => time() - 60,
                ], '')
            );

        $userData = [
            'localId' => $this->uid,
            'emailVerified' => $verified,
            'disabled' => $disabled,
            'createdAt' => '2026-12-11T12:00:00Z',
        ];

        if ($withEmail) {
            $userData['email'] =
                $this->uid . '@example.test';
        }

        $user = UserRecord::fromResponseData(
            $userData
        );

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->with('hu20-test-token', true)
            ->andReturn($token);

        $auth->shouldReceive('verifyIdToken')
            ->with('hu20-test-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($this->uid)
            ->andReturn($user);

        $this->app->instance(
            Auth::class,
            $auth
        );
    }

    private function payload(
        array $changes = []
    ): array {
        return array_merge([
            'idToken' => 'hu20-test-token',
            'name' => 'Organizador HU20',
        ], $changes);
    }

    private function profile()
    {
        return $this->firestore
            ->collection('users')
            ->document($this->uid)
            ->snapshot();
    }

    private function audits(): array
    {
        $audits = [];

        foreach (
            $this->firestore
                ->collection('audit_logs')
                ->where('resourceId', '=', $this->uid)
                ->documents() as $document
        ) {
            $audits[] = $document->data();
        }

        return $audits;
    }

    public function test_register_creates_seller_profile_and_audit(): void
    {
        $this->authenticate();

        $this->postJson(
            self::ENDPOINT,
            $this->payload()
        )
            ->assertStatus(201)
            ->assertJsonPath('user.id', $this->uid)
            ->assertJsonPath('user.role', 'seller')
            ->assertJsonPath('user.status', 'inactive')
            ->assertJsonPath('activationRequired', true)
            ->assertJsonPath(
                'emailVerificationRequired',
                false
            );

        $snapshot = $this->profile();

        $this->assertTrue(
            $snapshot->exists()
        );

        $profile = $snapshot->data();

        $this->assertSame(
            'seller',
            $profile['role']
        );

        $this->assertSame(
            'inactive',
            $profile['status']
        );

        $this->assertSame(
            $this->uid,
            $profile['authSubject']
        );

        $this->assertSame(
            $this->uid . '@example.test',
            $profile['email']
        );

        $this->assertArrayHasKey(
            'createdAt',
            $profile
        );

        $this->assertArrayHasKey(
            'updatedAt',
            $profile
        );

        $this->assertArrayNotHasKey(
            'permissions',
            $profile
        );

        $this->assertArrayNotHasKey(
            'idToken',
            $profile
        );

        $audits = $this->audits();

        $this->assertCount(1, $audits);

        $audit = $audits[0];

        $this->assertSame(
            'account_registration',
            $audit['action']
        );

        $this->assertSame(
            'seller',
            $audit['actorRole']
        );

        $this->assertSame(
            $this->uid,
            $audit['actorId']
        );

        $this->assertSame(
            'success',
            $audit['result']
        );

        $this->assertSame(
            ['role', 'status'],
            $audit['changedFields']
        );

        $this->assertArrayNotHasKey(
            'idToken',
            $audit
        );
    }

    public function test_unverified_email_requires_verification(): void
    {
        $this->authenticate(
            verified: false
        );

        $this->postJson(
            self::ENDPOINT,
            $this->payload()
        )
            ->assertStatus(201)
            ->assertJsonPath(
                'emailVerificationRequired',
                true
            )
            ->assertJsonPath(
                'activationRequired',
                true
            );
    }

    public function test_duplicate_registration_is_rejected(): void
    {
        $this->authenticate();

        $this->postJson(
            self::ENDPOINT,
            $this->payload()
        )->assertStatus(201);

        $this->postJson(
            self::ENDPOINT,
            $this->payload([
                'name' => 'Nombre diferente',
            ])
        )->assertStatus(409);

        $this->assertSame(
            'Organizador HU20',
            $this->profile()->data()['name']
        );

        $this->assertCount(
            1,
            $this->audits()
        );
    }

    public static function existingRoles(): array
    {
        return [
            'customer' => ['customer'],
            'seller' => ['seller'],
            'staff' => ['staff'],
            'admin' => ['admin'],
        ];
    }

    #[DataProvider('existingRoles')]
    public function test_existing_profiles_cannot_be_overwritten(
        string $role
    ): void {
        $this->authenticate();

        $this->firestore
            ->collection('users')
            ->document($this->uid)
            ->create([
                'name' => 'Perfil existente',
                'email' => $this->uid . '@example.test',
                'role' => $role,
                'status' => 'active',
                'authSubject' => $this->uid,
            ]);

        $this->postJson(
            self::ENDPOINT,
            $this->payload()
        )->assertStatus(409);

        $this->assertSame(
            $role,
            $this->profile()->data()['role']
        );

        $this->assertSame(
            'Perfil existente',
            $this->profile()->data()['name']
        );

        $this->assertCount(
            0,
            $this->audits()
        );
    }

    public static function forbiddenFields(): array
    {
        return [
            'admin role' => [
                ['role' => 'admin'],
            ],

            'seller role' => [
                ['role' => 'seller'],
            ],

            'active status' => [
                ['status' => 'active'],
            ],

            'permissions' => [
                ['permissions' => ['admin']],
            ],

            'other uid' => [
                ['uid' => 'other-user'],
            ],

            'auth subject' => [
                ['authSubject' => 'other-user'],
            ],

            'other email' => [
                ['email' => 'other@example.test'],
            ],

            'admin flag' => [
                ['isAdmin' => true],
            ],

            'presential permission' => [
                ['presentialSalesEnabled' => true],
            ],
        ];
    }

    #[DataProvider('forbiddenFields')]
    public function test_protected_fields_are_rejected(
        array $fields
    ): void {
        $this->postJson(
            self::ENDPOINT,
            $this->payload($fields)
        )
            ->assertStatus(422)
            ->assertJsonValidationErrors(['fields']);

        $this->assertFalse(
            $this->profile()->exists()
        );

        $this->assertCount(
            0,
            $this->audits()
        );
    }

    public static function invalidNames(): array
    {
        return [
            [''],
            [' '],
            ['A'],
            [str_repeat('A', 101)],
            [123],
            [['invalid']],
            ["Nombre\x01Invalido"],
        ];
    }

    #[DataProvider('invalidNames')]
    public function test_invalid_names_are_rejected(
        mixed $name
    ): void {
        $this->postJson(
            self::ENDPOINT,
            $this->payload([
                'name' => $name,
            ])
        )
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name']);

        $this->assertFalse(
            $this->profile()->exists()
        );
    }

    public function test_token_is_required(): void
    {
        $this->postJson(
            self::ENDPOINT,
            ['name' => 'Organizador HU20']
        )
            ->assertStatus(422)
            ->assertJsonValidationErrors(['idToken']);
    }

    public function test_revoked_token_is_rejected(): void
    {
        $token = Mockery::mock(
            UnencryptedToken::class
        );

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->once()
            ->with('hu20-test-token', true)
            ->andThrow(
                new RevokedIdToken($token)
            );

        $auth->shouldNotReceive('getUser');

        $this->app->instance(
            Auth::class,
            $auth
        );

        $this->postJson(
            self::ENDPOINT,
            $this->payload()
        )->assertStatus(401);

        $this->assertFalse(
            $this->profile()->exists()
        );
    }

    public function test_disabled_account_is_rejected(): void
    {
        $this->authenticate(
            disabled: true
        );

        $this->postJson(
            self::ENDPOINT,
            $this->payload()
        )->assertStatus(403);

        $this->assertFalse(
            $this->profile()->exists()
        );
    }

    public function test_account_without_email_is_rejected(): void
    {
        $this->authenticate(
            withEmail: false
        );

        $this->postJson(
            self::ENDPOINT,
            $this->payload()
        )->assertStatus(422);

        $this->assertFalse(
            $this->profile()->exists()
        );
    }

    public function test_inactive_seller_cannot_access_private_routes(): void
    {
        $this->authenticate();

        $this->postJson(
            self::ENDPOINT,
            $this->payload()
        )->assertStatus(201);

        $this->postJson('/api/auth/session', [
            'idToken' => 'hu20-test-token',
        ])->assertStatus(403);

        $this->withToken('hu20-test-token')
            ->getJson('/api/seller/profile')
            ->assertStatus(403);

        $this->getJson('/api/admin/users')
            ->assertStatus(403);
    }

    public function test_enabled_seller_cannot_access_admin_routes(): void
    {
        $this->authenticate();

        $this->postJson(
            self::ENDPOINT,
            $this->payload()
        )->assertStatus(201);

        // Simular una habilitación administrativa
        // en el emulador, no una acción del vendedor.
        $this->firestore
            ->collection('users')
            ->document($this->uid)
            ->update([
                [
                    'path' => 'status',
                    'value' => 'active',
                ],
            ]);

        $this->postJson('/api/auth/session', [
            'idToken' => 'hu20-test-token',
        ])
            ->assertStatus(200)
            ->assertJsonPath('user.role', 'seller');

        $this->withToken('hu20-test-token')
            ->getJson('/api/seller/profile')
            ->assertStatus(200)
            ->assertJsonPath('user.id', $this->uid);

        $this->getJson('/api/admin/users')
            ->assertStatus(403);

        $this->patchJson(
            "/api/admin/users/{$this->uid}/role",
            ['role' => 'admin']
        )->assertStatus(403);

        $this->assertSame(
            'seller',
            $this->profile()->data()['role']
        );
    }

    public function test_seller_registration_shares_auth_rate_limit(): void
    {
        $this->withServerVariables([
            'REMOTE_ADDR' => '192.0.2.120',
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson(
                self::ENDPOINT,
                []
            )->assertStatus(422);
        }

        for ($i = 0; $i < 5; $i++) {
            $this->postJson(
                '/api/auth/session',
                []
            )->assertStatus(422);
        }

        $this->postJson(
            self::ENDPOINT,
            []
        )->assertStatus(429);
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
                    === 'demo-bluepass-hu04' &&
                str_starts_with(
                    $this->uid,
                    'hu20-seller-'
                )
            ) {
                foreach (
                    $this->firestore
                        ->collection('audit_logs')
                        ->where(
                            'resourceId',
                            '=',
                            $this->uid
                        )
                        ->documents() as $document
                ) {
                    $document
                        ->reference()
                        ->delete();
                }

                $this->firestore
                    ->collection('users')
                    ->document($this->uid)
                    ->delete();
            }
        } finally {
            parent::tearDown();
        }
    }
}