<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\FirebaseAuth;
use App\Services\SeatMapTemplateService;
use App\Services\SeatMapService;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SeatMapTemplateIntegrationTest extends TestCase
{
    private FirestoreClient $firestore;

    private SeatMapTemplateService $service;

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

        $this->service = app(SeatMapTemplateService::class);

        $prefix = 'template-test-' . Str::uuid();

        $this->sellerId = $prefix . '-seller';

        $this->otherSellerId = $prefix . '-other';

        $this->eventId = $prefix . '-event';

        $this->createUser($this->sellerId);

        $this->createUser($this->otherSellerId);

        $this->eventRef()->set([
            'name' => 'Evento de prueba',
            'sellerId' => $this->sellerId,
            'status' => 'draft',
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

    private function templateCollection(string $uid)
    {
        return $this->firestore
            ->collection('users')
            ->document($uid)
            ->collection('seatMapTemplates');
    }

    private function payload(int $revision = 0): array
    {
        return [
            'name' => 'Auditorio principal',

            'description' => 'Distribucion reutilizable',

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
                        'y' => 250,
                        'width' => 250,
                        'height' => 150,
                        'rotation' => 0,
                        'color' => '#7864dc',
                        'ticketTypeId' => 'old-ticket',
                        'accessCategory' => 'vip',
                        'capacity' => 100,
                        'rows' => 10,
                        'columns' => 10,
                        'spacing' => 30,
                        'shape' => 'rectangular',
                    ],
                    [
                        'id' => 'general',
                        'kind' => 'general',
                        'name' => 'Zona general',
                        'x' => 450,
                        'y' => 300,
                        'width' => 500,
                        'height' => 300,
                        'rotation' => 0,
                        'color' => '#0874c5',
                        'ticketTypeId' => null,
                        'accessCategory' => 'general',
                        'capacity' => 500,
                        'rows' => 5,
                        'columns' => 8,
                        'spacing' => 30,
                        'shape' => 'rectangular',
                    ],
                ],
            ],
        ];
    }

    private function createTemplate(
        ?array $input = null,
        ?string $uid = null
    ): array {
        return $this->service->save(
            $this->firestore,
            $uid ?? $this->sellerId,
            $input ?? $this->payload()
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
                $this->eventRef()
                    ->collection('seatMaps')
                    ->document('draft')
                    ->delete();

                $this->eventRef()->delete();

                foreach ($this->users as $uid) {
                    foreach (
                        $this->templateCollection($uid)
                            ->documents() as $snapshot
                    ) {
                        $snapshot->reference()->delete();
                    }

                    foreach (
                        $this->firestore
                            ->collection('audit_logs')
                            ->where('actorId', '=', $uid)
                            ->documents() as $audit
                    ) {
                        $audit->reference()->delete();
                    }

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

    public function test_template_library_starts_empty(): void
    {
        $result = $this->service->index(
            $this->firestore,
            $this->sellerId
        );

        $this->assertSame(200, $result['code']);

        $this->assertSame([], $result['templates']);
    }

    public function test_template_can_be_created(): void
    {
        $result = $this->createTemplate();

        $this->assertSame(201, $result['code']);

        $this->assertSame(
            1,
            $result['template']['revision']
        );
    }

    public function test_template_is_saved_in_firestore(): void
    {
        $result = $this->createTemplate();

        $id = $result['template']['id'];

        $snapshot = $this
            ->templateCollection($this->sellerId)
            ->document($id)
            ->snapshot();

        $this->assertTrue($snapshot->exists());

        $this->assertSame(
            $this->sellerId,
            $snapshot->data()['sellerId']
        );
    }

    public function test_template_capacity_is_calculated(): void
    {
        $result = $this->createTemplate();

        $this->assertSame(
            600,
            $result['template']['capacity']['total']
        );

        $this->assertSame(
            500,
            $result['template']['capacity']['general']
        );

        $this->assertSame(
            100,
            $result['template']['capacity']['numbered']
        );
    }

    public function test_template_preserves_categories(): void
    {
        $result = $this->createTemplate();

        $this->assertSame(
            'vip',
            $result['template']['document']['elements'][0]['accessCategory']
        );

        $this->assertSame(
            'general',
            $result['template']['document']['elements'][1]['accessCategory']
        );
    }

    public function test_template_removes_old_ticket_references(): void
    {
        $result = $this->createTemplate();

        foreach (
            $result['template']['document']['elements'] as $element
        ) {
            $this->assertNull($element['ticketTypeId']);
        }
    }

    public function test_template_can_be_retrieved(): void
    {
        $created = $this->createTemplate();

        $result = $this->service->show(
            $this->firestore,
            $this->sellerId,
            $created['template']['id']
        );

        $this->assertSame(200, $result['code']);

        $this->assertSame(
            'Auditorio principal',
            $result['template']['name']
        );
    }

    public function test_template_can_be_updated(): void
    {
        $created = $this->createTemplate();

        $payload = $this->payload(1);

        $payload['name'] = 'Auditorio actualizado';

        $result = $this->service->save(
            $this->firestore,
            $this->sellerId,
            $payload,
            $created['template']['id']
        );

        $this->assertSame(200, $result['code']);

        $this->assertSame(
            2,
            $result['template']['revision']
        );

        $this->assertSame(
            'Auditorio actualizado',
            $result['template']['name']
        );
    }

    public function test_stale_template_revision_is_rejected(): void
    {
        $created = $this->createTemplate();

        $result = $this->service->save(
            $this->firestore,
            $this->sellerId,
            $this->payload(0),
            $created['template']['id']
        );

        $this->assertSame(409, $result['code']);
    }

    public function test_other_seller_cannot_read_template(): void
    {
        $created = $this->createTemplate();

        $result = $this->service->show(
            $this->firestore,
            $this->otherSellerId,
            $created['template']['id']
        );

        $this->assertSame(404, $result['code']);
    }

    public function test_other_seller_cannot_update_template(): void
    {
        $created = $this->createTemplate();

        $result = $this->service->save(
            $this->firestore,
            $this->otherSellerId,
            $this->payload(1),
            $created['template']['id']
        );

        $this->assertSame(404, $result['code']);
    }

    public function test_library_only_contains_owned_templates(): void
    {
        $this->createTemplate();

        $this->createTemplate(
            $this->payload(),
            $this->otherSellerId
        );

        $result = $this->service->index(
            $this->firestore,
            $this->sellerId
        );

        $this->assertCount(1, $result['templates']);
    }

    public function test_template_can_be_duplicated(): void
    {
        $created = $this->createTemplate();

        $result = $this->service->duplicate(
            $this->firestore,
            $this->sellerId,
            $created['template']['id'],
            [
                'name' => 'Copia del auditorio',
            ]
        );

        $this->assertSame(201, $result['code']);

        $this->assertNotSame(
            $created['template']['id'],
            $result['template']['id']
        );

        $this->assertSame(
            $created['template']['document'],
            $result['template']['document']
        );
    }

    public function test_template_can_be_deleted(): void
    {
        $created = $this->createTemplate();

        $id = $created['template']['id'];

        $result = $this->service->delete(
            $this->firestore,
            $this->sellerId,
            $id,
            [
                'revision' => 1,
            ]
        );

        $this->assertSame(200, $result['code']);

        $this->assertFalse(
            $this->templateCollection($this->sellerId)
                ->document($id)
                ->snapshot()
                ->exists()
        );
    }

    public function test_other_seller_cannot_delete_template(): void
    {
        $created = $this->createTemplate();

        $result = $this->service->delete(
            $this->firestore,
            $this->otherSellerId,
            $created['template']['id'],
            [
                'revision' => 1,
            ]
        );

        $this->assertSame(404, $result['code']);
    }

    public function test_stale_template_deletion_is_rejected(): void
    {
        $created = $this->createTemplate();

        $result = $this->service->delete(
            $this->firestore,
            $this->sellerId,
            $created['template']['id'],
            [
                'revision' => 2,
            ]
        );

        $this->assertSame(409, $result['code']);
    }

    public function test_invalid_category_is_rejected(): void
    {
        $payload = $this->payload();

        $payload['document']['elements'][0]['accessCategory']
            = 'invalid-category';

        $this->expectException(
            ValidationException::class
        );

        $this->createTemplate($payload);
    }

    public function test_inactive_seller_is_rejected(): void
    {
        $uid = $this->sellerId . '-inactive';

        $this->createUser(
            $uid,
            'seller',
            'inactive'
        );

        $result = $this->createTemplate(
            $this->payload(),
            $uid
        );

        $this->assertSame(403, $result['code']);
    }

    public function test_customer_is_rejected(): void
    {
        $uid = $this->sellerId . '-customer';

        $this->createUser($uid, 'customer');

        $result = $this->service->index(
            $this->firestore,
            $uid
        );

        $this->assertSame(403, $result['code']);
    }

    public function test_template_can_be_applied_to_event(): void
    {
        $created = $this->createTemplate();

        $result = $this->service->apply(
            $this->firestore,
            $this->sellerId,
            $this->eventId,
            [
                'templateId' => $created['template']['id'],
                'templateRevision' => 1,
                'revision' => 0,
            ]
        );

        $this->assertSame(200, $result['code']);

        $this->assertSame(
            $created['template']['document'],
            $result['seatMap']['document']
        );
    }

    public function test_event_copy_is_independent(): void
    {
        $created = $this->createTemplate();

        $id = $created['template']['id'];

        $applied = $this->service->apply(
            $this->firestore,
            $this->sellerId,
            $this->eventId,
            [
                'templateId' => $id,
                'templateRevision' => 1,
                'revision' => 0,
            ]
        );

        $this->assertSame(200, $applied['code']);

        $payload = $this->payload(1);

        $payload['document']['elements'][1]['capacity']
            = 800;

        $updated = $this->service->save(
            $this->firestore,
            $this->sellerId,
            $payload,
            $id
        );

        $this->assertSame(200, $updated['code']);

        $event = app(SeatMapService::class)->show(
            $this->firestore,
            $this->sellerId,
            $this->eventId
        );

        $this->assertSame(
            500,
            $event['seatMap']['document']['elements'][1]['capacity']
        );
    }

    public function test_foreign_template_cannot_be_applied(): void
    {
        $created = $this->createTemplate();

        $result = $this->service->apply(
            $this->firestore,
            $this->otherSellerId,
            $this->eventId,
            [
                'templateId' => $created['template']['id'],
                'templateRevision' => 1,
                'revision' => 0,
            ]
        );

        $this->assertSame(404, $result['code']);
    }

    public function test_stale_source_template_is_rejected(): void
    {
        $created = $this->createTemplate();

        $result = $this->service->apply(
            $this->firestore,
            $this->sellerId,
            $this->eventId,
            [
                'templateId' => $created['template']['id'],
                'templateRevision' => 2,
                'revision' => 0,
            ]
        );

        $this->assertSame(409, $result['code']);
    }

    public function test_http_requires_authentication(): void
    {
        $this->getJson(
            '/api/seller/seat-map-templates'
        )->assertStatus(401);
    }

    public function test_http_can_create_template(): void
    {
        $this->simulateIdentity($this->sellerId);

        $this->postJson(
            '/api/seller/seat-map-templates',
            $this->payload()
        )
            ->assertStatus(201)
            ->assertJsonPath(
                'template.capacity.total',
                600
            );
    }

    public function test_http_can_list_templates(): void
    {
        $this->createTemplate();

        $this->simulateIdentity($this->sellerId);

        $this->getJson(
            '/api/seller/seat-map-templates'
        )
            ->assertOk()
            ->assertJsonCount(1, 'templates');
    }

    public function test_http_customer_cannot_use_library(): void
    {
        $this->simulateIdentity(
            $this->sellerId,
            'customer'
        );

        $this->getJson(
            '/api/seller/seat-map-templates'
        )->assertStatus(403);
    }

    public function test_http_can_apply_template(): void
    {
        $created = $this->createTemplate();

        $this->simulateIdentity($this->sellerId);

        $this->postJson(
            "/api/seller/events/{$this->eventId}/seat-map/from-template",
            [
                'templateId' => $created['template']['id'],
                'templateRevision' => 1,
                'revision' => 0,
            ]
        )
            ->assertOk()
            ->assertJsonPath('seatMap.revision', 1);
    }
}