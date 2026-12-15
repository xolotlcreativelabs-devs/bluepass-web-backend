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

class AdminUserDirectoryTest extends TestCase
{
    private FirestoreClient $firestore;

    private array $documents = [];

    private string $adminId;

    private string $prefix;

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

        // Evitar conexiones con Authentication real.
        $this->app->instance(
            Auth::class,
            Mockery::mock(Auth::class)
        );

        $this->prefix = 'directory-' .
            bin2hex(random_bytes(6));

        $this->adminId = $this->createUser(
            'admin',
            'active'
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
     * Crear usuarios temporales.
     */
    private function createUser(
        string $role = 'customer',
        string $status = 'active',
        array $changes = []
    ): string {
        $id = $this->prefix . '-' .
            bin2hex(random_bytes(6));

        $document = $this->firestore
            ->collection('users')
            ->document($id);

        $this->documents[] = $document;

        $now = new Timestamp(
            new DateTimeImmutable()
        );

        $document->create(array_merge([
            'name' => 'Usuario ' . $this->prefix,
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
     * Simular la identidad autenticada.
     */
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
            ->with('directory-test-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(
            Auth::class,
            $auth
        );

        $this->withToken(
            'directory-test-token'
        );
    }

    private function url(
        array $filters = [],
        string $endpoint = '/api/admin/users'
    ): string {
        return $endpoint . '?' .
            http_build_query($filters);
    }

    public function test_admin_can_filter_by_role(): void
    {
        $this->authenticate();

        $customer = $this->createUser('customer');
        $seller = $this->createUser('seller');

        $response = $this->getJson(
            $this->url([
                'role' => 'seller',
                'search' => $this->prefix,
                'limit' => 50,
            ])
        )->assertStatus(200);

        $users = $response->json('users');

        $ids = array_column($users, 'id');

        $this->assertContains($seller, $ids);

        $this->assertNotContains($customer, $ids);

        foreach ($users as $user) {
            $this->assertSame(
                'seller',
                $user['role']
            );
        }
    }

    public function test_admin_can_filter_by_status(): void
    {
        $this->authenticate();

        $active = $this->createUser(
            'customer',
            'active'
        );

        $suspended = $this->createUser(
            'customer',
            'suspended'
        );

        $response = $this->getJson(
            $this->url([
                'status' => 'suspended',
                'search' => $this->prefix,
                'limit' => 50,
            ])
        )->assertStatus(200);

        $ids = array_column(
            $response->json('users'),
            'id'
        );

        $this->assertContains(
            $suspended,
            $ids
        );

        $this->assertNotContains(
            $active,
            $ids
        );
    }

    public function test_admin_can_combine_filters(): void
    {
        $this->authenticate();

        $seller = $this->createUser(
            'seller',
            'active'
        );

        $inactive = $this->createUser(
            'seller',
            'inactive'
        );

        $customer = $this->createUser(
            'customer',
            'active'
        );

        $response = $this->getJson(
            $this->url([
                'role' => 'seller',
                'status' => 'active',
                'search' => $this->prefix,
            ])
        )->assertStatus(200)
            ->assertJsonPath('count', 1);

        $ids = array_column(
            $response->json('users'),
            'id'
        );

        $this->assertContains($seller, $ids);

        $this->assertNotContains(
            $inactive,
            $ids
        );

        $this->assertNotContains(
            $customer,
            $ids
        );
    }

    public function test_admin_can_search_by_name(): void
    {
        $this->authenticate();

        $name = 'Festival ' . $this->prefix;

        $id = $this->createUser(
            changes: [
                'name' => $name,
            ]
        );

        $this->getJson(
            $this->url([
                'search' => strtoupper($name),
            ])
        )->assertStatus(200)
            ->assertJsonPath('count', 1)
            ->assertJsonPath(
                'users.0.id',
                $id
            );
    }

    public function test_admin_can_search_by_email(): void
    {
        $this->authenticate();

        $email = $this->prefix .
            '-contacto@example.com';

        $id = $this->createUser(
            changes: [
                'email' => $email,
            ]
        );

        $this->getJson(
            $this->url([
                'search' => strtoupper($email),
            ])
        )->assertStatus(200)
            ->assertJsonPath('count', 1)
            ->assertJsonPath(
                'users.0.id',
                $id
            );
    }

    public function test_search_trims_spaces(): void
    {
        $this->authenticate();

        $email = $this->prefix .
            '-ventas@example.com';

        $id = $this->createUser(
            changes: [
                'email' => $email,
            ]
        );

        $this->getJson(
            $this->url([
                'search' => '  ' . $email . '  ',
            ])
        )->assertStatus(200)
            ->assertJsonPath(
                'users.0.id',
                $id
            );
    }

    public function test_search_without_matches_returns_empty_list(): void
    {
        $this->authenticate();

        $this->getJson(
            $this->url([
                'search' => 'missing-' .
                    bin2hex(random_bytes(8)),
            ])
        )->assertStatus(200)
            ->assertJsonPath('users', [])
            ->assertJsonPath('count', 0);
    }

    public function test_seller_directory_only_returns_sellers(): void
    {
        $this->authenticate();

        $seller = $this->createUser('seller');

        $this->createUser('customer');

        $this->createUser('staff');

        $this->getJson(
            $this->url(
                [
                    'search' => $this->prefix,
                ],
                '/api/admin/sellers'
            )
        )->assertStatus(200)
            ->assertJsonPath('count', 1)
            ->assertJsonPath(
                'users.0.id',
                $seller
            )
            ->assertJsonPath(
                'users.0.role',
                'seller'
            )
            ->assertJsonPath(
                'filters.role',
                'seller'
            );
    }

    public function test_seller_directory_supports_status_filter(): void
    {
        $this->authenticate();

        $this->createUser(
            'seller',
            'active'
        );

        $inactive = $this->createUser(
            'seller',
            'inactive'
        );

        $this->getJson(
            $this->url(
                [
                    'status' => 'inactive',
                    'search' => $this->prefix,
                ],
                '/api/admin/sellers'
            )
        )->assertStatus(200)
            ->assertJsonPath('count', 1)
            ->assertJsonPath(
                'users.0.id',
                $inactive
            );
    }

    public function test_seller_directory_rejects_role_override(): void
    {
        $this->authenticate();

        $this->getJson(
            '/api/admin/sellers?role=customer'
        )->assertStatus(422);
    }

    public function test_invalid_role_is_rejected(): void
    {
        $this->authenticate();

        $this->getJson(
            '/api/admin/users?role=superadmin'
        )->assertStatus(422)
            ->assertJsonValidationErrors([
                'role',
            ]);
    }

    public function test_invalid_status_is_rejected(): void
    {
        $this->authenticate();

        $this->getJson(
            '/api/admin/users?status=unknown'
        )->assertStatus(422)
            ->assertJsonValidationErrors([
                'status',
            ]);
    }

    public function test_short_search_is_rejected(): void
    {
        $this->authenticate();

        $this->getJson(
            '/api/admin/users?search=A'
        )->assertStatus(422);
    }

    public function test_long_search_is_rejected(): void
    {
        $this->authenticate();

        $this->getJson(
            $this->url([
                'search' => str_repeat('A', 101),
            ])
        )->assertStatus(422);
    }

    public function test_blank_search_is_rejected(): void
    {
        $this->authenticate();

        $this->getJson(
            $this->url([
                'search' => '   ',
            ])
        )->assertStatus(422);
    }

    public function test_invalid_limit_is_rejected(): void
    {
        $this->authenticate();

        $this->getJson(
            '/api/admin/users?limit=51'
        )->assertStatus(422);

        $this->getJson(
            '/api/admin/users?limit=0'
        )->assertStatus(422);
    }

    public function test_unknown_parameters_are_rejected(): void
    {
        $this->authenticate();

        $this->getJson(
            '/api/admin/users?password=true'
        )->assertStatus(422);
    }

    public function test_invalid_cursor_is_rejected(): void
    {
        $this->authenticate();

        $this->getJson(
            '/api/admin/users?cursor=missing-cursor'
        )->assertStatus(422);
    }

    public function test_filtered_pagination_has_no_duplicates(): void
    {
        $this->authenticate();

        $expected = [];

        for ($i = 0; $i < 5; $i++) {
            $expected[] = $this->createUser(
                'seller',
                'active'
            );
        }

        $this->createUser(
            'seller',
            'inactive'
        );

        $this->createUser(
            'customer',
            'active'
        );

        $filters = [
            'role' => 'seller',
            'status' => 'active',
            'search' => $this->prefix,
            'limit' => 2,
        ];

        $received = [];

        $cursor = null;

        $finished = false;

        for ($page = 0; $page < 10; $page++) {
            if ($cursor !== null) {
                $filters['cursor'] = $cursor;
            }

            $body = $this->getJson(
                $this->url($filters)
            )->assertStatus(200)->json();

            foreach ($body['users'] as $user) {
                $this->assertNotContains(
                    $user['id'],
                    $received
                );

                $received[] = $user['id'];
            }

            if (!$body['pagination']['hasNextPage']) {
                $finished = true;
                break;
            }

            $nextCursor =
                $body['pagination']['nextCursor'];

            $this->assertNotNull($nextCursor);

            $this->assertNotSame(
                $cursor,
                $nextCursor
            );

            $cursor = $nextCursor;
        }

        $this->assertTrue($finished);

        sort($expected);

        sort($received);

        $this->assertSame(
            $expected,
            $received
        );
    }

    public function test_inconsistent_profile_is_excluded(): void
    {
        $this->authenticate();

        $id = $this->createUser(
            'seller',
            'active',
            [
                'authSubject' => 'otro-usuario',
            ]
        );

        $this->getJson(
            $this->url([
                'search' => $id,
            ])
        )->assertStatus(200)
            ->assertJsonPath('count', 0);
    }

    public function test_sensitive_fields_are_not_exposed(): void
    {
        $this->authenticate();

        $id = $this->createUser(
            'seller',
            'active',
            [
                'password' => 'dato-ficticio',
                'token' => 'token-ficticio',
                'secret' => 'secreto-ficticio',
            ]
        );

        $response = $this->getJson(
            $this->url([
                'search' => $id,
            ])
        )->assertStatus(200)
            ->assertJsonPath('count', 1);

        $user = $response->json('users.0');

        $this->assertSame([
            'id',
            'name',
            'email',
            'role',
            'status',
            'createdAt',
            'updatedAt',
        ], array_keys($user));
    }

    public function test_guest_cannot_access_directories(): void
    {
        $this->getJson('/api/admin/users')
            ->assertStatus(401);

        $this->getJson('/api/admin/sellers')
            ->assertStatus(401);
    }

    public function test_customer_cannot_access_directories(): void
    {
        $this->authenticate(
            $this->createUser('customer')
        );

        $this->getJson('/api/admin/users')
            ->assertStatus(403);

        $this->getJson('/api/admin/sellers')
            ->assertStatus(403);
    }

    public function test_seller_cannot_access_directories(): void
    {
        $this->authenticate(
            $this->createUser('seller')
        );

        $this->getJson('/api/admin/users')
            ->assertStatus(403);

        $this->getJson('/api/admin/sellers')
            ->assertStatus(403);
    }

    public function test_staff_cannot_access_directories(): void
    {
        $this->authenticate(
            $this->createUser('staff')
        );

        $this->getJson('/api/admin/users')
            ->assertStatus(403);

        $this->getJson('/api/admin/sellers')
            ->assertStatus(403);
    }

    public function test_suspended_admin_cannot_access_directories(): void
    {
        $this->authenticate(
            $this->createUser(
                'admin',
                'suspended'
            )
        );

        $this->getJson('/api/admin/users')
            ->assertStatus(403);

        $this->getJson('/api/admin/sellers')
            ->assertStatus(403);
    }

    public function test_directory_disables_cache(): void
    {
        $this->authenticate();

        $response = $this->getJson(
            '/api/admin/users'
        )->assertStatus(200);

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get(
                'Cache-Control'
            )
        );
    }
}