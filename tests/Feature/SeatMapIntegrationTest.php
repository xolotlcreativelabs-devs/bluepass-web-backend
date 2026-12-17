<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\FirebaseAuth;
use App\Services\SeatMapService;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tests\TestCase;

class SeatMapIntegrationTest extends TestCase
{
    private FirestoreClient $firestore;

    private SeatMapService $service;

    private string $sellerId;

    private string $otherSellerId;

    private string $eventId;

    private string $prefix;

    private array $createdUsers = [];

    protected function setUp(): void
    {
        parent::setUp();

        $host = getenv('FIRESTORE_EMULATOR_HOST');
        $project = getenv('GOOGLE_CLOUD_PROJECT');

        if (
            $host !== '127.0.0.1:8080' ||
            $project !== 'demo-bluepass-hu04' ||
            !app()->environment('testing')
        ) {
            $this->markTestSkipped(
                'Estas pruebas requieren Firestore Emulator.'
            );
        }

        $this->firestore = app(FirestoreClient::class);

        if (
            $this->firestore->collection('events')->document('environment-check')->name() !== 'projects/demo-bluepass-hu04/databases/(default)/documents/events/environment-check'
        ) {
            $this->markTestSkipped(
                'Proyecto Firestore no autorizado para pruebas.'
            );
        }

        $this->service = app(SeatMapService::class);

        $this->prefix = 'seatmap-test-' . Str::uuid();

        $this->sellerId = $this->prefix . '-seller';

        $this->otherSellerId =
            $this->prefix . '-other';

        $this->eventId = $this->prefix . '-event';

        $this->createUser($this->sellerId);

        $this->createUser($this->otherSellerId);

        $this->eventRef()->set([
            'sellerId' => $this->sellerId,
            'name' => 'Evento de prueba de croquis',
            'status' => 'draft',
        ]);

        $this->eventRef()
            ->collection('ticketTypes')
            ->document('general')
            ->set([
                'name' => 'General',
                'capacity' => 500,
                'sold' => 0,
                'reserved' => 0,
                'price' => 35000,
                'currency' => 'MXN',
                'status' => 'active',
            ]);
    }

    protected function tearDown(): void
    {
        try {
            if (
                isset($this->firestore, $this->eventId) &&
                getenv('FIRESTORE_EMULATOR_HOST')
                    === '127.0.0.1:8080' &&
                $this->firestore->collection('events')->document('environment-check')->name() === 'projects/demo-bluepass-hu04/databases/(default)/documents/events/environment-check'
            ) {
                $this->eventRef()
                    ->collection('seatMaps')
                    ->document('draft')
                    ->delete();

                $this->eventRef()
                    ->collection('ticketTypes')
                    ->document('general')
                    ->delete();

                foreach (
                    $this->firestore
                        ->collection('audit_logs')
                        ->where('eventId', '=', $this->eventId)
                        ->documents() as $audit
                ) {
                    $audit->reference()->delete();
                }

                $this->eventRef()->delete();

                foreach ($this->createdUsers as $uid) {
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

    private function eventRef()
    {
        return $this->firestore
            ->collection('events')
            ->document($this->eventId);
    }

    private function createUser(
        string $uid,
        string $role = 'seller',
        string $status = 'active'
    ): void {
        $this->firestore
            ->collection('users')
            ->document($uid)
            ->set([
                'authSubject' => $uid,
                'role' => $role,
                'status' => $status,
            ]);

        $this->createdUsers[] = $uid;
    }

    private function payload(int $revision = 0): array
    {
        return [
            'revision' => $revision,

            'document' => [
                'width' => 1200,
                'height' => 900,

                'elements' => [
                    [
                        'id' => 'stage-1',
                        'kind' => 'stage',
                        'name' => 'Escenario',
                        'x' => 300,
                        'y' => 70,
                        'width' => 600,
                        'height' => 140,
                        'rotation' => 0,
                        'color' => '#173568',
                        'ticketTypeId' => null,
                        'capacity' => 100,
                        'rows' => 5,
                        'columns' => 8,
                        'spacing' => 30,
                        'shape' => 'rectangular',
                    ],

                    [
                        'id' => 'section-1',
                        'kind' => 'numbered',
                        'name' => 'Seccion izquierda',
                        'x' => 150,
                        'y' => 280,
                        'width' => 220,
                        'height' => 110,
                        'rotation' => 0,
                        'color' => '#7864dc',
                        'ticketTypeId' => 'general',
                        'capacity' => 100,
                        'rows' => 10,
                        'columns' => 12,
                        'spacing' => 30,
                        'shape' => 'rectangular',
                    ],
                ],
            ],
        ];
    }

    private function save(
        ?array $payload = null,
        ?string $uid = null
    ): array {
        return $this->service->save(
            $this->firestore,
            $uid ?? $this->sellerId,
            $this->eventId,
            $payload ?? $this->payload()
        );
    }

    private function show(?string $uid = null): array
    {
        return $this->service->show(
            $this->firestore,
            $uid ?? $this->sellerId,
            $this->eventId
        );
    }

    private function simulateIdentity(
        string $uid,
        string $role
    ): void {
        $this->app->instance(
            FirebaseAuth::class,

            new class($uid, $role) {
                public function __construct(
                    private string $uid,
                    private string $role
                ) {
                }

                public function handle(
                    Request $request,
                    \Closure $next,
                    ...$roles
                ) {
                    $request->attributes->set(
                        'firebase_uid',
                        $this->uid
                    );

                    $request->attributes->set(
                        'firebase_role',
                        $this->role
                    );

                    return $next($request);
                }
            }
        );
    }

    public function test_event_without_draft(): void
    {
        $result = $this->show();

        $this->assertSame(200, $result['code']);

        $this->assertFalse($result['exists']);

        $this->assertNull($result['seatMap']);
    }

    public function test_draft_is_saved_in_firestore(): void
    {
        $result = $this->save();

        $this->assertSame(200, $result['code']);

        $this->assertSame(
            1,
            $result['seatMap']['revision']
        );

        $snapshot = $this->eventRef()
            ->collection('seatMaps')
            ->document('draft')
            ->snapshot();

        $this->assertTrue($snapshot->exists());

        $this->assertSame(
            'draft',
            $snapshot->data()['status']
        );
    }

    public function test_draft_preserves_complete_document(): void
    {
        $this->save();

        $result = $this->show();

        $this->assertSame(
            $this->payload()['document'],
            $result['seatMap']['document']
        );
    }

    public function test_draft_can_be_updated(): void
    {
        $this->save();

        $payload = $this->payload(1);

        $payload['document']['width'] = 1800;

        $payload['document']['elements'][0]['x'] = 450;

        $result = $this->save($payload);

        $this->assertSame(200, $result['code']);

        $this->assertSame(
            2,
            $result['seatMap']['revision']
        );

        $this->assertSame(
            1800,
            $result['seatMap']['document']['width']
        );

        $this->assertSame(
            450,
            $result['seatMap']['document']['elements'][0]['x']
        );
    }

    public function test_stale_revision_is_rejected(): void
    {
        $this->save();

        $result = $this->save();

        $this->assertSame(409, $result['code']);

        $this->assertSame(
            1,
            $result['currentRevision']
        );

        $this->assertSame(
            1,
            $this->show()['seatMap']['revision']
        );
    }

    public function test_other_seller_cannot_read_draft(): void
    {
        $this->save();

        $result = $this->show(
            $this->otherSellerId
        );

        $this->assertSame(404, $result['code']);
    }

    public function test_other_seller_cannot_save_draft(): void
    {
        $result = $this->save(
            null,
            $this->otherSellerId
        );

        $this->assertSame(404, $result['code']);

        $this->assertFalse(
            $this->show()['exists']
        );
    }

    public function test_inactive_seller_is_rejected(): void
    {
        $uid = $this->prefix . '-inactive';

        $this->createUser(
            $uid,
            'seller',
            'inactive'
        );

        $result = $this->save(null, $uid);

        $this->assertSame(403, $result['code']);
    }

    public function test_customer_is_rejected(): void
    {
        $uid = $this->prefix . '-customer';

        $this->createUser(
            $uid,
            'customer'
        );

        $this->assertSame(
            403,
            $this->show($uid)['code']
        );
    }

    public function test_staff_is_rejected(): void
    {
        $uid = $this->prefix . '-staff';

        $this->createUser(
            $uid,
            'staff'
        );

        $this->assertSame(
            403,
            $this->show($uid)['code']
        );
    }

    public function test_admin_cannot_use_seller_service(): void
    {
        $uid = $this->prefix . '-admin';

        $this->createUser(
            $uid,
            'admin'
        );

        $this->assertSame(
            403,
            $this->show($uid)['code']
        );
    }

    public function test_unknown_ticket_type_is_rejected(): void
    {
        $payload = $this->payload();

        $payload['document']['elements'][1]['ticketTypeId']
            = 'does-not-exist';

        $result = $this->save($payload);

        $this->assertSame(422, $result['code']);

        $this->assertFalse(
            $this->show()['exists']
        );
    }

    public function test_cancelled_event_cannot_be_modified(): void
    {
        $this->eventRef()->update([
            [
                'path' => 'status',
                'value' => 'cancelled',
            ],
        ]);

        $result = $this->save();

        $this->assertSame(409, $result['code']);
    }

    public function test_draft_save_is_audited(): void
    {
        $this->save();

        $audits = [];

        foreach (
            $this->firestore
                ->collection('audit_logs')
                ->where('eventId', '=', $this->eventId)
                ->documents() as $document
        ) {
            $audits[] = $document->data();
        }

        $this->assertCount(1, $audits);

        $this->assertSame(
            'seatMaps',
            $audits[0]['resourceType']
        );

        $this->assertSame(
            $this->sellerId,
            $audits[0]['actorId']
        );

        $this->assertSame(
            'success',
            $audits[0]['result']
        );

        $this->assertSame(
            1,
            $audits[0]['newRevision']
        );
    }

    public function test_draft_does_not_modify_inventory(): void
    {
        $ref = $this->eventRef()
            ->collection('ticketTypes')
            ->document('general');

        $before = $ref->snapshot()->data();

        $this->save();

        $after = $ref->snapshot()->data();

        $this->assertSame($before, $after);
    }

    public function test_http_request_without_authentication(): void
    {
        $this->getJson(
            "/api/seller/events/{$this->eventId}/seat-map"
        )->assertStatus(401);
    }

    public function test_seller_can_save_using_http_endpoint(): void
    {
        $this->simulateIdentity(
            $this->sellerId,
            'seller'
        );

        $this->putJson(
            "/api/seller/events/{$this->eventId}/seat-map",
            $this->payload()
        )
            ->assertOk()
            ->assertJsonPath('seatMap.revision', 1)
            ->assertJsonPath('exists', true);
    }

    public function test_seller_can_retrieve_using_http_endpoint(): void
    {
        $this->save();

        $this->simulateIdentity(
            $this->sellerId,
            'seller'
        );

        $this->getJson(
            "/api/seller/events/{$this->eventId}/seat-map"
        )
            ->assertOk()
            ->assertJsonPath('seatMap.revision', 1)
            ->assertJsonPath('exists', true);
    }

    public function test_http_customer_is_denied(): void
    {
        $uid = $this->prefix . '-http-customer';

        $this->createUser($uid, 'customer');

        $this->simulateIdentity($uid, 'customer');

        $this->getJson(
            "/api/seller/events/{$this->eventId}/seat-map"
        )->assertStatus(403);
    }

    public function test_http_foreign_seller_is_denied(): void
    {
        $this->simulateIdentity(
            $this->otherSellerId,
            'seller'
        );

        $this->putJson(
            "/api/seller/events/{$this->eventId}/seat-map",
            $this->payload()
        )->assertStatus(404);
    }

    public function test_http_stale_revision_returns_conflict(): void
    {
        $this->save();

        $this->simulateIdentity(
            $this->sellerId,
            'seller'
        );

        $this->putJson(
            "/api/seller/events/{$this->eventId}/seat-map",
            $this->payload()
        )
            ->assertStatus(409)
            ->assertJsonPath('currentRevision', 1);
    }
}