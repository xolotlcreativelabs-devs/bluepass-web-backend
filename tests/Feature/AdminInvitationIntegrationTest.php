<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\AdminInvitationSecurity;
use App\Services\AdminInvitationService;
use App\Services\AdminInvitationValidationLimiter;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Core\Timestamp;
use DateTimeImmutable;
use Tests\TestCase;

final class AdminInvitationIntegrationTest extends TestCase
{
    private FirestoreClient $firestore;
    private AdminInvitationService $service;
    private string $adminId;
    private string $suffix;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(app()->environment('testing'));

        $this->assertSame(
            '127.0.0.1:8080',
            getenv('FIRESTORE_EMULATOR_HOST')
        );

        config([
            'mail.default' => 'array',
            'bluepass_admin_invitations.enabled' => false,
        ]);

        $this->suffix = bin2hex(random_bytes(6));

        // Proyecto exclusivo de emulacion para cada prueba.
        $this->firestore = new FirestoreClient([
            'projectId' => 'demo-inv-' . $this->suffix,
        ]);

        $this->service = new AdminInvitationService(
            $this->firestore
        );

        $this->adminId = 'admin-' . $this->suffix;

        $this->firestore->collection('users')
            ->document($this->adminId)
            ->set([
                'authSubject' => $this->adminId,
                'role' => 'admin',
                'status' => 'active',
                'email' => 'issuer@example.com',
                'name' => 'Administrador de prueba',
                'updatedAt' => new Timestamp(new DateTimeImmutable()),
            ]);
    }

    private function email(int $number = 1): string
    {
        return 'invite-' . $this->suffix
            . '-' . $number . '@example.com';
    }

    private function invitation(int $number = 1): array
    {
        $token = AdminInvitationSecurity::generateToken();
        $email = $this->email($number);

        $result = $this->service->create(
            $this->adminId,
            $email,
            $token
        );

        $this->assertSame(201, $result['httpStatus']);

        return [
            'token' => $token,
            'email' => $email,
            'id' => $result['invitation']['id'],
            'result' => $result,
        ];
    }

    private function identity(array $invitation): array
    {
        return [
            'uid' => 'recipient-' . $this->suffix,
            'email' => $invitation['email'],
        ];
    }

    public function test_create_and_validate_invitation(): void
    {
        $invite = $this->invitation();

        $this->assertSame(
            hash('sha256', $invite['token']),
            $invite['id']
        );

        $snapshot = $this->firestore
            ->collection('adminInvitations')
            ->document($invite['id'])
            ->snapshot();

        $this->assertTrue($snapshot->exists());

        $data = $snapshot->data();

        $this->assertSame('pending', $data['status']);

        $this->assertSame(
            900,
            $data['expiresAt'] - $data['createdAt']
        );

        $this->assertStringNotContainsString(
            $invite['token'],
            json_encode($data, JSON_THROW_ON_ERROR)
        );

        $this->assertStringNotContainsString(
            $invite['token'],
            json_encode($invite['result'], JSON_THROW_ON_ERROR)
        );

        $result = $this->service->validateToken(
            $invite['token']
        );

        $this->assertSame(200, $result['httpStatus']);
        $this->assertTrue($result['valid']);
        $this->assertArrayNotHasKey('email', $result);
    }

    public function test_acceptance_creates_admin_and_consumes_token(): void
    {
        $invite = $this->invitation();
        $identity = $this->identity($invite);

        $result = $this->service->accept(
            $invite['token'],
            $identity,
            'Nuevo administrador'
        );

        $this->assertSame(201, $result['httpStatus']);

        $profile = $this->firestore->collection('users')
            ->document($identity['uid'])
            ->snapshot();

        $this->assertTrue($profile->exists());
        $this->assertSame('admin', $profile->data()['role']);
        $this->assertSame('active', $profile->data()['status']);

        $this->assertSame(
            $identity['uid'],
            $profile->data()['authSubject']
        );

        $second = $this->service->accept(
            $invite['token'],
            $identity,
            'Segundo intento'
        );

        $this->assertSame(410, $second['httpStatus']);
    }

    public function test_wrong_email_cannot_accept_invitation(): void
    {
        $invite = $this->invitation();
        $identity = $this->identity($invite);
        $identity['email'] = 'different@example.com';

        $result = $this->service->accept(
            $invite['token'],
            $identity,
            'Usuario incorrecto'
        );

        $this->assertSame(403, $result['httpStatus']);

        $this->assertFalse(
            $this->firestore->collection('users')
                ->document($identity['uid'])
                ->snapshot()
                ->exists()
        );
    }

    public function test_existing_customer_cannot_be_promoted(): void
    {
        $invite = $this->invitation();
        $identity = $this->identity($invite);

        $reference = $this->firestore->collection('users')
            ->document($identity['uid']);

        $reference->set([
            'authSubject' => $identity['uid'],
            'role' => 'customer',
            'status' => 'active',
            'email' => $identity['email'],
        ]);

        $result = $this->service->accept(
            $invite['token'],
            $identity,
            'Comprador existente'
        );

        $this->assertSame(409, $result['httpStatus']);

        $this->assertSame(
            'customer',
            $reference->snapshot()->data()['role']
        );
    }

    public function test_expired_invitation_is_rejected(): void
    {
        $invite = $this->invitation();

        $this->firestore->collection('adminInvitations')
            ->document($invite['id'])
            ->update([
                ['path' => 'expiresAt', 'value' => time() - 1],
            ]);

        $validation = $this->service->validateToken(
            $invite['token']
        );

        $acceptance = $this->service->accept(
            $invite['token'],
            $this->identity($invite),
            'Usuario de prueba'
        );

        $this->assertSame(410, $validation['httpStatus']);
        $this->assertSame(410, $acceptance['httpStatus']);
    }

    public function test_revoked_invitation_cannot_be_used(): void
    {
        $invite = $this->invitation();

        $result = $this->service->revoke(
            $this->adminId,
            $invite['id']
        );

        $this->assertSame(200, $result['httpStatus']);

        $validation = $this->service->validateToken(
            $invite['token']
        );

        $acceptance = $this->service->accept(
            $invite['token'],
            $this->identity($invite),
            'Usuario de prueba'
        );

        $this->assertSame(410, $validation['httpStatus']);
        $this->assertSame(410, $acceptance['httpStatus']);
    }

    public function test_sixth_invitation_is_rate_limited(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $invite = $this->invitation($i);

            // Cancelar no debe reiniciar el limite de envios.
            $result = $this->service->revoke(
                $this->adminId,
                $invite['id']
            );

            $this->assertSame(200, $result['httpStatus']);
        }

        $result = $this->service->create(
            $this->adminId,
            $this->email(6),
            AdminInvitationSecurity::generateToken()
        );

        $this->assertSame(429, $result['httpStatus']);

        $this->assertSame(
            'ADMIN_INVITATION_RATE_LIMIT',
            $result['code']
        );

        $this->assertSame(5, $result['limit']);
        $this->assertSame(0, $result['remaining']);

        $this->assertGreaterThan(0, $result['retryAfter']);

        $this->assertLessThanOrEqual(
            1800,
            $result['retryAfter']
        );
    }

    public function test_duplicate_recipient_is_blocked(): void
    {
        $invite = $this->invitation();

        $result = $this->service->create(
            $this->adminId,
            $invite['email'],
            AdminInvitationSecurity::generateToken()
        );

        $this->assertContains(
            $result['httpStatus'],
            [409, 429]
        );
    }

    public function test_suspended_issuer_invalidates_invitation(): void
    {
        $invite = $this->invitation();

        $this->firestore->collection('users')
            ->document($this->adminId)
            ->update([
                ['path' => 'status', 'value' => 'suspended'],
            ]);

        $validation = $this->service->validateToken(
            $invite['token']
        );

        $acceptance = $this->service->accept(
            $invite['token'],
            $this->identity($invite),
            'Usuario de prueba'
        );

        $this->assertSame(410, $validation['httpStatus']);
        $this->assertSame(410, $acceptance['httpStatus']);
    }

    public function test_non_admin_cannot_create_invitation(): void
    {
        $this->firestore->collection('users')
            ->document($this->adminId)
            ->update([
                ['path' => 'role', 'value' => 'customer'],
            ]);

        $result = $this->service->create(
            $this->adminId,
            $this->email(),
            AdminInvitationSecurity::generateToken()
        );

        $this->assertSame(403, $result['httpStatus']);
    }

    public function test_validation_limit_persists_by_ip(): void
    {
        $limiter = new AdminInvitationValidationLimiter(
            $this->firestore
        );

        for ($i = 0; $i < 5; $i++) {
            $result = $limiter->consume(
                '192.0.2.10',
                AdminInvitationSecurity::generateToken()
            );

            $this->assertTrue($result['allowed']);
        }

        $anotherInstance = new AdminInvitationValidationLimiter(
            $this->firestore
        );

        $result = $anotherInstance->consume(
            '192.0.2.10',
            AdminInvitationSecurity::generateToken()
        );

        $this->assertFalse($result['allowed']);
        $this->assertSame(5, $result['limit']);
        $this->assertGreaterThan(0, $result['retryAfter']);
    }

    public function test_validation_limit_persists_across_ips(): void
    {
        $invite = $this->invitation();

        $limiter = new AdminInvitationValidationLimiter(
            $this->firestore
        );

        for ($i = 1; $i <= 5; $i++) {
            $result = $limiter->consume(
                '192.0.2.' . $i,
                $invite['token']
            );

            $this->assertTrue($result['allowed']);
        }

        $result = $limiter->consume(
            '192.0.2.6',
            $invite['token']
        );

        $this->assertFalse($result['allowed']);
        $this->assertSame(5, $result['limit']);
    }

    public function test_delivery_failure_revokes_invitation(): void
    {
        $invite = $this->invitation();

        $result = $this->service->revoke(
            $this->adminId,
            $invite['id'],
            true
        );

        $this->assertSame(200, $result['httpStatus']);

        $snapshot = $this->firestore
            ->collection('adminInvitations')
            ->document($invite['id'])
            ->snapshot();

        $this->assertSame(
            'delivery_failed',
            $snapshot->data()['status']
        );

        $validation = $this->service->validateToken(
            $invite['token']
        );

        $this->assertSame(410, $validation['httpStatus']);
    }

    public function test_reactivated_issuer_cannot_restore_old_invitation(): void
    {
        $invite = $this->invitation();

        $reference = $this->firestore
            ->collection('users')
            ->document($this->adminId);

        $reference->update([
            ['path' => 'status', 'value' => 'suspended'],
            [
                'path' => 'updatedAt',
                'value' => new Timestamp(
                    new DateTimeImmutable('+1 second')
                ),
            ],
        ]);

        $reference->update([
            ['path' => 'status', 'value' => 'active'],
            [
                'path' => 'updatedAt',
                'value' => new Timestamp(
                    new DateTimeImmutable('+2 seconds')
                ),
            ],
        ]);

        $validation = $this->service->validateToken(
            $invite['token']
        );

        $acceptance = $this->service->accept(
            $invite['token'],
            $this->identity($invite),
            'Administrador invitado'
        );

        $this->assertSame(410, $validation['httpStatus']);
        $this->assertSame(410, $acceptance['httpStatus']);
    }

    public function test_another_admin_cannot_revoke_foreign_invitation(): void
    {
        $invite = $this->invitation();
        $other = 'other-' . $this->suffix;

        $this->firestore->collection('users')
            ->document($other)
            ->set([
                'authSubject' => $other,
                'role' => 'admin',
                'status' => 'active',
                'email' => $other . '@example.com',
                'updatedAt' => new Timestamp(
                    new DateTimeImmutable()
                ),
            ]);

        $result = $this->service->revoke(
            $other,
            $invite['id']
        );

        $this->assertSame(404, $result['httpStatus']);

        $result = $this->service->index($other);

        $this->assertSame(0, $result['count']);

        $validation = $this->service->validateToken(
            $invite['token']
        );

        $this->assertSame(200, $validation['httpStatus']);
    }

    public function test_deleted_issuer_invalidates_invitation(): void
    {
        $invite = $this->invitation();

        $this->firestore->collection('users')
            ->document($this->adminId)
            ->delete();

        $validation = $this->service->validateToken(
            $invite['token']
        );

        $acceptance = $this->service->accept(
            $invite['token'],
            $this->identity($invite),
            'Administrador invitado'
        );

        $this->assertSame(410, $validation['httpStatus']);
        $this->assertSame(410, $acceptance['httpStatus']);
    }

}
