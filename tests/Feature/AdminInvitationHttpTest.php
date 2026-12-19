<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\AdminInvitationSecurity;
use App\Services\AdminInvitationService;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Support\Facades\Mail;
use Kreait\Firebase\Contract\Auth;
use Kreait\Firebase\Auth\UserRecord;
use Kreait\Firebase\Exception\Auth\UserNotFound;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\UnencryptedToken;
use DateTimeImmutable;
use Mockery;
use RuntimeException;
use Tests\TestCase;

final class AdminInvitationHttpTest extends TestCase
{
    private FirestoreClient $firestore;
    private string $adminId;
    private string $recipientId;
    private string $email;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(app()->environment('testing'));

        $this->assertSame(
            '127.0.0.1:8080',
            getenv('FIRESTORE_EMULATOR_HOST')
        );

        $suffix = bin2hex(random_bytes(6));

        $this->firestore = new FirestoreClient([
            'projectId' => 'demo-inv-' . $suffix,
        ]);

        $this->app->instance(
            FirestoreClient::class,
            $this->firestore
        );

        config([
            'mail.default' => 'array',
            'bluepass_admin_invitations.enabled' => true,
            'bluepass_admin_invitations.registration_url' =>
                'https://example.com/admin/register',
        ]);

        $this->adminId = 'admin-' . $suffix;
        $this->recipientId = 'recipient-' . $suffix;
        $this->email = $this->recipientId . '@example.com';

        $this->profile(
            $this->adminId,
            'admin',
            $this->adminId . '@example.com'
        );
    }

    private function profile(
        string $uid,
        string $role,
        string $email
    ): void {
        $now = new Timestamp(new DateTimeImmutable());

        $this->firestore->collection('users')
            ->document($uid)
            ->set([
                'name' => 'Usuario de prueba',
                'email' => $email,
                'authSubject' => $uid,
                'role' => $role,
                'status' => 'active',
                'createdAt' => $now,
                'updatedAt' => $now,
            ]);
    }

    private function authenticate(
        string $uid,
        string $email,
        bool $verified = true,
        int $age = 60,
        bool $disabled = false
    ): void {
        $token = Mockery::mock(UnencryptedToken::class);

        $token->shouldReceive('claims')->andReturn(
            new DataSet([
                'sub' => $uid,
                'auth_time' => time() - $age,
            ], '')
        );

        $user = UserRecord::fromResponseData([
            'localId' => $uid,
            'email' => $email,
            'emailVerified' => $verified,
            'disabled' => $disabled,
            'createdAt' => (string) ((time() - 3600) * 1000),
        ]);

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->with('invitation-test-token', false)
            ->andReturn($token);

        $auth->shouldReceive('verifyIdToken')
            ->with('invitation-test-token', true)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $auth->shouldReceive('getUserByEmail')
            ->andThrow(new UserNotFound('Test recipient not found'));

        $this->app->instance(Auth::class, $auth);

        $this->withToken('invitation-test-token');
    }

    private function authenticateAdmin(int $age = 60): void
    {
        $this->authenticate(
            $this->adminId,
            $this->adminId . '@example.com',
            true,
            $age
        );
    }

    private function invitation(): array
    {
        $token = AdminInvitationSecurity::generateToken();

        $result = (new AdminInvitationService($this->firestore))
            ->create($this->adminId, $this->email, $token);

        $this->assertSame(201, $result['httpStatus']);

        return [
            'token' => $token,
            'id' => $result['invitation']['id'],
        ];
    }

    public function test_admin_can_send_invitation_without_exposing_token(): void
    {
        $this->authenticateAdmin();

        $capturedToken = null;

        Mail::shouldReceive('raw')
            ->once()
            ->withArgs(function ($body, $callback) use (&$capturedToken) {
                if (preg_match('/#token=([a-f0-9]{64})/', $body, $match)) {
                    $capturedToken = $match[1];
                }

                return is_callable($callback) &&
                    $capturedToken !== null;
            });

        $response = $this->postJson('/api/admin/invitations', [
            'email' => $this->email,
        ]);

        $response->assertCreated()
            ->assertJsonPath('invitation.email', $this->email)
            ->assertJsonPath('invitation.status', 'pending');

        $this->assertNotNull($capturedToken);

        $this->assertStringNotContainsString(
            $capturedToken,
            $response->getContent()
        );

        $this->assertSame(
            hash('sha256', $capturedToken),
            $response->json('invitation.id')
        );

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get('Cache-Control')
        );
    }

    public function test_admin_can_list_and_revoke_own_invitation(): void
    {
        $invite = $this->invitation();

        $this->authenticateAdmin();

        $this->getJson('/api/admin/invitations')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('invitations.0.id', $invite['id']);

        $this->deleteJson('/api/admin/invitations/' . $invite['id'])
            ->assertOk();

        $this->postJson('/api/auth/admin-invitations/validate', [
            'token' => $invite['token'],
        ])->assertStatus(410);
    }

    public function test_customer_cannot_send_admin_invitation(): void
    {
        $uid = $this->recipientId;

        $this->profile($uid, 'customer', $this->email);
        $this->authenticate($uid, $this->email);

        Mail::shouldReceive('raw')->never();

        $this->postJson('/api/admin/invitations', [
            'email' => 'another@example.com',
        ])->assertForbidden();
    }

    public function test_admin_requires_recent_authentication(): void
    {
        $this->authenticateAdmin(600);

        Mail::shouldReceive('raw')->never();

        $this->postJson('/api/admin/invitations', [
            'email' => $this->email,
        ])->assertForbidden();
    }

    public function test_verified_recipient_can_accept_invitation(): void
    {
        $invite = $this->invitation();

        $this->authenticate($this->recipientId, $this->email);

        $this->postJson('/api/auth/admin-invitations/validate', [
            'token' => $invite['token'],
        ])->assertOk()
            ->assertJsonPath('valid', true);

        $this->postJson('/api/auth/admin-invitations/accept', [
            'token' => $invite['token'],
            'name' => 'Administrador invitado',
        ])->assertCreated()
            ->assertJsonPath('user.role', 'admin')
            ->assertJsonPath('user.status', 'active');

        $this->postJson('/api/auth/admin-invitations/accept', [
            'token' => $invite['token'],
            'name' => 'Segundo intento',
        ])->assertStatus(410);
    }

    public function test_unverified_recipient_cannot_accept(): void
    {
        $invite = $this->invitation();

        $this->authenticate(
            $this->recipientId,
            $this->email,
            false
        );

        $this->postJson('/api/auth/admin-invitations/accept', [
            'token' => $invite['token'],
            'name' => 'Usuario no verificado',
        ])->assertForbidden();

        $this->assertFalse(
            $this->firestore->collection('users')
                ->document($this->recipientId)
                ->snapshot()
                ->exists()
        );
    }

    public function test_disabled_recipient_cannot_accept(): void
    {
        $invite = $this->invitation();

        $this->authenticate(
            $this->recipientId,
            $this->email,
            true,
            60,
            true
        );

        $this->postJson('/api/auth/admin-invitations/accept', [
            'token' => $invite['token'],
            'name' => 'Usuario deshabilitado',
        ])->assertForbidden();
    }

    public function test_request_cannot_assign_its_own_role(): void
    {
        $invite = $this->invitation();

        $this->authenticate($this->recipientId, $this->email);

        $this->postJson('/api/auth/admin-invitations/accept', [
            'token' => $invite['token'],
            'name' => 'Usuario de prueba',
            'role' => 'admin',
        ])->assertUnprocessable();
    }

    public function test_validation_returns_retry_after_header(): void
    {
        $invite = $this->invitation();

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/admin-invitations/validate', [
                'token' => $invite['token'],
            ])->assertOk();
        }

        $response = $this->postJson(
            '/api/auth/admin-invitations/validate',
            ['token' => $invite['token']]
        );

        $response->assertStatus(429)
            ->assertJsonPath(
                'code',
                'ADMIN_INVITATION_VALIDATION_LIMIT'
            );

        $this->assertGreaterThan(
            0,
            (int) $response->headers->get('Retry-After')
        );

        $this->assertSame(
            $response->json('retryAfter'),
            (int) $response->headers->get('Retry-After')
        );
    }

    public function test_mail_failure_invalidates_invitation(): void
    {
        $this->authenticateAdmin();

        Mail::shouldReceive('raw')
            ->once()
            ->andThrow(new RuntimeException('Simulated mail failure'));

        $this->postJson('/api/admin/invitations', [
            'email' => $this->email,
        ])->assertStatus(503)
            ->assertJsonPath(
                'code',
                'ADMIN_INVITATION_DELIVERY_FAILED'
            );

        $documents = $this->firestore
            ->collection('adminInvitations')
            ->documents();

        $count = 0;

        foreach ($documents as $document) {
            $this->assertSame(
                'delivery_failed',
                $document->data()['status']
            );

            $count++;
        }

        $this->assertSame(1, $count);
    }

    public function test_disabled_feature_rejects_validation(): void
    {
        config(['bluepass_admin_invitations.enabled' => false]);

        $this->postJson('/api/auth/admin-invitations/validate', [
            'token' => AdminInvitationSecurity::generateToken(),
        ])->assertStatus(503);
    }
}
