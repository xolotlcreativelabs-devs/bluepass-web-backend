<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\FirebaseAuth;
use App\Services\EventAccessSetupService;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class EventAccessSetupIntegrationTest extends TestCase
{
    private FirestoreClient $firestore;

    private EventAccessSetupService $service;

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
            EventAccessSetupService::class
        );

        $prefix = 'access-setup-' . Str::uuid();

        $this->sellerId = $prefix . '-seller';

        $this->otherSellerId = $prefix . '-other';

        $this->eventId = $prefix . '-event';

        $this->createUser($this->sellerId);

        $this->createUser($this->otherSellerId);

        $this->eventRef()->set([
            'name' => 'Evento de modalidad de prueba',

            'sellerId' => $this->sellerId,

            'status' => 'draft',

            'timezone' => 'America/Mexico_City',
        ]);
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

    private function setupRef()
    {
        return $this->eventRef()
            ->collection('setup')
            ->document('draft');
    }

    private function mapRef()
    {
        return $this->eventRef()
            ->collection('seatMaps')
            ->document('draft');
    }

    private function commercialRef()
    {
        return $this->eventRef()
            ->collection('accessConfigurations')
            ->document('draft');
    }

    private function createMap(
        int $revision = 1
    ): void {
        $this->mapRef()->set([
            'schemaVersion' => 1,

            'eventId' => $this->eventId,

            'sellerId' => $this->sellerId,

            'status' => 'draft',

            'revision' => $revision,

            'elementCount' => 1,

            'documentJson' => json_encode([
                'width' => 1200,

                'height' => 900,

                'elements' => [
                    [
                        'id' => 'general-zone',

                        'kind' => 'general',

                        'name' => 'General',

                        'capacity' => 500,

                        'accessCategory' => 'general',

                        'x' => 100,

                        'y' => 200,

                        'width' => 500,

                        'height' => 300,

                        'rotation' => 0,

                        'color' => '#002e89',
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
        ]);
    }

    private function createCommercial(
        string $mode = 'zones',
        int $mapRevision = 1,
        bool $inventoryGenerated = false
    ): void {
        $this->commercialRef()->set([
            'schemaVersion' => 1,

            'eventId' => $this->eventId,

            'sellerId' => $this->sellerId,

            'status' => 'draft',

            'revision' => 1,

            'mapRevision' => $mapRevision,

            'mode' => $mode,

            'currency' => 'MXN',

            'inventoryGenerated' => $inventoryGenerated,

            'capacity' => [
                'total' => 500,

                'general' => 500,

                'numbered' => 0,
            ],

            'categories' => [
                [
                    'categoryId' => 'general',

                    'category' => 'general',

                    'name' => 'General',

                    'capacity' => 500,

                    'price' => 35000,
                ],
            ],
        ]);
    }

    private function payload(
        string $mode = 'general',
        ?string $layout = null,
        ?int $mapRevision = null,
        int $revision = 0
    ): array {
        return [
            'revision' => $revision,

            'mode' => $mode,

            'layout' => $layout,

            'mapRevision' => $mapRevision,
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

    private function show(
        ?string $uid = null
    ): array {
        return $this->service->show(
            $this->firestore,
            $uid ?? $this->sellerId,
            $this->eventId
        );
    }

    private function endpoint(): string
    {
        return "/api/seller/events/{$this->eventId}/access-setup";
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
                $this->setupRef()->delete();

                $this->mapRef()->delete();

                $this->commercialRef()->delete();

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
                        ->where(
                            'eventId',
                            '=',
                            $this->eventId
                        )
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

    public function test_event_starts_without_setup(): void
    {
        $result = $this->show();

        $this->assertSame(
            200,
            $result['code']
        );

        $this->assertFalse($result['exists']);

        $this->assertNull($result['setup']);
    }

    public function test_general_mode_can_be_saved(): void
    {
        $result = $this->save();

        $this->assertSame(
            200,
            $result['code']
        );

        $this->assertSame(
            'general',
            $result['setup']['mode']
        );

        $this->assertSame(
            1,
            $result['setup']['revision']
        );
    }

    public function test_zones_mode_can_be_saved(): void
    {
        $result = $this->save(
            $this->payload('zones')
        );

        $this->assertSame(
            200,
            $result['code']
        );

        $this->assertSame(
            'zones',
            $result['setup']['mode']
        );
    }

    public function test_numbered_mode_can_be_saved(): void
    {
        $result = $this->save(
            $this->payload('numbered')
        );

        $this->assertSame(
            200,
            $result['code']
        );

        $this->assertSame(
            'numbered',
            $result['setup']['mode']
        );
    }

    public function test_mixed_mode_can_be_saved(): void
    {
        $result = $this->save(
            $this->payload('mixed')
        );

        $this->assertSame(
            200,
            $result['code']
        );

        $this->assertSame(
            'mixed',
            $result['setup']['mode']
        );
    }

    public function test_general_mode_supports_no_layout(): void
    {
        $result = $this->save(
            $this->payload(
                'general',
                'none'
            )
        );

        $this->assertSame(
            200,
            $result['code']
        );

        $this->assertSame(
            'none',
            $result['setup']['layout']
        );
    }

    public function test_general_mode_supports_informative_map(): void
    {
        $this->createMap();

        $result = $this->save(
            $this->payload(
                'general',
                'map',
                1
            )
        );

        $this->assertSame(
            200,
            $result['code']
        );

        $this->assertSame(
            'map',
            $result['setup']['layout']
        );

        $this->assertSame(
            1,
            $result['setup']['mapRevision']
        );
    }

    public function test_commercial_modes_cannot_skip_layout(): void
    {
        foreach (
            ['zones', 'numbered', 'mixed'] as $mode
        ) {
            try {
                $this->save(
                    $this->payload(
                        $mode,
                        'none'
                    )
                );

                $this->fail(
                    'Se acepto una modalidad comercial sin croquis.'
                );
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey(
                    'layout',
                    $exception->errors()
                );
            }
        }

        $this->assertFalse(
            $this->setupRef()
                ->snapshot()
                ->exists()
        );
    }

    public function test_setup_is_persisted_in_firestore(): void
    {
        $this->save(
            $this->payload(
                'general',
                'none'
            )
        );

        $snapshot = $this->setupRef()
            ->snapshot();

        $this->assertTrue(
            $snapshot->exists()
        );

        $data = $snapshot->data();

        $this->assertSame(
            $this->sellerId,
            $data['sellerId']
        );

        $this->assertSame(
            $this->eventId,
            $data['eventId']
        );

        $this->assertSame(
            'general',
            $data['mode']
        );

        $this->assertSame(
            'draft',
            $data['status']
        );
    }

    public function test_saved_setup_can_be_retrieved(): void
    {
        $saved = $this->save();

        $retrieved = $this->show();

        $this->assertSame(
            $saved['setup'],
            $retrieved['setup']
        );
    }

    public function test_setup_can_be_updated(): void
    {
        $this->save();

        $result = $this->save(
            $this->payload(
                'mixed',
                null,
                null,
                1
            )
        );

        $this->assertSame(
            200,
            $result['code']
        );

        $this->assertSame(
            'mixed',
            $result['setup']['mode']
        );

        $this->assertSame(
            2,
            $result['setup']['revision']
        );
    }

    public function test_stale_setup_revision_is_rejected(): void
    {
        $this->save();

        $result = $this->save(
            $this->payload(
                'mixed',
                null,
                null,
                0
            )
        );

        $this->assertSame(
            409,
            $result['code']
        );

        $this->assertSame(
            1,
            $this->setupRef()
                ->snapshot()
                ->data()['revision']
        );
    }

    public function test_map_layout_requires_saved_map(): void
    {
        $result = $this->save(
            $this->payload(
                'zones',
                'map',
                1
            )
        );

        $this->assertSame(
            409,
            $result['code']
        );
    }

    public function test_valid_map_layout_can_be_saved(): void
    {
        $this->createMap();

        $result = $this->save(
            $this->payload(
                'zones',
                'map',
                1
            )
        );

        $this->assertSame(
            200,
            $result['code']
        );

        $this->assertFalse(
            $result['layoutStale']
        );
    }

    public function test_stale_map_revision_is_rejected(): void
    {
        $this->createMap(2);

        $result = $this->save(
            $this->payload(
                'zones',
                'map',
                1
            )
        );

        $this->assertSame(
            409,
            $result['code']
        );
    }

    public function test_map_changes_mark_layout_as_stale(): void
    {
        $this->createMap(1);

        $this->save(
            $this->payload(
                'zones',
                'map',
                1
            )
        );

        $this->createMap(2);

        $result = $this->show();

        $this->assertTrue(
            $result['layoutStale']
        );

        $this->assertSame(
            2,
            $result['mapRevision']
        );
    }

    public function test_stale_layout_can_be_refreshed(): void
    {
        $this->createMap(1);

        $this->save(
            $this->payload(
                'zones',
                'map',
                1
            )
        );

        $this->createMap(2);

        $result = $this->save(
            $this->payload(
                'zones',
                'map',
                2,
                1
            )
        );

        $this->assertSame(
            200,
            $result['code']
        );

        $this->assertFalse(
            $result['layoutStale']
        );
    }

    public function test_foreign_map_is_rejected(): void
    {
        $this->createMap();

        $this->mapRef()->update([
            [
                'path' => 'sellerId',

                'value' => $this->otherSellerId,
            ],
        ]);

        $result = $this->save(
            $this->payload(
                'zones',
                'map',
                1
            )
        );

        $this->assertSame(
            409,
            $result['code']
        );
    }

    public function test_invalid_mode_is_rejected(): void
    {
        $this->expectException(
            ValidationException::class
        );

        $this->save(
            $this->payload('invalid')
        );
    }

    public function test_map_revision_without_map_is_rejected(): void
    {
        $this->expectException(
            ValidationException::class
        );

        $this->save(
            $this->payload(
                'general',
                'none',
                1
            )
        );
    }

    public function test_unauthorized_fields_are_rejected(): void
    {
        $payload = $this->payload();

        $payload['sellerId'] =
            $this->otherSellerId;

        $this->expectException(
            ValidationException::class
        );

        $this->save($payload);
    }

    public function test_other_seller_cannot_read_setup(): void
    {
        $this->save();

        $result = $this->show(
            $this->otherSellerId
        );

        $this->assertSame(
            404,
            $result['code']
        );
    }

    public function test_other_seller_cannot_save_setup(): void
    {
        $result = $this->save(
            null,
            $this->otherSellerId
        );

        $this->assertSame(
            404,
            $result['code']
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
            $this->show($uid)['code']
        );

        $this->assertSame(
            403,
            $this->save(null, $uid)['code']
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
            $this->show($uid)['code']
        );
    }

    public function test_admin_is_rejected(): void
    {
        $uid = $this->sellerId . '-admin';

        $this->createUser(
            $uid,
            'admin'
        );

        $this->assertSame(
            403,
            $this->show($uid)['code']
        );
    }

    public function test_published_event_cannot_be_modified(): void
    {
        $this->eventRef()->update([
            [
                'path' => 'status',

                'value' => 'published',
            ],
        ]);

        $this->assertSame(
            409,
            $this->save()['code']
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

        $this->assertSame(
            409,
            $this->save()['code']
        );
    }

    public function test_mode_change_marks_commercial_as_stale(): void
    {
        $this->createMap();

        $this->createCommercial('zones');

        $this->save(
            $this->payload(
                'zones',
                'map',
                1
            )
        );

        $result = $this->save(
            $this->payload(
                'mixed',
                'map',
                1,
                1
            )
        );

        $this->assertTrue(
            $result['commercialStale']
        );
    }

    public function test_matching_commercial_configuration_is_current(): void
    {
        $this->createMap();

        $this->createCommercial('zones');

        $result = $this->save(
            $this->payload(
                'zones',
                'map',
                1
            )
        );

        $this->assertFalse(
            $result['commercialStale']
        );
    }

    public function test_mode_change_preserves_existing_prices(): void
    {
        $this->createMap();

        $this->createCommercial('zones');

        $before = $this->commercialRef()
            ->snapshot()
            ->data();

        $this->save(
            $this->payload(
                'general',
                'none'
            )
        );

        $after = $this->commercialRef()
            ->snapshot()
            ->data();

        $this->assertEquals(
            $before,
            $after
        );
    }

    public function test_no_layout_selection_preserves_saved_map(): void
    {
        $this->createMap();

        $before = $this->mapRef()
            ->snapshot()
            ->data();

        $this->save(
            $this->payload(
                'general',
                'none'
            )
        );

        $after = $this->mapRef()
            ->snapshot()
            ->data();

        $this->assertEquals(
            $before,
            $after
        );
    }

    public function test_setup_does_not_modify_inventory(): void
    {
        $ticket = $this->eventRef()
            ->collection('ticketTypes')
            ->document('existing-general');

        $ticket->set([
            'name' => 'General',

            'capacity' => 500,

            'sold' => 25,

            'reserved' => 10,

            'price' => 35000,
        ]);

        $before = $ticket
            ->snapshot()
            ->data();

        $this->save(
            $this->payload(
                'general',
                'none'
            )
        );

        $after = $ticket
            ->snapshot()
            ->data();

        $this->assertSame(
            $before,
            $after
        );
    }

    public function test_generated_inventory_blocks_setup_changes(): void
    {
        $this->createCommercial(
            'zones',
            1,
            true
        );

        $result = $this->save();

        $this->assertSame(
            409,
            $result['code']
        );
    }

    public function test_setup_save_is_audited(): void
    {
        $this->save();

        $audits = $this->firestore
            ->collection('audit_logs')
            ->where(
                'eventId',
                '=',
                $this->eventId
            )
            ->documents();

        $matches = [];

        foreach ($audits as $audit) {
            $data = $audit->data();

            if (
                ($data['action'] ?? null)
                    === 'event_access_setup_saved'
            ) {
                $matches[] = $data;
            }
        }

        $this->assertCount(
            1,
            $matches
        );

        $this->assertSame(
            $this->sellerId,
            $matches[0]['actorId']
        );

        $this->assertSame(
            'success',
            $matches[0]['result']
        );
    }

    public function test_http_requires_authentication(): void
    {
        $this->withHeader(
            'Accept',
            'application/json'
        )->get(
            $this->endpoint()
        )->assertStatus(401);

        $this->putJson(
            $this->endpoint(),
            $this->payload()
        )->assertStatus(401);
    }

    public function test_http_seller_can_save_setup(): void
    {
        $this->simulateIdentity(
            $this->sellerId
        );

        $this->putJson(
            $this->endpoint(),

            $this->payload(
                'general',
                'none'
            )
        )
            ->assertOk()
            ->assertJsonPath(
                'setup.mode',
                'general'
            )
            ->assertJsonPath(
                'setup.layout',
                'none'
            );
    }

    public function test_http_seller_can_read_setup(): void
    {
        $this->save();

        $this->simulateIdentity(
            $this->sellerId
        );

        $this->withHeader(
            'Accept',
            'application/json'
        )->get(
            $this->endpoint()
        )
            ->assertOk()
            ->assertJsonPath(
                'setup.revision',
                1
            );
    }

    public function test_http_foreign_seller_is_rejected(): void
    {
        $this->simulateIdentity(
            $this->otherSellerId
        );

        $this->withHeader(
            'Accept',
            'application/json'
        )->get(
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

        $this->withHeader(
            'Accept',
            'application/json'
        )->get(
            $this->endpoint()
        )->assertStatus(403);
    }

    public function test_http_stale_revision_returns_conflict(): void
    {
        $this->save();

        $this->simulateIdentity(
            $this->sellerId
        );

        $this->putJson(
            $this->endpoint(),
            $this->payload()
        )->assertStatus(409);
    }

    public function test_http_rejects_invalid_mode(): void
    {
        $this->simulateIdentity(
            $this->sellerId
        );

        $this->putJson(
            $this->endpoint(),
            $this->payload('invalid')
        )->assertStatus(422);
    }

    public function test_http_rejects_unexpected_parameters(): void
    {
        $this->simulateIdentity(
            $this->sellerId
        );

        $this->withHeader(
            'Accept',
            'application/json'
        )->get(
            $this->endpoint() . '?sellerId=other'
        )->assertStatus(422);
    }

    public function test_http_setup_disables_cache(): void
    {
        $this->simulateIdentity(
            $this->sellerId
        );

        $response = $this->withHeader(
            'Accept',
            'application/json'
        )->get(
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