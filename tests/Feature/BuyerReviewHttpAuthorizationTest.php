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

class BuyerReviewHttpAuthorizationTest extends TestCase
{
    private FirestoreClient $firestore;

    private string $eventId;
    private string $buyerId;
    private string $otherBuyerId;
    private string $sellerId;
    private string $adminId;
    private string $orderId;
    private string $ticketId;
    private string $paymentReference;

    protected function setUp(): void
    {
        parent::setUp();

        // Ejecutar exclusivamente con Firestore Emulator.
        if (
            getenv('FIRESTORE_EMULATOR_HOST') !== '127.0.0.1:8080' ||
            getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-bluepass-hu04'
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

        $suffix = bin2hex(random_bytes(8));

        $this->eventId = 'review-http-event-' . $suffix;
        $this->buyerId = 'review-http-buyer-' . $suffix;
        $this->otherBuyerId = 'review-http-other-' . $suffix;
        $this->sellerId = 'review-http-seller-' . $suffix;
        $this->adminId = 'review-http-admin-' . $suffix;
        $this->orderId = 'review-http-order-' . $suffix;
        $this->ticketId = 'review-http-ticket-' . $suffix;
        $this->paymentReference = 'review-http-payment-' . $suffix;

        $this->createUser(
            $this->buyerId,
            'customer'
        );

        $this->createUser(
            $this->otherBuyerId,
            'customer'
        );

        $this->createUser(
            $this->sellerId,
            'seller'
        );

        $this->createUser(
            $this->adminId,
            'admin'
        );

        $now = new DateTimeImmutable();

        $this->firestore
            ->collection('events')
            ->document($this->eventId)
            ->set([
                'name' => 'Evento finalizado BluePass',
                'status' => 'published',
                'visibility' => 'public',
                'isPrivate' => false,
                'sellerId' => $this->sellerId,
                'date' => new Timestamp(
                    $now->modify('-5 days')
                ),
                'endAt' => new Timestamp(
                    $now->modify('-4 days')
                ),
            ]);

        $this->firestore
            ->collection('orders')
            ->document($this->orderId)
            ->set([
                'userId' => $this->buyerId,
                'eventId' => $this->eventId,
                'sellerId' => $this->sellerId,
                'status' => 'paid',
                'paymentReference' =>
                    $this->paymentReference,
                'issuedTicketIds' => [
                    $this->ticketId,
                ],
                'paidAt' => new Timestamp(
                    $now->modify('-10 days')
                ),
            ]);

        $this->firestore
            ->collection('tickets')
            ->document($this->ticketId)
            ->set([
                'userId' => $this->buyerId,
                'eventId' => $this->eventId,
                'orderId' => $this->orderId,
                'ticketTypeId' => 'general',
                'status' => 'valid',
                'issuedAt' => new Timestamp(
                    $now->modify('-10 days')
                ),
            ]);

        $this->firestore
            ->collection('paymentReferences')
            ->document(
                hash('sha256', $this->paymentReference)
            )
            ->set([
                'orderId' => $this->orderId,
                'paymentReference' =>
                    $this->paymentReference,
                'createdAt' => new Timestamp(
                    $now->modify('-10 days')
                ),
            ]);
    }

    /**
     * Crear un perfil de prueba en Firestore.
     */
    private function createUser(
        string $uid,
        string $role
    ): void {
        $this->firestore
            ->collection('users')
            ->document($uid)
            ->set([
                'name' => 'Usuario de prueba',
                'email' => $uid . '@example.com',
                'role' => $role,
                'status' => 'active',
                'authSubject' => $uid,
            ]);
    }

    /**
     * Simular la autenticacion de Firebase.
     */
    private function authenticate(
        string $uid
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
            'emailVerified' => true,
            'disabled' => false,
            'createdAt' => '2026-11-12T12:00:00Z',
        ]);

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->with('token-ficticio', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(
            Auth::class,
            $auth
        );

        $this->withToken('token-ficticio');
    }

    /**
     * Obtener la ruta del servicio solicitado.
     */
    private function endpoint(
        string $name
    ): string {
        return '/api/events/' .
            $this->eventId .
            '/reviews/' .
            $name;
    }

    /**
     * Crear una resena propia.
     */
    private function createReview(
        string $status = 'published'
    ): void {
        $now = new Timestamp(
            new DateTimeImmutable()
        );

        $this->firestore
            ->collection('events')
            ->document($this->eventId)
            ->collection('reviews')
            ->document($this->buyerId)
            ->set([
                'eventId' => $this->eventId,
                'userId' => $this->buyerId,
                'sellerId' => $this->sellerId,
                'authorName' => 'Comprador de prueba',
                'rating' => 5,
                'comment' => 'Excelente evento BluePass.',
                'status' => $status,
                'createdAt' => $now,
                'updatedAt' => $now,
            ]);
    }

    public function test_eligibility_requires_authentication(): void
    {
        $this->getJson(
            $this->endpoint('eligibility')
        )->assertStatus(401);
    }

    public function test_own_review_requires_authentication(): void
    {
        $this->getJson(
            $this->endpoint('me')
        )->assertStatus(401);
    }

    public function test_invalid_token_is_rejected(): void
    {
        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->with('token-invalido', false)
            ->andThrow(
                new \Kreait\Firebase\Exception\Auth\FailedToVerifyToken(
                    'Token invalido'
                )
            );

        $this->app->instance(
            Auth::class,
            $auth
        );

        $this->withToken('token-invalido')
            ->getJson(
                $this->endpoint('eligibility')
            )
            ->assertStatus(401);

        $this->withToken('token-invalido')
            ->getJson(
                $this->endpoint('me')
            )
            ->assertStatus(401);
    }

    public function test_customer_can_consult_eligibility(): void
    {
        $this->authenticate(
            $this->buyerId
        );

        $this->getJson(
            $this->endpoint('eligibility')
        )
            ->assertStatus(200)
            ->assertJsonPath(
                'eventId',
                $this->eventId
            )
            ->assertJsonPath(
                'eligibility.canCreate',
                true
            )
            ->assertJsonPath(
                'eligibility.canEdit',
                false
            )
            ->assertJsonPath(
                'eligibility.hasReview',
                false
            )
            ->assertJsonPath(
                'eligibility.reason',
                null
            );
    }

    public function test_customer_without_purchase_is_not_eligible(): void
    {
        $this->authenticate(
            $this->otherBuyerId
        );

        $this->getJson(
            $this->endpoint('eligibility')
        )
            ->assertStatus(200)
            ->assertJsonPath(
                'eligibility.canCreate',
                false
            )
            ->assertJsonPath(
                'eligibility.canEdit',
                false
            )
            ->assertJsonPath(
                'eligibility.reason',
                'no_eligible_purchase'
            );
    }

    public function test_customer_can_consult_own_review(): void
    {
        $this->createReview();

        $this->authenticate(
            $this->buyerId
        );

        $this->getJson(
            $this->endpoint('me')
        )
            ->assertStatus(200)
            ->assertJsonPath(
                'review.eventId',
                $this->eventId
            )
            ->assertJsonPath(
                'review.rating',
                5
            )
            ->assertJsonPath(
                'review.status',
                'published'
            )
            ->assertJsonPath(
                'review.comment',
                'Excelente evento BluePass.'
            );
    }

    public function test_customer_without_review_receives_null(): void
    {
        $this->authenticate(
            $this->buyerId
        );

        $this->getJson(
            $this->endpoint('me')
        )
            ->assertStatus(200)
            ->assertJsonStructure([
                'message',
                'eventId',
                'review',
            ])
            ->assertJsonPath(
                'review',
                null
            );
    }

    public function test_customer_can_consult_own_hidden_review(): void
    {
        $this->createReview('hidden');

        $this->authenticate(
            $this->buyerId
        );

        $this->getJson(
            $this->endpoint('me')
        )
            ->assertStatus(200)
            ->assertJsonPath(
                'review.status',
                'hidden'
            );
    }

    public function test_other_customer_cannot_access_hidden_review(): void
    {
        $this->createReview('hidden');

        $this->authenticate(
            $this->otherBuyerId
        );

        $this->getJson(
            $this->endpoint('me')
        )
            ->assertStatus(200)
            ->assertJsonPath(
                'review',
                null
            )
            ->assertDontSee(
                'Excelente evento BluePass.'
            );
    }

    public function test_seller_cannot_access_buyer_endpoints(): void
    {
        $this->authenticate(
            $this->sellerId
        );

        $this->getJson(
            $this->endpoint('eligibility')
        )->assertStatus(403);

        $this->getJson(
            $this->endpoint('me')
        )->assertStatus(403);
    }

    public function test_admin_cannot_access_buyer_endpoints(): void
    {
        $this->authenticate(
            $this->adminId
        );

        $this->getJson(
            $this->endpoint('eligibility')
        )->assertStatus(403);

        $this->getJson(
            $this->endpoint('me')
        )->assertStatus(403);
    }

    public function test_suspended_customer_cannot_access_endpoints(): void
    {
        $this->firestore
            ->collection('users')
            ->document($this->buyerId)
            ->update([
                [
                    'path' => 'status',
                    'value' => 'suspended',
                ],
            ]);

        $this->authenticate(
            $this->buyerId
        );

        $this->getJson(
            $this->endpoint('eligibility')
        )->assertStatus(403);

        $this->getJson(
            $this->endpoint('me')
        )->assertStatus(403);
    }

    public function test_query_parameters_cannot_override_identity(): void
    {
        $this->createReview();

        $this->authenticate(
            $this->otherBuyerId
        );

        foreach (['eligibility', 'me'] as $endpoint) {
            $this->getJson(
                $this->endpoint($endpoint) .
                    '?userId=' .
                    $this->buyerId
            )->assertStatus(422);
        }
    }

    public function test_private_responses_are_not_cached(): void
    {
        $this->authenticate(
            $this->buyerId
        );

        foreach (['eligibility', 'me'] as $endpoint) {
            $response = $this->getJson(
                $this->endpoint($endpoint)
            );

            $response->assertStatus(200);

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
    }

    public function test_complete_review_flow_over_http(): void
    {
        $this->authenticate(
            $this->buyerId
        );

        $this->getJson(
            $this->endpoint('eligibility')
        )
            ->assertStatus(200)
            ->assertJsonPath(
                'eligibility.canCreate',
                true
            );

        $this->postJson(
            '/api/events/' .
                $this->eventId .
                '/reviews',
            [
                'rating' => 5,
                'comment' =>
                    'Excelente experiencia en el evento.',
            ]
        )
            ->assertStatus(201)
            ->assertJsonPath(
                'review.status',
                'published'
            );

        $this->getJson(
            $this->endpoint('eligibility')
        )
            ->assertStatus(200)
            ->assertJsonPath(
                'eligibility.canCreate',
                false
            )
            ->assertJsonPath(
                'eligibility.canEdit',
                true
            )
            ->assertJsonPath(
                'eligibility.hasReview',
                true
            );

        $this->patchJson(
            $this->endpoint('me'),
            [
                'rating' => 4,
                'comment' =>
                    'Muy buena experiencia, recomiendo el evento.',
            ]
        )
            ->assertStatus(200)
            ->assertJsonPath(
                'review.rating',
                4
            );

        $this->getJson(
            $this->endpoint('me')
        )
            ->assertStatus(200)
            ->assertJsonPath(
                'review.rating',
                4
            )
            ->assertJsonPath(
                'review.comment',
                'Muy buena experiencia, recomiendo el evento.'
            );
    }

    /**
     * Eliminar exclusivamente los registros de prueba.
     */
    protected function tearDown(): void
    {
        try {
            if (
                isset($this->firestore) &&
                isset($this->eventId)
            ) {
                $event = $this->firestore
                    ->collection('events')
                    ->document($this->eventId);

                foreach ([
                    $this->buyerId,
                    $this->otherBuyerId,
                ] as $uid) {
                    $event
                        ->collection('reviews')
                        ->document($uid)
                        ->delete();
                }

                $this->firestore
                    ->collection('paymentReferences')
                    ->document(
                        hash(
                            'sha256',
                            $this->paymentReference
                        )
                    )
                    ->delete();

                $this->firestore
                    ->collection('tickets')
                    ->document($this->ticketId)
                    ->delete();

                $this->firestore
                    ->collection('orders')
                    ->document($this->orderId)
                    ->delete();

                $event->delete();

                foreach ([
                    $this->buyerId,
                    $this->otherBuyerId,
                    $this->sellerId,
                    $this->adminId,
                ] as $uid) {
                    $this->firestore
                        ->collection('users')
                        ->document($uid)
                        ->delete();
                }
            }
        } finally {
            parent::tearDown();
        }
    }
}