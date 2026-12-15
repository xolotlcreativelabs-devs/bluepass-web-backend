<?php

namespace Tests\Feature;

use Kreait\Firebase\Auth\UserRecord;
use Kreait\Firebase\Contract\Auth;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\UnencryptedToken;
use Mockery;
use Tests\TestCase;

class AuthSessionTest extends TestCase
{
    public function test_session_requires_a_firebase_token(): void
    {
        $response = $this->postJson(
            '/api/auth/session',
            []
        );

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['idToken']);
    }

    public function test_session_rejects_an_invalid_token(): void
    {
        $response = $this->postJson(
            '/api/auth/session',
            [
                'idToken' => 'token-invalido-de-prueba',
            ]
        );

        $response->assertStatus(401);
    }

    public function test_session_rejects_a_revoked_firebase_token(): void
    {
        $uid = 'revoked-session-test-user';

        $now = time();

        $token = Mockery::mock(
            UnencryptedToken::class
        );

        $token->shouldReceive('claims')
            ->andReturn(new DataSet([
                'sub' => $uid,
                'auth_time' => $now - 600,
            ], ''));

        $user = UserRecord::fromResponseData([
            'localId' => $uid,
            'email' => 'revoked@example.test',
            'emailVerified' => true,
            'disabled' => false,
            'createdAt' => '1700000000000',
            'validSince' => (string) ($now - 300),
        ]);

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->once()
            ->with('token-revocado-de-prueba', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->once()
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(Auth::class, $auth);

        $firestore = Mockery::mock(
            \Google\Cloud\Firestore\FirestoreClient::class
        );

        $firestore->shouldNotReceive('collection');

        $this->app->instance(
            \Google\Cloud\Firestore\FirestoreClient::class,
            $firestore
        );

        $this->postJson('/api/auth/session', [
            'idToken' => 'token-revocado-de-prueba',
        ])
            ->assertStatus(401)
            ->assertJson([
                'message' => 'Token de autenticación inválido, expirado o revocado.',
            ]);
    }
}