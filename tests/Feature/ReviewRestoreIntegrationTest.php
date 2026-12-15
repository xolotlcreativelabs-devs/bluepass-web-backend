<?php

namespace Tests\Feature;

use App\Services\AuditLogger;
use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Kreait\Firebase\Auth\UserRecord;
use Kreait\Firebase\Contract\Auth;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\UnencryptedToken;
use Mockery;
use Tests\TestCase;

class ReviewRestoreIntegrationTest extends TestCase
{
    private ?FirestoreClient $firestore = null;

    private string $prefix;

    private string $adminId;

    private string $secondAdminId;

    private string $buyerId;

    private string $sellerId;

    private string $staffId;

    private string $suspendedAdminId;

    private string $eventId;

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

        $this->assertSame(
            'projects/demo-bluepass-hu04/databases/(default)/documents/events',
            $firestore->collection('events')->name()
        );

        $this->firestore = $firestore;

        $this->prefix = 'review-restore-' .
            bin2hex(random_bytes(8));

        $this->adminId = $this->prefix . '-admin';

        $this->secondAdminId =
            $this->prefix . '-admin2';

        $this->buyerId = $this->prefix . '-buyer';

        $this->sellerId = $this->prefix . '-seller';

        $this->staffId = $this->prefix . '-staff';

        $this->suspendedAdminId =
            $this->prefix . '-suspended';

        $this->eventId = $this->prefix . '-event';

        $this->createUser(
            $this->adminId,
            'Administrador de prueba',
            'admin'
        );

        $this->createUser(
            $this->secondAdminId,
            'Segundo administrador',
            'admin'
        );

        $this->createUser(
            $this->buyerId,
            'Comprador de prueba',
            'customer'
        );

        $this->createUser(
            $this->sellerId,
            'Vendedor de prueba',
            'seller'
        );

        $this->createUser(
            $this->staffId,
            'Personal de prueba',
            'staff'
        );

        $this->createUser(
            $this->suspendedAdminId,
            'Administrador suspendido',
            'admin',
            'suspended'
        );

        $now = new DateTimeImmutable();

        $event = $firestore
            ->collection('events')
            ->document($this->eventId);

        $event->create([
            'name' => 'Evento restauracion DEMO',
            'description' => 'Evento exclusivo de pruebas.',
            'sellerId' => $this->sellerId,
            'category' => 'Musica',
            'venue' => 'Recinto DEMO',
            'timezone' => 'America/Mexico_City',
            'status' => 'published',
            'visibility' => 'public',
            'isPrivate' => false,
            'date' => new Timestamp(
                $now->modify('-5 days')
            ),
            'endAt' => new Timestamp(
                $now->modify('-4 days')
            ),
            'createdAt' => new Timestamp(
                $now->modify('-10 days')
            ),
            'updatedAt' => new Timestamp($now),
        ]);

        $this->documents[] = $event;

        $review = $this->reviewReference();

        $review->create([
            'eventId' => $this->eventId,
            'userId' => $this->buyerId,
            'sellerId' => $this->sellerId,
            'authorName' => 'Comprador de prueba',
            'rating' => 4,
            'comment' => 'Una excelente experiencia musical.',
            'status' => 'published',
            'createdAt' => new Timestamp(
                $now->modify('-3 days')
            ),
            'updatedAt' => new Timestamp(
                $now->modify('-3 days')
            ),
        ]);

        $this->documents[] = $review;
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

    private function authenticate(string $uid): void
    {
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
            ->with('review-restore-test-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(Auth::class, $auth);

        $this->withToken(
            'review-restore-test-token'
        );
    }

    private function endpoint(
        ?string $eventId = null,
        ?string $reviewId = null
    ): string {
        return '/api/admin/events/' .
            ($eventId ?? $this->eventId) .
            '/reviews/' .
            ($reviewId ?? $this->buyerId);
    }

    private function restoreEndpoint(): string
    {
        return $this->endpoint() . '/restore';
    }

    private function reviewReference()
    {
        return $this->firestore
            ->collection('events')
            ->document($this->eventId)
            ->collection('reviews')
            ->document($this->buyerId);
    }

    private function storedReview(): array
    {
        return $this->reviewReference()
            ->snapshot()
            ->data();
    }

    private function auditRecords(): array
    {
        $records = [];

        $documents = $this->firestore
            ->collection('audit_logs')
            ->where(
                'resourceId',
                '=',
                $this->eventId . ':' . $this->buyerId
            )
            ->documents();

        foreach ($documents as $document) {
            if ($document->exists()) {
                $records[$document->id()] =
                    $document->data();
            }
        }

        return $records;
    }

    private function hideReview(): void
    {
        $this->authenticate($this->adminId);

        $this->patchJson(
            $this->endpoint() . '/hide'
        )
            ->assertOk()
            ->assertJsonPath(
                'review.status',
                'hidden'
            );
    }

    public function test_admin_can_restore_hidden_review(): void
    {
        $this->hideReview();

        $this->patchJson($this->restoreEndpoint())
            ->assertOk()
            ->assertJsonPath(
                'message',
                'Resena restaurada correctamente.'
            )
            ->assertJsonPath(
                'review.id',
                $this->buyerId
            )
            ->assertJsonPath(
                'review.eventId',
                $this->eventId
            )
            ->assertJsonPath(
                'review.status',
                'published'
            );

        $this->assertSame(
            'published',
            $this->storedReview()['status']
        );
    }

    public function test_restore_preserves_original_review_data(): void
    {
        $this->hideReview();

        $before = $this->storedReview();

        $this->patchJson($this->restoreEndpoint())
            ->assertOk();

        $after = $this->storedReview();

        foreach ([
            'eventId',
            'userId',
            'sellerId',
            'authorName',
            'rating',
            'comment',
        ] as $field) {
            $this->assertSame(
                $before[$field],
                $after[$field]
            );
        }

        $this->assertEquals(
            $before['createdAt'],
            $after['createdAt']
        );

        $this->assertInstanceOf(
            Timestamp::class,
            $after['updatedAt']
        );

        $this->assertGreaterThanOrEqual(
            $before['updatedAt']->get(),
            $after['updatedAt']->get()
        );
    }

    public function test_restore_preserves_previous_audit(): void
    {
        $this->hideReview();

        $before = $this->auditRecords();

        $this->assertCount(1, $before);

        $this->patchJson($this->restoreEndpoint())
            ->assertOk();

        $after = $this->auditRecords();

        $this->assertCount(2, $after);

        foreach ($before as $id => $record) {
            $this->assertArrayHasKey($id, $after);

            $this->assertEquals(
                $record,
                $after[$id]
            );
        }
    }

    public function test_restore_records_responsible_admin(): void
    {
        $this->hideReview();

        $this->authenticate(
            $this->secondAdminId
        );

        $this->patchJson($this->restoreEndpoint())
            ->assertOk();

        $restored = array_values(
            array_filter(
                $this->auditRecords(),
                static fn (array $record): bool =>
                    ($record['action'] ?? null)
                        === 'restored'
            )
        );

        $this->assertCount(1, $restored);

        $record = $restored[0];

        $this->assertSame(
            $this->secondAdminId,
            $record['actorId']
        );

        $this->assertSame(
            'admin',
            $record['actorRole']
        );

        $this->assertSame(
            'reviews',
            $record['resourceType']
        );

        $this->assertSame(
            $this->eventId . ':' . $this->buyerId,
            $record['resourceId']
        );

        $this->assertSame(
            ['status'],
            $record['changedFields']
        );

        $this->assertSame(
            'success',
            $record['result']
        );

        $this->assertInstanceOf(
            Timestamp::class,
            $record['createdAt']
        );
    }

    public function test_restore_cannot_be_duplicated(): void
    {
        $this->hideReview();

        $this->patchJson($this->restoreEndpoint())
            ->assertOk();

        $before = $this->auditRecords();

        $this->patchJson($this->restoreEndpoint())
            ->assertStatus(409);

        $this->assertEquals(
            $before,
            $this->auditRecords()
        );

        $this->assertCount(2, $before);
    }

    public function test_published_review_cannot_be_restored(): void
    {
        $this->authenticate($this->adminId);

        $this->patchJson($this->restoreEndpoint())
            ->assertStatus(409);

        $this->assertCount(
            0,
            $this->auditRecords()
        );
    }

    public function test_restore_requires_authentication(): void
    {
        $this->patchJson($this->restoreEndpoint())
            ->assertStatus(401);
    }

    public function test_customer_cannot_restore(): void
    {
        $this->assertRoleDenied($this->buyerId);
    }

    public function test_seller_cannot_restore(): void
    {
        $this->assertRoleDenied($this->sellerId);
    }

    public function test_staff_cannot_restore(): void
    {
        $this->assertRoleDenied($this->staffId);
    }

    public function test_suspended_admin_cannot_restore(): void
    {
        $this->assertRoleDenied(
            $this->suspendedAdminId
        );
    }

    private function assertRoleDenied(
        string $uid
    ): void {
        $this->hideReview();

        $before = $this->auditRecords();

        $this->authenticate($uid);

        $this->patchJson($this->restoreEndpoint())
            ->assertStatus(403);

        $this->assertSame(
            'hidden',
            $this->storedReview()['status']
        );

        $this->assertEquals(
            $before,
            $this->auditRecords()
        );
    }

    public function test_missing_event_returns_404(): void
    {
        $this->authenticate($this->adminId);

        $this->patchJson(
            $this->endpoint(
                $this->prefix . '-missing-event'
            ) . '/restore'
        )->assertStatus(404);
    }

    public function test_missing_review_returns_404(): void
    {
        $this->authenticate($this->adminId);

        $this->patchJson(
            $this->endpoint(
                $this->eventId,
                $this->prefix . '-missing-review'
            ) . '/restore'
        )->assertStatus(404);
    }

    public function test_invalid_identifier_is_rejected(): void
    {
        $this->authenticate($this->adminId);

        $this->patchJson(
            $this->endpoint(
                $this->eventId,
                'invalid.identifier'
            ) . '/restore'
        )->assertStatus(404);
    }

    public function test_additional_fields_are_rejected(): void
    {
        $this->hideReview();

        $this->patchJson(
            $this->restoreEndpoint(),
            [
                'status' => 'published',
                'actorId' => 'another-admin',
            ]
        )->assertStatus(422);

        $this->assertSame(
            'hidden',
            $this->storedReview()['status']
        );
    }

    public function test_query_parameters_are_rejected(): void
    {
        $this->hideReview();

        $this->patchJson(
            $this->restoreEndpoint() .
            '?status=published'
        )->assertStatus(422);

        $this->assertCount(
            1,
            $this->auditRecords()
        );
    }

    public function test_inconsistent_review_is_rejected(): void
    {
        $this->hideReview();

        $this->reviewReference()->update([
            [
                'path' => 'sellerId',
                'value' => $this->prefix . '-invalid',
            ],
        ]);

        $this->patchJson($this->restoreEndpoint())
            ->assertStatus(409);

        $this->assertSame(
            'hidden',
            $this->storedReview()['status']
        );
    }

    public function test_invalid_rating_is_rejected(): void
    {
        $this->hideReview();

        $this->reviewReference()->update([
            [
                'path' => 'rating',
                'value' => 9,
            ],
        ]);

        $this->patchJson($this->restoreEndpoint())
            ->assertStatus(409);

        $this->assertCount(
            1,
            $this->auditRecords()
        );
    }

    public function test_invalid_review_status_is_rejected(): void
    {
        $this->authenticate($this->adminId);

        $this->reviewReference()->update([
            [
                'path' => 'status',
                'value' => 'unknown',
            ],
        ]);

        $this->patchJson($this->restoreEndpoint())
            ->assertStatus(422);
    }

    public function test_history_contains_hidden_and_restored(): void
    {
        $this->hideReview();

        $this->patchJson($this->restoreEndpoint())
            ->assertOk();

        $this->getJson($this->endpoint())
            ->assertOk()
            ->assertJsonPath(
                'review.status',
                'published'
            )
            ->assertJsonPath(
                'review.moderation.action',
                'restored'
            )
            ->assertJsonCount(
                2,
                'moderationHistory'
            )
            ->assertJsonPath(
                'moderationHistory.0.action',
                'restored'
            )
            ->assertJsonPath(
                'moderationHistory.1.action',
                'hidden'
            );
    }

    public function test_restored_review_can_be_hidden_again(): void
    {
        $this->hideReview();

        $this->patchJson($this->restoreEndpoint())
            ->assertOk();

        $this->hideReview();

        $this->getJson($this->endpoint())
            ->assertOk()
            ->assertJsonPath(
                'review.status',
                'hidden'
            )
            ->assertJsonCount(
                3,
                'moderationHistory'
            )
            ->assertJsonPath(
                'moderationHistory.0.action',
                'hidden'
            )
            ->assertJsonPath(
                'moderationHistory.1.action',
                'restored'
            )
            ->assertJsonPath(
                'moderationHistory.2.action',
                'hidden'
            );
    }

    public function test_restored_review_appears_in_directory(): void
    {
        $this->hideReview();

        $this->patchJson($this->restoreEndpoint())
            ->assertOk();

        $base = '/api/admin/reviews?eventId=' .
            $this->eventId;

        $this->getJson($base . '&status=published')
            ->assertOk()
            ->assertJsonCount(1, 'reviews')
            ->assertJsonPath(
                'reviews.0.id',
                $this->buyerId
            )
            ->assertJsonPath(
                'reviews.0.moderation.action',
                'restored'
            );

        $this->getJson($base . '&status=hidden')
            ->assertOk()
            ->assertJsonCount(0, 'reviews');
    }

    public function test_restore_updates_indicators(): void
    {
        $this->hideReview();

        $before = $this->getJson(
            '/api/admin/reviews'
        )
            ->assertOk()
            ->json('indicators');

        $this->patchJson($this->restoreEndpoint())
            ->assertOk();

        $after = $this->getJson(
            '/api/admin/reviews'
        )
            ->assertOk()
            ->json('indicators');

        $this->assertSame(
            $before['total'],
            $after['total']
        );

        $this->assertSame(
            $before['published'] + 1,
            $after['published']
        );

        $this->assertSame(
            $before['hidden'] - 1,
            $after['hidden']
        );

        $this->assertEquals(
            $before['averageRating'],
            $after['averageRating']
        );
    }

    public function test_restored_review_is_public_again(): void
    {
        $this->hideReview();

        $publicEndpoint = '/api/events/' .
            $this->eventId . '/reviews';

        $hiddenResponse = $this->getJson(
            $publicEndpoint
        )->assertOk();

        $hiddenResponse->assertJsonMissing([
            'comment' =>
                'Una excelente experiencia musical.',
        ]);

        $this->patchJson($this->restoreEndpoint())
            ->assertOk();

        $this->getJson($publicEndpoint)
            ->assertOk()
            ->assertJsonFragment([
                'comment' =>
                    'Una excelente experiencia musical.',
            ]);
    }

    public function test_event_activity_contains_restoration(): void
    {
        $this->hideReview();

        $this->patchJson($this->restoreEndpoint())
            ->assertOk();

        $this->getJson(
            '/api/admin/events/' .
            $this->eventId .
            '/activity?action=restored'
        )
            ->assertOk()
            ->assertJsonCount(1, 'activity')
            ->assertJsonPath(
                'activity.0.action',
                'restored'
            )
            ->assertJsonPath(
                'activity.0.resourceType',
                'reviews'
            )
            ->assertJsonPath(
                'activity.0.actorId',
                $this->adminId
            );
    }

    public function test_restore_response_disables_cache(): void
    {
        $this->hideReview();

        $response = $this->patchJson(
            $this->restoreEndpoint()
        )->assertOk();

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

    public function test_audit_logger_restricts_restoration(): void
    {
        $logger = app(AuditLogger::class);

        $resourceId =
            $this->eventId . ':' . $this->buyerId;

        $this->assertNotNull(
            $logger->prepare(
                'restored',
                'reviews',
                $resourceId,
                $this->adminId,
                'admin',
                ['status']
            )
        );

        $this->assertNull(
            $logger->prepare(
                'restored',
                'reviews',
                $resourceId,
                $this->sellerId,
                'seller',
                ['status']
            )
        );

        $this->assertNull(
            $logger->prepare(
                'restored',
                'events',
                $this->eventId,
                $this->adminId,
                'admin',
                ['status']
            )
        );

        $this->assertNull(
            $logger->prepare(
                'restored',
                'reviews',
                $resourceId,
                $this->adminId,
                'admin',
                ['comment']
            )
        );

        $this->assertNull(
            $logger->prepare(
                'restored',
                'reviews',
                'invalid-resource',
                $this->adminId,
                'admin',
                ['status']
            )
        );
    }

    public function test_failed_audit_preparation_prevents_restore(): void
    {
        $this->hideReview();

        $before = $this->storedReview();

        $auditBefore = $this->auditRecords();

        $logger = Mockery::mock(AuditLogger::class);

        $logger->shouldReceive('prepare')
            ->once()
            ->with(
                'restored',
                'reviews',
                $this->eventId . ':' . $this->buyerId,
                $this->adminId,
                'admin',
                ['status']
            )
            ->andReturn(null);

        $this->app->instance(
            AuditLogger::class,
            $logger
        );

        $this->patchJson($this->restoreEndpoint())
            ->assertStatus(500);

        $this->assertEquals(
            $before,
            $this->storedReview()
        );

        $this->assertEquals(
            $auditBefore,
            $this->auditRecords()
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
                foreach ([
                    $this->adminId,
                    $this->secondAdminId,
                ] as $actorId) {
                    $documents = $this->firestore
                        ->collection('audit_logs')
                        ->where(
                            'actorId',
                            '=',
                            $actorId
                        )
                        ->documents();

                    foreach ($documents as $document) {
                        if ($document->exists()) {
                            $document
                                ->reference()
                                ->delete();
                        }
                    }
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