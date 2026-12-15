<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\FirebaseIdentityService;
use DateTimeImmutable;
use Kreait\Firebase\Auth\UserRecord;
use Kreait\Firebase\Contract\Auth;
use Kreait\Firebase\Exception\Auth\FailedToVerifyToken;
use Kreait\Firebase\Exception\Auth\RevokedIdToken;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\UnencryptedToken;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class FirebaseIdentityServiceTest extends TestCase
{
    private const UID = 'identity-test-user';

    private const TOKEN = 'identity-test-token';

    private function token(array $claims): UnencryptedToken
    {
        $token = Mockery::mock(
            UnencryptedToken::class
        );

        $token->shouldReceive('claims')
            ->andReturn(new DataSet($claims, ''));

        return $token;
    }

    private function user(
        array $overrides = []
    ): UserRecord {
        return UserRecord::fromResponseData(
            array_merge([
                'localId' => self::UID,
                'email' => 'identity@example.com',
                'emailVerified' => true,
                'disabled' => false,
                'createdAt' => '1700000000000',
                'lastLoginAt' => '1700000000000',
            ], $overrides)
        );
    }

    private function auth(
        UnencryptedToken $token,
        UserRecord $user
    ): Auth {
        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->once()
            ->with(self::TOKEN, false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->once()
            ->with(self::UID)
            ->andReturn($user);

        return $auth;
    }

    private function assertRejectedBeforeLookup(
        array $claims
    ): void {
        $token = $this->token($claims);

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->once()
            ->with(self::TOKEN, false)
            ->andReturn($token);

        $auth->shouldNotReceive('getUser');

        $this->expectException(
            FailedToVerifyToken::class
        );

        (new FirebaseIdentityService())->verify(
            $auth,
            self::TOKEN
        );
    }

    public function test_identity_requires_only_one_user_lookup(): void
    {
        $token = $this->token([
            'sub' => self::UID,
            'auth_time' => time() - 60,
        ]);

        $user = $this->user();

        $result = (new FirebaseIdentityService())
            ->verify(
                $this->auth($token, $user),
                self::TOKEN
            );

        $this->assertSame(self::UID, $result['uid']);
        $this->assertSame($token, $result['token']);
        $this->assertSame($user, $result['user']);
    }

    public function test_rejects_revoked_token(): void
    {
        $now = time();

        $token = $this->token([
            'sub' => self::UID,
            'auth_time' => $now - 600,
        ]);

        $user = $this->user([
            'validSince' => (string) ($now - 300),
        ]);

        $this->assertNotNull(
            $user->tokensValidAfterTime
        );

        $this->expectException(
            RevokedIdToken::class
        );

        (new FirebaseIdentityService())->verify(
            $this->auth($token, $user),
            self::TOKEN
        );
    }

    public function test_accepts_token_at_revocation_boundary(): void
    {
        $boundary = time() - 60;

        $token = $this->token([
            'sub' => self::UID,
            'auth_time' => $boundary,
        ]);

        $user = $this->user([
            'validSince' => (string) $boundary,
        ]);

        $this->assertSame(
            $boundary,
            $user->tokensValidAfterTime?->getTimestamp()
        );

        $result = (new FirebaseIdentityService())
            ->verify(
                $this->auth($token, $user),
                self::TOKEN
            );

        $this->assertSame(self::UID, $result['uid']);
    }

    public function test_rejects_invalid_token_without_user_lookup(): void
    {
        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->once()
            ->with(self::TOKEN, false)
            ->andThrow(
                new FailedToVerifyToken('Token invalido.')
            );

        $auth->shouldNotReceive('getUser');

        $this->expectException(
            FailedToVerifyToken::class
        );

        (new FirebaseIdentityService())->verify(
            $auth,
            self::TOKEN
        );
    }

    public function test_rejects_missing_uid(): void
    {
        $this->assertRejectedBeforeLookup([
            'auth_time' => time() - 60,
        ]);
    }

    public function test_rejects_missing_auth_time(): void
    {
        $this->assertRejectedBeforeLookup([
            'sub' => self::UID,
        ]);
    }

    public function test_rejects_future_auth_time(): void
    {
        $this->assertRejectedBeforeLookup([
            'sub' => self::UID,
            'auth_time' => time() + 600,
        ]);
    }

    public function test_rejects_invalid_auth_time(): void
    {
        $this->assertRejectedBeforeLookup([
            'sub' => self::UID,
            'auth_time' => 'invalid-date',
        ]);
    }

    public function test_rejects_mismatched_user(): void
    {
        $token = $this->token([
            'sub' => self::UID,
            'auth_time' => time() - 60,
        ]);

        $user = $this->user([
            'localId' => 'different-user',
        ]);

        $this->expectException(
            FailedToVerifyToken::class
        );

        (new FirebaseIdentityService())->verify(
            $this->auth($token, $user),
            self::TOKEN
        );
    }

    public function test_rejects_when_firebase_is_unavailable(): void
    {
        $token = $this->token([
            'sub' => self::UID,
            'auth_time' => time() - 60,
        ]);

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->once()
            ->with(self::TOKEN, false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->once()
            ->with(self::UID)
            ->andThrow(
                new RuntimeException('Firebase unavailable')
            );

        $this->expectException(FailedToVerifyToken::class);
        $this->expectExceptionMessage(
            'No fue posible verificar la cuenta.'
        );

        (new FirebaseIdentityService())->verify(
            $auth,
            self::TOKEN
        );
    }

    public function test_preserves_disabled_account_information(): void
    {
        $token = $this->token([
            'sub' => self::UID,
            'auth_time' => time() - 60,
        ]);

        $user = $this->user([
            'disabled' => true,
        ]);

        $result = (new FirebaseIdentityService())
            ->verify(
                $this->auth($token, $user),
                self::TOKEN
            );

        $this->assertTrue(
            $result['user']->disabled
        );
    }

    public function test_does_not_reuse_identity_between_requests(): void
    {
        $token = $this->token([
            'sub' => self::UID,
            'auth_time' => time() - 60,
        ]);

        $user = $this->user();

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->twice()
            ->with(self::TOKEN, false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->twice()
            ->with(self::UID)
            ->andReturn($user);

        $service = new FirebaseIdentityService();

        $service->verify($auth, self::TOKEN);

        $result = $service->verify(
            $auth,
            self::TOKEN
        );

        $this->assertSame(self::UID, $result['uid']);
    }

    public function test_accepts_datetime_auth_time(): void
    {
        $token = $this->token([
            'sub' => self::UID,
            'auth_time' => new DateTimeImmutable('-1 minute'),
        ]);

        $user = $this->user();

        $result = (new FirebaseIdentityService())
            ->verify(
                $this->auth($token, $user),
                self::TOKEN
            );

        $this->assertSame(self::UID, $result['uid']);
    }

    public function test_rejects_empty_token(): void
    {
        $auth = Mockery::mock(Auth::class);

        $auth->shouldNotReceive('verifyIdToken');
        $auth->shouldNotReceive('getUser');

        $this->expectException(
            FailedToVerifyToken::class
        );

        (new FirebaseIdentityService())->verify(
            $auth,
            '   '
        );
    }
}