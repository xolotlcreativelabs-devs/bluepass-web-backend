<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\FirebaseAuth;
use App\Services\SeatMapCommercialService;
use App\Services\SeatMapService;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SeatMapCommercialIntegrationTest extends TestCase
{
    private FirestoreClient $firestore;

    private SeatMapCommercialService $service;

    private string $sellerId;

    private string $otherSellerId;

    private string $eventId;

    private array $users = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (
            getenv('FIRESTORE_EMULATOR_HOST') !== '127.0.0.1:8080' ||
            getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-bluepass-hu04' ||
            !app()->environment('testing')
        ) {
            $this->markTestSkipped(
                'Se requiere Firestore Emulator.'
            );
        }

        $this->firestore = app(FirestoreClient::class);

        if (
            $this->firestore
                ->collection('events')
                ->document('environment-check')
                ->name()
                !== 'projects/demo-bluepass-hu04/databases/(default)/documents/events/environment-check'
        ) {
            $this->markTestSkipped(
                'Proyecto de pruebas no autorizado.'
            );
        }

        $this->service = app(
            SeatMapCommercialService::class
        );

        $prefix = 'commercial-test-' . Str::uuid();

        $this->sellerId = $prefix . '-seller';

        $this->otherSellerId = $prefix . '-other';

        $this->eventId = $prefix . '-event';

        $this->createUser($this->sellerId);

        $this->createUser($this->otherSellerId);

        $this->eventRef()->set([
            'name' => 'Evento comercial de prueba',
            'sellerId' => $this->sellerId,
            'status' => 'draft',
        ]);

        $this->eventRef()
            ->collection('ticketTypes')
            ->document('existing-general')
            ->set([
                'name' => 'General existente',
                'category' => 'general',
                'price' => 35000,
                'capacity' => 500,
                'sold' => 25,
                'reserved' => 10,
                'status' => 'active',
            ]);

        $this->saveMap();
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

        $this->users[] = $uid;
    }

    private function eventRef()
    {
        return $this->firestore
            ->collection('events')
            ->document($this->eventId);
    }

    private function mapRef()
    {
        return $this->eventRef()
            ->collection('seatMaps')
            ->document('draft');
    }

    private function configurationRef()
    {
        return $this->eventRef()
            ->collection('accessConfigurations')
            ->document('draft');
    }

    private function saveMap(
        int $revision = 0,
        int $generalCapacity = 500
    ): array {
        $result = app(SeatMapService::class)->save(
            $this->firestore,
            $this->sellerId,
            $this->eventId,
            [
                'revision' => $revision,

                'document' => [
                    'width' => 1200,

                    'height' => 900,

                    'elements' => [
                        [
                            'id' => 'vip-left',
                            'kind' => 'numbered',
                            'name' => 'VIP izquierda',
                            'x' => 100,
                            'y' => 200,
                            'width' => 300,
                            'height' => 200,
                            'rotation' => 0,
                            'color' => '#7864dc',
                            'ticketTypeId' => null,
                            'accessCategory' => 'vip',
                            'capacity' => 100,
                            'rows' => 10,
                            'columns' => 10,
                            'spacing' => 30,
                            'shape' => 'rectangular',
                        ],

                        [
                            'id' => 'vip-right',
                            'kind' => 'numbered',
                            'name' => 'VIP derecha',
                            'x' => 550,
                            'y' => 200,
                            'width' => 300,
                            'height' => 200,
                            'rotation' => 0,
                            'color' => '#7864dc',
                            'ticketTypeId' => null,
                            'accessCategory' => 'vip',
                            'capacity' => 100,
                            'rows' => 10,
                            'columns' => 10,
                            'spacing' => 30,
                            'shape' => 'rectangular',
                        ],

                        [
                            'id' => 'general-zone',
                            'kind' => 'general',
                            'name' => 'Zona general',
                            'x' => 150,
                            'y' => 500,
                            'width' => 650,
                            'height' => 250,
                            'rotation' => 0,
                            'color' => '#0874c5',
                            'ticketTypeId' => null,
                            'accessCategory' => 'general',
                            'capacity' => $generalCapacity,
                            'rows' => 5,
                            'columns' => 8,
                            'spacing' => 30,
                            'shape' => 'rectangular',
                        ],
                    ],
                ],
            ]
        );

        $this->assertSame(
            200,
            $result['code']
        );

        return $result;
    }

    private function payload(
        int $revision = 0,
        int $mapRevision = 1
    ): array {
        return [
            'revision' => $revision,

            'mapRevision' => $mapRevision,

            'mode' => 'mixed',

            'prices' => [
                [
                    'categoryId' => 'vip',
                    'price' => 120000,
                    'description' => 'Acceso VIP',
                ],
                [
                    'categoryId' => 'general',
                    'price' => 35000,
                    'description' => 'Acceso general',
                ],
            ],
        ];
    }

    private function saveConfiguration(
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

    private function showConfiguration(
        ?string $uid = null
    ): array {
        return $this->service->show(
            $this->firestore,
            $uid ?? $this->sellerId,
            $this->eventId
        );
    }

    private function simulateIdentity(
        string $uid,
        string $role = 'seller'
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

    private function endpoint(): string
    {
        return "/api/seller/events/{$this->eventId}/access-configuration";
    }

    protected function tearDown(): void
    {
        try {
            if (
                isset($this->firestore, $this->eventId) &&
                getenv('FIRESTORE_EMULATOR_HOST')
                    === '127.0.0.1:8080' &&
                $this->firestore
                    ->collection('events')
                    ->document('environment-check')
                    ->name()
                    === 'projects/demo-bluepass-hu04/databases/(default)/documents/events/environment-check'
            ) {
                $this->configurationRef()->delete();

                $this->mapRef()->delete();

                foreach (
                    $this->eventRef()
                        ->collection('ticketTypes')
                        ->documents() as $ticket
                ) {
                    $ticket->reference()->delete();
                }

                foreach (
                    $this->firestore
                        ->collection('audit_logs')
                        ->where('eventId', '=', $this->eventId)
                        ->documents() as $audit
                ) {
                    $audit->reference()->delete();
                }

                $this->eventRef()->delete();

                foreach ($this->users as $uid) {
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

    public function test_event_starts_without_configuration(): void
    {
        $result = $this->showConfiguration();

        $this->assertSame(200, $result['code']);

        $this->assertFalse($result['exists']);

        $this->assertSame(1, $result['mapRevision']);

        $this->assertNull($result['configuration']);
    }

    public function test_configuration_can_be_saved(): void
    {
        $result = $this->saveConfiguration();

        $this->assertSame(200, $result['code']);

        $this->assertTrue($result['exists']);

        $this->assertSame(
            1,
            $result['configuration']['revision']
        );

        $this->assertFalse($result['stale']);
    }

    public function test_configuration_is_persisted_in_firestore(): void
    {
        $this->saveConfiguration();

        $snapshot = $this->configurationRef()
            ->snapshot();

        $this->assertTrue($snapshot->exists());

        $data = $snapshot->data();

        $this->assertSame(
            $this->sellerId,
            $data['sellerId']
        );

        $this->assertSame(
            $this->eventId,
            $data['eventId']
        );

        $this->assertSame('draft', $data['status']);
    }

    public function test_configuration_can_be_retrieved(): void
    {
        $saved = $this->saveConfiguration();

        $result = $this->showConfiguration();

        $this->assertSame(
            $saved['configuration'],
            $result['configuration']
        );
    }

    public function test_capacity_is_calculated_from_saved_map(): void
    {
        $result = $this->saveConfiguration();

        $capacity = $result['configuration']['capacity'];

        $this->assertSame(700, $capacity['total']);

        $this->assertSame(500, $capacity['general']);

        $this->assertSame(200, $capacity['numbered']);
    }

    public function test_equal_categories_are_grouped(): void
    {
        $result = $this->saveConfiguration();

        $categories = $result['configuration']['categories'];

        $this->assertCount(2, $categories);

        $this->assertSame(
            'vip',
            $categories[0]['categoryId']
        );

        $this->assertSame(
            200,
            $categories[0]['capacity']
        );

        $this->assertCount(
            2,
            $categories[0]['elementIds']
        );
    }

    public function test_prices_are_preserved_in_cents(): void
    {
        $result = $this->saveConfiguration();

        $categories = $result['configuration']['categories'];

        $this->assertSame(
            120000,
            $categories[0]['price']
        );

        $this->assertSame(
            35000,
            $categories[1]['price']
        );

        $this->assertSame(
            'MXN',
            $result['configuration']['currency']
        );
    }

    public function test_configuration_can_be_updated(): void
    {
        $this->saveConfiguration();

        $payload = $this->payload(1);

        $payload['prices'][0]['price'] = 150000;

        $result = $this->saveConfiguration($payload);

        $this->assertSame(200, $result['code']);

        $this->assertSame(
            2,
            $result['configuration']['revision']
        );

        $this->assertSame(
            150000,
            $result['configuration']['categories'][0]['price']
        );
    }

    public function test_stale_configuration_revision_is_rejected(): void
    {
        $this->saveConfiguration();

        $result = $this->saveConfiguration(
            $this->payload(0)
        );

        $this->assertSame(409, $result['code']);

        $this->assertSame(
            1,
            $this->configurationRef()
                ->snapshot()
                ->data()['revision']
        );
    }

    public function test_stale_map_revision_is_rejected(): void
    {
        $this->saveMap(1, 600);

        $result = $this->saveConfiguration(
            $this->payload(0, 1)
        );

        $this->assertSame(409, $result['code']);

        $this->assertFalse(
            $this->configurationRef()
                ->snapshot()
                ->exists()
        );
    }

    public function test_map_changes_mark_configuration_as_stale(): void
    {
        $this->saveConfiguration();

        $this->saveMap(1, 600);

        $result = $this->showConfiguration();

        $this->assertTrue($result['stale']);

        $this->assertSame(
            2,
            $result['mapRevision']
        );

        $this->assertSame(
            1,
            $result['configuration']['mapRevision']
        );
    }

    public function test_stale_configuration_can_be_refreshed(): void
    {
        $this->saveConfiguration();

        $this->saveMap(1, 600);

        $result = $this->saveConfiguration(
            $this->payload(1, 2)
        );

        $this->assertSame(200, $result['code']);

        $this->assertFalse($result['stale']);

        $this->assertSame(
            800,
            $result['configuration']['capacity']['total']
        );

        $this->assertSame(
            2,
            $result['configuration']['revision']
        );
    }

    public function test_configuration_requires_saved_map(): void
    {
        $this->mapRef()->delete();

        $result = $this->saveConfiguration();

        $this->assertSame(409, $result['code']);
    }

    public function test_other_seller_cannot_read_configuration(): void
    {
        $this->saveConfiguration();

        $result = $this->showConfiguration(
            $this->otherSellerId
        );

        $this->assertSame(404, $result['code']);
    }

    public function test_other_seller_cannot_save_configuration(): void
    {
        $result = $this->saveConfiguration(
            null,
            $this->otherSellerId
        );

        $this->assertSame(404, $result['code']);

        $this->assertFalse(
            $this->configurationRef()
                ->snapshot()
                ->exists()
        );
    }

    public function test_inactive_seller_is_rejected(): void
    {
        $uid = $this->sellerId . '-inactive';

        $this->createUser(
            $uid,
            'seller',
            'inactive'
        );

        $this->assertSame(
            403,
            $this->showConfiguration($uid)['code']
        );

        $this->assertSame(
            403,
            $this->saveConfiguration(null, $uid)['code']
        );
    }

    public function test_customer_is_rejected(): void
    {
        $uid = $this->sellerId . '-customer';

        $this->createUser(
            $uid,
            'customer'
        );

        $this->assertSame(
            403,
            $this->showConfiguration($uid)['code']
        );
    }

    public function test_published_event_cannot_be_configured(): void
    {
        $this->eventRef()->update([
            [
                'path' => 'status',
                'value' => 'published',
            ],
        ]);

        $result = $this->saveConfiguration();

        $this->assertSame(409, $result['code']);
    }

    public function test_cancelled_event_cannot_be_configured(): void
    {
        $this->eventRef()->update([
            [
                'path' => 'status',
                'value' => 'cancelled',
            ],
        ]);

        $result = $this->saveConfiguration();

        $this->assertSame(409, $result['code']);
    }

    public function test_configuration_does_not_modify_inventory(): void
    {
        $ticketRef = $this->eventRef()
            ->collection('ticketTypes')
            ->document('existing-general');

        $before = $ticketRef
            ->snapshot()
            ->data();

        $this->saveConfiguration();

        $after = $ticketRef
            ->snapshot()
            ->data();

        $this->assertSame($before, $after);
    }

    public function test_configuration_does_not_generate_ticket_types(): void
    {
        $result = $this->saveConfiguration();

        $tickets = iterator_to_array(
            $this->eventRef()
                ->collection('ticketTypes')
                ->documents()
        );

        $this->assertCount(1, $tickets);

        $this->assertFalse(
            $result['configuration']['inventoryGenerated']
        );
    }

    public function test_configuration_does_not_modify_saved_map(): void
    {
        $before = $this->mapRef()
            ->snapshot()
            ->data();

        $this->saveConfiguration();

        $after = $this->mapRef()
            ->snapshot()
            ->data();

        $this->assertEquals($before, $after);
    }

    public function test_configuration_save_is_audited(): void
    {
        $this->saveConfiguration();

        $audits = $this->firestore
            ->collection('audit_logs')
            ->where('eventId', '=', $this->eventId)
            ->documents();

        $matches = [];

        foreach ($audits as $audit) {
            $data = $audit->data();

            if (
                ($data['action'] ?? null)
                    === 'seat_map_commercial_saved'
            ) {
                $matches[] = $data;
            }
        }

        $this->assertCount(1, $matches);

        $this->assertSame(
            $this->sellerId,
            $matches[0]['actorId']
        );

        $this->assertSame(
            'success',
            $matches[0]['result']
        );

        $this->assertSame(
            1,
            $matches[0]['newRevision']
        );
    }

    public function test_invalid_price_does_not_create_configuration(): void
    {
        $payload = $this->payload();

        $payload['prices'][0]['price'] = -100;

        try {
            $this->saveConfiguration($payload);

            $this->fail(
                'La configuracion invalida fue aceptada.'
            );
        } catch (ValidationException $exception) {
            $this->assertNotEmpty(
                $exception->errors()
            );
        }

        $this->assertFalse(
            $this->configurationRef()
                ->snapshot()
                ->exists()
        );
    }

    public function test_http_requires_authentication(): void
    {
        $this->withHeader('Accept', 'application/json')->get(
            $this->endpoint()
        )->assertStatus(401);

        $this->putJson(
            $this->endpoint(),
            $this->payload()
        )->assertStatus(401);
    }

    public function test_http_seller_can_save_configuration(): void
    {
        $this->simulateIdentity(
            $this->sellerId
        );

        $this->putJson(
            $this->endpoint(),
            $this->payload()
        )
            ->assertOk()
            ->assertJsonPath(
                'configuration.capacity.total',
                700
            )
            ->assertJsonPath(
                'configuration.inventoryGenerated',
                false
            );
    }

    public function test_http_seller_can_read_configuration(): void
    {
        $this->saveConfiguration();

        $this->simulateIdentity(
            $this->sellerId
        );

        $this->withHeader('Accept', 'application/json')->get(
            $this->endpoint()
        )
            ->assertOk()
            ->assertJsonPath(
                'configuration.revision',
                1
            )
            ->assertJsonPath(
                'stale',
                false
            );
    }

    public function test_http_foreign_seller_is_rejected(): void
    {
        $this->simulateIdentity(
            $this->otherSellerId
        );

        $this->withHeader('Accept', 'application/json')->get(
            $this->endpoint()
        )->assertStatus(404);

        $this->putJson(
            $this->endpoint(),
            $this->payload()
        )->assertStatus(404);
    }

    public function test_http_customer_is_rejected(): void
    {
        $this->simulateIdentity(
            $this->sellerId,
            'customer'
        );

        $this->withHeader('Accept', 'application/json')->get(
            $this->endpoint()
        )->assertStatus(403);
    }

    public function test_http_stale_revision_returns_conflict(): void
    {
        $this->saveConfiguration();

        $this->simulateIdentity(
            $this->sellerId
        );

        $this->putJson(
            $this->endpoint(),
            $this->payload(0)
        )->assertStatus(409);
    }

    public function test_http_rejects_client_capacity(): void
    {
        $this->simulateIdentity(
            $this->sellerId
        );

        $payload = $this->payload();

        $payload['prices'][0]['capacity'] = 99999;

        $this->putJson(
            $this->endpoint(),
            $payload
        )->assertStatus(422);
    }

    public function test_http_rejects_unexpected_parameters(): void
    {
        $this->simulateIdentity(
            $this->sellerId
        );

        $this->withHeader('Accept', 'application/json')->get(
            $this->endpoint() . '?sellerId=other'
        )->assertStatus(422);
    }

    public function test_http_configuration_disables_cache(): void
    {
        $this->simulateIdentity(
            $this->sellerId
        );

        $response = $this->withHeader('Accept', 'application/json')->get(
            $this->endpoint()
        )->assertOk();

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get(
                'Cache-Control',
                ''
            )
        );
    }
}