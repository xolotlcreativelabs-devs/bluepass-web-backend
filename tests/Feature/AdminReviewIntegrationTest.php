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

class AdminReviewIntegrationTest extends TestCase
{
    private ?FirestoreClient $firestore = null;

    private string $prefix;

    private string $adminId;

    private string $sellerId;

    private string $secondSellerId;

    private string $buyerId;

    private string $secondBuyerId;

    private string $staffId;

    private string $suspendedAdminId;

    private string $eventId;

    private string $secondEventId;

    private array $documents = [];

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

        $firestore = app(FirestoreClient::class);

        $this->assertStringStartsWith(
            'projects/demo-bluepass-hu04/databases/',
            $firestore->collection('events')->name()
        );

        $this->firestore = $firestore;

        $this->prefix = 'admin-review-' .
            bin2hex(random_bytes(8));

        $this->adminId = $this->prefix . '-admin';
        $this->sellerId = $this->prefix . '-seller';
        $this->secondSellerId = $this->prefix . '-seller2';
        $this->buyerId = $this->prefix . '-buyer';
        $this->secondBuyerId = $this->prefix . '-buyer2';
        $this->staffId = $this->prefix . '-staff';
        $this->suspendedAdminId =
            $this->prefix . '-suspended';

        $this->eventId = $this->prefix . '-event';
        $this->secondEventId = $this->prefix . '-event2';

        $this->createUser(
            $this->adminId,
            'Administrador DEMO',
            'admin'
        );

        $this->createUser(
            $this->sellerId,
            'Organizador Musical DEMO',
            'seller'
        );

        $this->createUser(
            $this->secondSellerId,
            'Organizador Deportivo DEMO',
            'seller'
        );

        $this->createUser(
            $this->buyerId,
            'Comprador Musical DEMO',
            'customer'
        );

        $this->createUser(
            $this->secondBuyerId,
            'Comprador Deportivo DEMO',
            'customer'
        );

        $this->createUser(
            $this->staffId,
            'Personal DEMO',
            'staff'
        );

        $this->createUser(
            $this->suspendedAdminId,
            'Administrador Suspendido',
            'admin',
            'suspended'
        );

        $this->createEvent(
            $this->eventId,
            $this->sellerId,
            'Festival Musical DEMO'
        );

        $this->createEvent(
            $this->secondEventId,
            $this->secondSellerId,
            'Encuentro Deportivo DEMO'
        );

        $this->createReview(
            $this->eventId,
            $this->buyerId,
            $this->sellerId,
            5,
            'Excelente organizacion musical.',
            'published'
        );

        $this->createReview(
            $this->eventId,
            $this->secondBuyerId,
            $this->sellerId,
            2,
            'La experiencia necesita mejorar.',
            'published'
        );

        $this->createReview(
            $this->secondEventId,
            $this->buyerId,
            $this->secondSellerId,
            3,
            'Buena experiencia deportiva.',
            'published'
        );
    }

    private function createUser(
        string $uid,
        string $name,
        string $role,
        string $status = 'active'
    ): void {
        $reference = $this->firestore
            ->collection('users')
            ->document($uid);

        $reference->create([
            'name' => $name,
            'email' => $uid . '@example.test',
            'role' => $role,
            'status' => $status,
            'authSubject' => $uid,
        ]);

        $this->documents[] = $reference;
    }

    private function createEvent(
        string $eventId,
        string $sellerId,
        string $name
    ): void {
        $reference = $this->firestore
            ->collection('events')
            ->document($eventId);

        $now = new DateTimeImmutable();

        $reference->create([
            'name' => $name,
            'sellerId' => $sellerId,
            'status' => 'published',
            'visibility' => 'public',
            'isPrivate' => false,
            'date' => new Timestamp(
                $now->modify('-5 days')
            ),
            'endAt' => new Timestamp(
                $now->modify('-4 days')
            ),
        ]);

        $this->documents[] = $reference;
    }

    private function createReview(
        string $eventId,
        string $buyerId,
        string $sellerId,
        int $rating,
        string $comment,
        string $status
    ): void {
        $reference = $this->firestore
            ->collection('events')
            ->document($eventId)
            ->collection('reviews')
            ->document($buyerId);

        $now = new Timestamp(
            new DateTimeImmutable()
        );

        $reference->create([
            'eventId' => $eventId,
            'userId' => $buyerId,
            'sellerId' => $sellerId,
            'authorName' => 'Comprador DEMO',
            'rating' => $rating,
            'comment' => $comment,
            'status' => $status,
            'createdAt' => $now,
            'updatedAt' => $now,
        ]);

        $this->documents[] = $reference;
    }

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
            'email' => $uid . '@example.test',
            'emailVerified' => true,
            'disabled' => false,
            'createdAt' => '2026-12-14T12:00:00Z',
        ]);

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->with('admin-review-test-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(
            Auth::class,
            $auth
        );

        $this->withToken(
            'admin-review-test-token'
        );
    }

    private function detailEndpoint(
        ?string $eventId = null,
        ?string $reviewId = null
    ): string {
        return '/api/admin/events/' .
            ($eventId ?? $this->eventId) .
            '/reviews/' .
            ($reviewId ?? $this->buyerId);
    }

    public function test_requires_authentication(): void
    {
        $this->getJson('/api/admin/reviews')
            ->assertStatus(401);

        $this->getJson($this->detailEndpoint())
            ->assertStatus(401);
    }

    public function test_customer_is_denied(): void
    {
        $this->assertRoleDenied($this->buyerId);
    }

    public function test_seller_is_denied(): void
    {
        $this->assertRoleDenied($this->sellerId);
    }

    public function test_staff_is_denied(): void
    {
        $this->assertRoleDenied($this->staffId);
    }

    public function test_suspended_admin_is_denied(): void
    {
        $this->assertRoleDenied(
            $this->suspendedAdminId
        );
    }

    private function assertRoleDenied(
        string $uid
    ): void {
        $this->authenticate($uid);

        $this->getJson('/api/admin/reviews')
            ->assertStatus(403);

        $this->getJson($this->detailEndpoint())
            ->assertStatus(403);
    }

    public function test_admin_can_list_reviews(): void
    {
        $this->authenticate($this->adminId);

        $this->getJson(
            '/api/admin/reviews?eventId=' .
            $this->eventId
        )
            ->assertOk()
            ->assertJsonCount(2, 'reviews')
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonStructure([
                'message',
                'reviews' => [
                    '*' => [
                        'id',
                        'eventId',
                        'eventName',
                        'sellerId',
                        'sellerName',
                        'buyerId',
                        'buyerName',
                        'rating',
                        'comment',
                        'status',
                        'createdAt',
                        'updatedAt',
                        'moderation',
                    ],
                ],
                'indicators' => [
                    'total',
                    'published',
                    'hidden',
                    'averageRating',
                ],
                'pagination',
            ]);
    }

    public function test_filter_by_event(): void
    {
        $this->authenticate($this->adminId);

        $this->getJson(
            '/api/admin/reviews?eventId=' .
            $this->secondEventId
        )
            ->assertOk()
            ->assertJsonCount(1, 'reviews')
            ->assertJsonPath(
                'reviews.0.eventId',
                $this->secondEventId
            );
    }

    public function test_filter_by_seller(): void
    {
        $this->authenticate($this->adminId);

        $this->getJson(
            '/api/admin/reviews?sellerId=' .
            $this->secondSellerId
        )
            ->assertOk()
            ->assertJsonCount(1, 'reviews')
            ->assertJsonPath(
                'reviews.0.sellerId',
                $this->secondSellerId
            );
    }

    public function test_filter_by_rating(): void
    {
        $this->authenticate($this->adminId);

        $this->getJson(
            '/api/admin/reviews?eventId=' .
            $this->eventId .
            '&rating=5'
        )
            ->assertOk()
            ->assertJsonCount(1, 'reviews')
            ->assertJsonPath('reviews.0.rating', 5);
    }

    public function test_filter_by_status(): void
    {
        $this->authenticate($this->adminId);

        $this->getJson(
            '/api/admin/reviews?eventId=' .
            $this->eventId .
            '&status=published'
        )
            ->assertOk()
            ->assertJsonCount(2, 'reviews');
    }

    public function test_search_by_comment(): void
    {
        $this->authenticate($this->adminId);

        $this->getJson(
            '/api/admin/reviews?eventId=' .
            $this->eventId .
            '&search=EXCELENTE'
        )
            ->assertOk()
            ->assertJsonCount(1, 'reviews')
            ->assertJsonPath(
                'reviews.0.id',
                $this->buyerId
            );
    }

    public function test_search_by_buyer(): void
    {
        $this->authenticate($this->adminId);

        $this->getJson(
            '/api/admin/reviews?eventId=' .
            $this->eventId .
            '&search=Comprador%20Musical'
        )
            ->assertOk()
            ->assertJsonCount(1, 'reviews')
            ->assertJsonPath(
                'reviews.0.id',
                $this->buyerId
            );
    }

    public function test_search_by_event_name(): void
    {
        $this->authenticate($this->adminId);

        $this->getJson(
            '/api/admin/reviews?eventId=' .
            $this->eventId .
            '&search=Festival%20Musical'
        )
            ->assertOk()
            ->assertJsonCount(2, 'reviews');
    }

    public function test_search_by_seller_name(): void
    {
        $this->authenticate($this->adminId);

        $this->getJson(
            '/api/admin/reviews?eventId=' .
            $this->eventId .
            '&search=Organizador%20Musical'
        )
            ->assertOk()
            ->assertJsonCount(2, 'reviews');
    }

    public function test_pagination_and_sorting(): void
    {
        $this->authenticate($this->adminId);

        $base = '/api/admin/reviews?eventId=' .
            $this->eventId .
            '&perPage=1&sortBy=rating&sortOrder=desc';

        $this->getJson($base . '&page=1')
            ->assertOk()
            ->assertJsonCount(1, 'reviews')
            ->assertJsonPath('reviews.0.rating', 5)
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('pagination.lastPage', 2)
            ->assertJsonPath(
                'pagination.hasNextPage',
                true
            );

        $this->getJson($base . '&page=2')
            ->assertOk()
            ->assertJsonCount(1, 'reviews')
            ->assertJsonPath('reviews.0.rating', 2)
            ->assertJsonPath(
                'pagination.hasPreviousPage',
                true
            );
    }

    public function test_empty_results(): void
    {
        $this->authenticate($this->adminId);

        $this->getJson(
            '/api/admin/reviews?eventId=' .
            $this->prefix .
            '-missing'
        )
            ->assertOk()
            ->assertJsonCount(0, 'reviews')
            ->assertJsonPath('pagination.total', 0);
    }

    public function test_invalid_filters(): void
    {
        $this->authenticate($this->adminId);

        $this->getJson(
            '/api/admin/reviews?rating=6&status=invalid&page=0&perPage=500'
        )
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'rating',
                'status',
                'page',
                'perPage',
            ]);
    }

    public function test_unknown_parameters(): void
    {
        $this->authenticate($this->adminId);

        $this->getJson(
            '/api/admin/reviews?unknown=value'
        )->assertStatus(422);
    }

    public function test_admin_can_consult_detail(): void
    {
        $this->authenticate($this->adminId);

        $this->getJson($this->detailEndpoint())
            ->assertOk()
            ->assertJsonPath(
                'review.id',
                $this->buyerId
            )
            ->assertJsonPath(
                'review.eventName',
                'Festival Musical DEMO'
            )
            ->assertJsonPath(
                'review.sellerName',
                'Organizador Musical DEMO'
            )
            ->assertJsonPath(
                'review.buyerName',
                'Comprador Musical DEMO'
            )
            ->assertJsonPath('review.rating', 5)
            ->assertJsonPath(
                'review.status',
                'published'
            )
            ->assertJsonCount(
                0,
                'moderationHistory'
            );
    }

    public function test_missing_review_returns_404(): void
    {
        $this->authenticate($this->adminId);

        $this->getJson(
            $this->detailEndpoint(
                $this->eventId,
                $this->prefix . '-missing'
            )
        )->assertStatus(404);
    }

    public function test_missing_event_returns_404(): void
    {
        $this->authenticate($this->adminId);

        $this->getJson(
            $this->detailEndpoint(
                $this->prefix . '-missing',
                $this->buyerId
            )
        )->assertStatus(404);
    }

    public function test_hide_contract_and_audit(): void
    {
        $this->authenticate($this->adminId);

        $this->patchJson(
            $this->detailEndpoint() . '/hide'
        )
            ->assertOk()
            ->assertJsonPath(
                'review.status',
                'hidden'
            );

        $this->getJson(
            $this->detailEndpoint()
        )
            ->assertOk()
            ->assertJsonPath(
                'review.status',
                'hidden'
            )
            ->assertJsonPath(
                'review.moderation.action',
                'hidden'
            )
            ->assertJsonPath(
                'review.moderation.actorId',
                $this->adminId
            )
            ->assertJsonPath(
                'review.moderation.actorName',
                'Administrador DEMO'
            )
            ->assertJsonCount(
                1,
                'moderationHistory'
            );
    }

    public function test_hidden_reviews_in_directory(): void
    {
        $this->authenticate($this->adminId);

        $this->patchJson(
            $this->detailEndpoint() . '/hide'
        )->assertOk();

        $this->getJson(
            '/api/admin/reviews?eventId=' .
            $this->eventId .
            '&status=hidden'
        )
            ->assertOk()
            ->assertJsonCount(1, 'reviews')
            ->assertJsonPath(
                'reviews.0.status',
                'hidden'
            )
            ->assertJsonPath(
                'reviews.0.moderation.actorId',
                $this->adminId
            );
    }

    public function test_moderation_is_not_duplicated(): void
    {
        $this->authenticate($this->adminId);

        $endpoint = $this->detailEndpoint() .
            '/hide';

        $this->patchJson($endpoint)
            ->assertOk();

        $this->patchJson($endpoint)
            ->assertStatus(409);

        $this->getJson($this->detailEndpoint())
            ->assertOk()
            ->assertJsonCount(
                1,
                'moderationHistory'
            );
    }

    public function test_private_responses(): void
    {
        $this->authenticate($this->adminId);

        foreach ([
            '/api/admin/reviews',
            $this->detailEndpoint(),
        ] as $endpoint) {
            $response = $this->getJson($endpoint);

            $response->assertOk();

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

    public function test_indicators_are_consistent(): void
    {
        $this->authenticate($this->adminId);

        $response = $this->getJson(
            '/api/admin/reviews'
        )->assertOk();

        $indicators = $response->json(
            'indicators'
        );

        $this->assertGreaterThanOrEqual(
            3,
            $indicators['total']
        );

        $this->assertSame(
            $indicators['total'],
            $indicators['published'] +
                $indicators['hidden']
        );

        $this->assertGreaterThanOrEqual(
            1,
            $indicators['averageRating']
        );

        $this->assertLessThanOrEqual(
            5,
            $indicators['averageRating']
        );

        $this->patchJson(
            $this->detailEndpoint() . '/hide'
        )->assertOk();

        $updated = $this->getJson(
            '/api/admin/reviews'
        )->assertOk()->json('indicators');

        $this->assertSame(
            $indicators['total'],
            $updated['total']
        );

        $this->assertSame(
            $indicators['published'] - 1,
            $updated['published']
        );

        $this->assertSame(
            $indicators['hidden'] + 1,
            $updated['hidden']
        );

        $this->assertEquals(
            $indicators['averageRating'],
            $updated['averageRating']
        );
    }

    protected function tearDown(): void
    {
        try {
            if (
                $this->firestore !== null &&
                isset($this->prefix) &&
                app()->environment('testing') &&
                getenv('FIRESTORE_EMULATOR_HOST')
                    === '127.0.0.1:8080' &&
                getenv('GOOGLE_CLOUD_PROJECT')
                    === 'demo-bluepass-hu04'
            ) {
                foreach (
                    $this->firestore
                        ->collection('audit_logs')
                        ->where(
                            'actorId',
                            '=',
                            $this->adminId
                        )
                        ->documents() as $document
                ) {
                    $document->reference()->delete();
                }

                foreach (
                    array_reverse($this->documents)
                    as $document
                ) {
                    $document->delete();
                }
            }
        } finally {
            parent::tearDown();
        }
    }
}