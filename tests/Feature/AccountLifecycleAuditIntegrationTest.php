<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\DeleteAccountController;
use App\Services\AuditErrorService;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\Request;
use Kreait\Firebase\Auth\UserRecord;
use Kreait\Firebase\Contract\Auth;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\UnencryptedToken;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class AccountLifecycleAuditIntegrationTest extends TestCase
{
    private ?FirestoreClient $firestore = null;

    private string $uid;

    protected function setUp(): void
    {
        parent::setUp();

        if (
            !app()->environment('testing') ||
            getenv('FIRESTORE_EMULATOR_HOST') !==
                '127.0.0.1:8080' ||
            getenv('GOOGLE_CLOUD_PROJECT') !==
                'demo-bluepass-hu04'
        ) {
            $this->fail(
                'Estas pruebas requieren Firestore Emulator.'
            );
        }

        $firestore = app(FirestoreClient::class);

        $this->assertStringStartsWith(
            'projects/demo-bluepass-hu04/databases/',
            $firestore->collection('users')->name()
        );

        $this->firestore = $firestore;

        $this->uid = 'hu16-account-' .
            bin2hex(random_bytes(12));
    }

    public function test_registration_persists_one_audit(): void
    {
        $this->mockRegistrationAuth(2);

        $payload = [
            'idToken' => 'token-hu16-test',
            'name' => 'Cliente HU16',
            'role' => 'admin',
            'status' => 'suspended',
        ];

        $this->postJson('/api/auth/register', $payload)
            ->assertStatus(201)
            ->assertJsonPath('user.role', 'customer')
            ->assertJsonPath('user.status', 'active');

        $this->postJson('/api/auth/register', $payload)
            ->assertStatus(409);

        $profile = $this->firestore
            ->collection('users')
            ->document($this->uid)
            ->snapshot();

        $this->assertTrue($profile->exists());

        $this->assertSame(
            'customer',
            $profile->data()['role']
        );

        $audits = $this->readAudits();

        $this->assertCount(1, $audits);

        $this->assertAudit(
            $audits[0],
            'account_registration'
        );
    }

    public function test_deletion_preserves_account_audit(): void
    {
        $this->mockRegistrationAuth(1);

        $this->postJson('/api/auth/register', [
            'idToken' => 'token-hu16-test',
            'name' => 'Cliente HU16',
        ])->assertStatus(201);

        $token = Mockery::mock(
            UnencryptedToken::class
        );

        $token->shouldReceive('claims')
            ->twice()
            ->andReturn(new DataSet([
                'sub' => $this->uid,
                'auth_time' => time(),
            ], ''));

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->once()
            ->with('token-hu16-delete', true)
            ->andReturn($token);

        $auth->shouldReceive('deleteUser')
            ->once()
            ->with($this->uid);

        $auth->shouldReceive('getUser')
            ->once()
            ->with($this->uid)
            ->andThrow(
                new \Kreait\Firebase\Exception\Auth\UserNotFound(
                    'Identity deleted'
                )
            );

        $request = Request::create(
            '/api/users/me',
            'DELETE'
        );

        $request->headers->set(
            'Authorization',
            'Bearer token-hu16-delete'
        );

        $request->attributes->set(
            'firebase_uid',
            $this->uid
        );

        $request->attributes->set(
            'firebase_role',
            'customer'
        );

        $request->attributes->set(
            'firebase_profile',
            [
                'role' => 'customer',
                'status' => 'active',
                'authSubject' => $this->uid,
            ]
        );

        $response = app(
            DeleteAccountController::class
        )->destroy(
            $request,
            $auth,
            $this->firestore
        );

        $this->assertSame(
            200,
            $response->getStatusCode()
        );

        $this->assertFalse(
            $this->firestore
                ->collection('users')
                ->document($this->uid)
                ->snapshot()
                ->exists()
        );

        $audits = $this->readAudits();

        $this->assertCount(2, $audits);

        $byAction = [];

        foreach ($audits as $audit) {
            $byAction[$audit['action']] = $audit;
        }

        $this->assertArrayHasKey(
            'account_registration',
            $byAction
        );

        $this->assertArrayHasKey(
            'account_deletion',
            $byAction
        );

        $this->assertAudit(
            $byAction['account_registration'],
            'account_registration'
        );

        $this->assertAudit(
            $byAction['account_deletion'],
            'account_deletion'
        );
    }

    public function test_error_audit_excludes_sensitive_values(): void
    {
        $exception = new RuntimeException(
            'password=private-test-password ' .
            'cardNumber=private-test-card ' .
            'qrValue=private-test-qr ' .
            'token=private-test-token'
        );

        $result = (new AuditErrorService())->record(
            $this->firestore,
            'account_deletion',
            'users',
            $this->uid,
            $this->uid,
            'customer',
            $exception
        );

        $this->assertTrue($result);

        $audits = $this->readAudits();

        $this->assertCount(1, $audits);

        $audit = $audits[0];

        $this->assertSame(
            'error',
            $audit['result']
        );

        $this->assertSame(
            RuntimeException::class,
            $audit['errorType']
        );

        $this->assertSame(
            $this->uid,
            $audit['actorId']
        );

        $this->assertInstanceOf(
            Timestamp::class,
            $audit['createdAt']
        );

        $serialized = json_encode(
            $audit,
            JSON_THROW_ON_ERROR
        );

        foreach ([
            'private-test-password',
            'private-test-card',
            'private-test-qr',
            'private-test-token',
        ] as $secret) {
            $this->assertStringNotContainsString(
                $secret,
                $serialized
            );
        }
    }

    private function mockRegistrationAuth(
        int $attempts
    ): void {
        $token = Mockery::mock(
            UnencryptedToken::class
        );

        $token->shouldReceive('claims')
            ->times($attempts)
            ->andReturn(new DataSet([
                'sub' => $this->uid,
            ], ''));

        $user = UserRecord::fromResponseData([
            'localId' => $this->uid,
            'email' => $this->uid . '@example.test',
            'emailVerified' => true,
            'disabled' => false,
            'createdAt' => '2026-12-10T12:00:00Z',
        ]);

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->times($attempts)
            ->with('token-hu16-test', true)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->times($attempts)
            ->with($this->uid)
            ->andReturn($user);

        $this->app->instance(
            Auth::class,
            $auth
        );
    }

    private function readAudits(): array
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

    private function assertAudit(
        array $audit,
        string $action
    ): void {
        $this->assertSame(
            $action,
            $audit['action']
        );

        $this->assertSame(
            'users',
            $audit['resourceType']
        );

        $this->assertSame(
            $this->uid,
            $audit['resourceId']
        );

        $this->assertSame(
            $this->uid,
            $audit['actorId']
        );

        $this->assertSame(
            'customer',
            $audit['actorRole']
        );

        $this->assertSame(
            'success',
            $audit['result']
        );

        $this->assertSame(
            1,
            $audit['schemaVersion']
        );

        $this->assertInstanceOf(
            Timestamp::class,
            $audit['createdAt']
        );

        $this->assertEqualsCanonicalizing(
            [
                'action',
                'resourceType',
                'resourceId',
                'actorId',
                'actorRole',
                'changedFields',
                'result',
                'schemaVersion',
                'createdAt',
            ],
            array_keys($audit)
        );
    }

    protected function tearDown(): void
    {
        try {
            if (
                $this->firestore !== null &&
                isset($this->uid) &&
                app()->environment('testing') &&
                getenv('FIRESTORE_EMULATOR_HOST') ===
                    '127.0.0.1:8080' &&
                getenv('GOOGLE_CLOUD_PROJECT') ===
                    'demo-bluepass-hu04' &&
                str_starts_with(
                    $this->uid,
                    'hu16-account-'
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
                    $document->reference()->delete();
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