<?php

namespace Tests\Feature;

use App\Services\InventoryReportService;
use DateTimeImmutable;
use DomainException;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Kreait\Firebase\Auth\UserRecord;
use Kreait\Firebase\Contract\Auth;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\UnencryptedToken;
use Mockery;
use OverflowException;
use RuntimeException;
use Tests\TestCase;

class InventoryReportControllerTest extends TestCase
{
    private FirestoreClient $firestore;

    private array $documents = [];

    private string $prefix;

    private string $sellerId;

    private string $otherSellerId;

    private string $adminId;

    private string $customerId;

    private string $staffId;

    protected function setUp(): void
    {
        parent::setUp();

        // Ejecutar exclusivamente en Firestore Emulator.
        if (
            getenv('FIRESTORE_EMULATOR_HOST')
                !== '127.0.0.1:8080' ||
            getenv('GOOGLE_CLOUD_PROJECT')
                !== 'demo-bluepass-hu04'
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

        $this->prefix = 'inventory-report-test-' .
            bin2hex(random_bytes(8));

        $this->sellerId = $this->createUser('seller');

        $this->otherSellerId = $this->createUser('seller');

        $this->adminId = $this->createUser('admin');

        $this->customerId = $this->createUser('customer');

        $this->staffId = $this->createUser('staff');

        $this->authenticate($this->sellerId);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->firestore)) {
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

    private function timestamp(
        string $modifier = 'now'
    ): Timestamp {
        return new Timestamp(
            new DateTimeImmutable($modifier)
        );
    }

    private function newId(): string
    {
        return $this->prefix . '-' .
            bin2hex(random_bytes(6));
    }

    /**
     * Crear documentos independientes para cada prueba.
     */
    private function createDocument(
        $collection,
        array $data,
        ?string $id = null
    ): string {
        $id ??= $this->newId();

        if (is_string($collection)) {
            $collection = $this->firestore
                ->collection($collection);
        }

        $reference = $collection->document($id);

        $reference->create($data);

        $this->documents[] = $reference;

        return $id;
    }

    private function createUser(
        string $role,
        string $status = 'active'
    ): string {
        $id = $this->newId();

        return $this->createDocument(
            'users',
            [
                'name' => 'Usuario de prueba',
                'email' => $id . '@example.com',
                'authSubject' => $id,
                'role' => $role,
                'status' => $status,
                'createdAt' => $this->timestamp(),
                'updatedAt' => $this->timestamp(),
            ],
            $id
        );
    }

    /**
     * Simular Firebase Authentication.
     */
    private function authenticate(
        string $uid,
        bool $disabled = false,
        bool $emailVerified = true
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
            'emailVerified' => $emailVerified,
            'disabled' => $disabled,
            'createdAt' => '2026-11-12T12:00:00Z',
        ]);

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->with('inventory-report-test-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(Auth::class, $auth);

        $this->withToken(
            'inventory-report-test-token'
        );
    }

    private function endpoints(): array
    {
        return [
            '/api/admin/reports/inventory',
            '/api/seller/reports/inventory',
        ];
    }

    private function eventDocument(
        string $eventId
    ) {
        return $this->firestore
            ->collection('events')
            ->document($eventId);
    }

    private function ticketDocument(
        string $eventId,
        string $typeId
    ) {
        return $this->eventDocument($eventId)
            ->collection('ticketTypes')
            ->document($typeId);
    }

    /**
     * Crear un evento de prueba.
     */
    private function createEvent(
        ?string $sellerId = null,
        array $changes = []
    ): string {
        return $this->createDocument(
            'events',
            array_merge([
                'name' => 'Evento de prueba',
                'sellerId' => $sellerId ?? $this->sellerId,
                'status' => 'published',
                'timezone' => 'America/Mexico_City',
                'date' => $this->timestamp('+10 days'),
                'endAt' => $this->timestamp('+11 days'),
                'createdAt' => $this->timestamp(),
                'updatedAt' => $this->timestamp(),
            ], $changes)
        );
    }

    /**
     * Crear un tipo de boleto.
     */
    private function createTicketType(
        string $eventId,
        array $changes = [],
        ?string $typeId = null
    ): string {
        return $this->createDocument(
            $this->eventDocument($eventId)
                ->collection('ticketTypes'),
            array_merge([
                'name' => 'General',
                'description' => 'Boleto de prueba',
                'category' => 'general',
                'status' => 'active',
                'currency' => 'MXN',
                'price' => 10000,
                'capacity' => 100,
                'sold' => 0,
                'reserved' => 0,
                'saleStartAt' => $this->timestamp('-1 day'),
                'saleEndAt' => $this->timestamp('+5 days'),
                'createdAt' => $this->timestamp(),
                'updatedAt' => $this->timestamp(),
            ], $changes),
            $typeId
        );
    }

    /**
     * Crear una reserva tradicional.
     */
    private function createReservation(
        string $eventId,
        string $typeId,
        int $quantity = 2,
        array $changes = []
    ): string {
        return $this->createDocument(
            $this->eventDocument($eventId)
                ->collection('reservations'),
            array_merge([
                'eventId' => $eventId,
                'userId' => $this->customerId,
                'ticketTypeId' => $typeId,
                'quantity' => $quantity,
                'unitPrice' => 10000,
                'currency' => 'MXN',
                'status' => 'active',
                'createdAt' => $this->timestamp('-1 minute'),
                'updatedAt' => $this->timestamp(),
                'expiresAt' => $this->timestamp('+9 minutes'),
            ], $changes)
        );
    }

    /**
     * Crear una reserva con varios tipos de boleto.
     */
    private function createMultipleReservation(
        string $eventId,
        array $items,
        array $changes = []
    ): string {
        return $this->createDocument(
            $this->eventDocument($eventId)
                ->collection('reservations'),
            array_merge([
                'eventId' => $eventId,
                'userId' => $this->customerId,
                'items' => $items,
                'quantity' => array_sum(
                    array_column($items, 'quantity')
                ),
                'currency' => 'MXN',
                'status' => 'active',
                'createdAt' => $this->timestamp('-1 minute'),
                'updatedAt' => $this->timestamp(),
                'expiresAt' => $this->timestamp('+9 minutes'),
            ], $changes)
        );
    }

    private function report(
        string $endpoint = '/api/seller/reports/inventory'
    ): array {
        return $this->getJson($endpoint)
            ->assertStatus(200)
            ->json('report');
    }

    private function assertIndicator(
        array $report,
        string $path,
        mixed $expected
    ): void {
        $this->assertSame(
            $expected,
            data_get($report, $path),
            'Indicador incorrecto: ' . $path
        );
    }

    private function assertIndicators(
        array $report,
        array $expected
    ): void {
        foreach ($expected as $path => $value) {
            $this->assertIndicator(
                $report,
                $path,
                $value
            );
        }
    }

    private function findRecord(
        array $report,
        string $eventId,
        string $typeId
    ): array {
        foreach ($report['records'] as $record) {
            if (
                $record['eventId'] === $eventId &&
                $record['ticketTypeId'] === $typeId
            ) {
                return $record;
            }
        }

        $this->fail(
            'No se encontro el inventario esperado.'
        );
    }

    public function test_guest_cannot_access_inventory(): void
    {
        $this->withHeaders([
            'Authorization' => '',
        ]);

        foreach ($this->endpoints() as $endpoint) {
            $this->getJson($endpoint)
                ->assertStatus(401);
        }
    }

    public function test_customer_cannot_access_inventory(): void
    {
        $this->authenticate($this->customerId);

        foreach ($this->endpoints() as $endpoint) {
            $this->getJson($endpoint)
                ->assertStatus(403);
        }
    }

    public function test_staff_cannot_access_inventory(): void
    {
        $this->authenticate($this->staffId);

        foreach ($this->endpoints() as $endpoint) {
            $this->getJson($endpoint)
                ->assertStatus(403);
        }
    }

    public function test_seller_cannot_access_admin_inventory(): void
    {
        $this->getJson(
            '/api/admin/reports/inventory'
        )->assertStatus(403);
    }

    public function test_admin_cannot_access_seller_inventory(): void
    {
        $this->authenticate($this->adminId);

        $this->getJson(
            '/api/seller/reports/inventory'
        )->assertStatus(403);
    }

    public function test_suspended_seller_cannot_access(): void
    {
        $uid = $this->createUser(
            'seller',
            'suspended'
        );

        $this->authenticate($uid);

        $this->getJson(
            '/api/seller/reports/inventory'
        )->assertStatus(403);
    }

    public function test_inactive_admin_cannot_access(): void
    {
        $uid = $this->createUser(
            'admin',
            'inactive'
        );

        $this->authenticate($uid);

        $this->getJson(
            '/api/admin/reports/inventory'
        )->assertStatus(403);
    }

    public function test_disabled_firebase_user_cannot_access(): void
    {
        $this->authenticate(
            $this->sellerId,
            disabled: true
        );

        $this->getJson(
            '/api/seller/reports/inventory'
        )->assertStatus(403);
    }

    public function test_unverified_user_cannot_access(): void
    {
        $this->authenticate(
            $this->sellerId,
            emailVerified: false
        );

        $this->getJson(
            '/api/seller/reports/inventory'
        )->assertStatus(403);
    }

    public function test_admin_can_access_inventory(): void
    {
        $this->authenticate($this->adminId);

        $this->getJson(
            '/api/admin/reports/inventory'
        )->assertStatus(200)
            ->assertJsonPath('report.scope', 'admin')
            ->assertJsonPath('report.type', 'inventory');
    }

    public function test_seller_can_access_inventory(): void
    {
        $this->getJson(
            '/api/seller/reports/inventory'
        )->assertStatus(200)
            ->assertJsonPath('report.scope', 'seller')
            ->assertJsonPath('report.type', 'inventory');
    }

    public function test_inventory_has_expected_contract(): void
    {
        $event = $this->createEvent();

        $this->createTicketType($event);

        $this->getJson(
            '/api/seller/reports/inventory'
        )->assertStatus(200)
            ->assertJsonStructure([
                'message',
                'report' => [
                    'generatedAt',
                    'scope',
                    'type',
                    'summary' => [
                        'capacity',
                        'sold',
                        'reserved',
                        'available',
                        'activeReserved',
                        'expiredReserved',
                        'totalEvents',
                        'totalTicketTypes',
                        'inconsistentTicketTypes',
                        'invalidReservations',
                        'isConsistent',
                        'identifiedReserved',
                        'reservationDifference',
                        'availableAfterExpirationRelease',
                    ],
                    'records' => [
                        '*' => [
                            'eventId',
                            'eventName',
                            'sellerId',
                            'eventStatus',
                            'ticketTypeId',
                            'ticketTypeName',
                            'ticketTypeStatus',
                            'capacity',
                            'sold',
                            'reserved',
                            'available',
                            'isSoldOut',
                            'activeReserved',
                            'expiredReserved',
                            'identifiedReserved',
                            'reservationDifference',
                            'reservationDataComplete',
                            'isConsistent',
                            'availableAfterExpirationRelease',
                        ],
                    ],
                    'count',
                    'pagination' => [
                        'page',
                        'limit',
                        'matched',
                        'hasMore',
                        'nextPage',
                    ],
                    'inventoryPolicy' => [
                        'source',
                        'expiredReservationsRemainReserved',
                        'includesInactiveTicketTypes',
                        'modifiesInventory',
                        'atomicSnapshot',
                    ],
                ],
            ]);
    }

    public function test_seller_without_events_receives_zero_totals(): void
    {
        $foreign = $this->createEvent(
            $this->otherSellerId
        );

        $this->createTicketType($foreign);

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.capacity' => 0,
            'summary.sold' => 0,
            'summary.reserved' => 0,
            'summary.available' => 0,
            'summary.activeReserved' => 0,
            'summary.expiredReserved' => 0,
            'summary.totalEvents' => 0,
            'summary.totalTicketTypes' => 0,
            'summary.invalidReservations' => 0,
            'summary.isConsistent' => true,
            'count' => 0,
        ]);

        $this->assertSame([], $report['records']);
    }

    public function test_event_without_ticket_types_is_counted(): void
    {
        $this->createEvent();

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.totalEvents' => 1,
            'summary.totalTicketTypes' => 0,
            'summary.capacity' => 0,
            'summary.isConsistent' => true,
        ]);
    }

    public function test_admin_counts_multiple_sellers(): void
    {
        $this->authenticate($this->adminId);

        $endpoint = '/api/admin/reports/inventory';

        $before = $this->report($endpoint);

        $first = $this->createEvent();

        $second = $this->createEvent(
            $this->otherSellerId
        );

        $this->createTicketType($first, [
            'capacity' => 100,
            'sold' => 20,
        ]);

        $this->createTicketType($second, [
            'capacity' => 200,
            'sold' => 50,
        ]);

        $after = $this->report($endpoint);

        foreach ([
            'totalEvents' => 2,
            'totalTicketTypes' => 2,
            'capacity' => 300,
            'sold' => 70,
            'available' => 230,
        ] as $field => $expected) {
            $this->assertSame(
                $expected,
                $after['summary'][$field] -
                $before['summary'][$field]
            );
        }
    }

    public function test_seller_only_receives_owned_inventory(): void
    {
        $owned = $this->createEvent();

        $foreign = $this->createEvent(
            $this->otherSellerId
        );

        $this->createTicketType($owned, [
            'capacity' => 100,
            'sold' => 20,
        ]);

        $this->createTicketType($foreign, [
            'capacity' => 500,
            'sold' => 300,
        ]);

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.totalEvents' => 1,
            'summary.capacity' => 100,
            'summary.sold' => 20,
            'summary.available' => 80,
            'count' => 1,
            'records.0.eventId' => $owned,
            'records.0.sellerId' => $this->sellerId,
        ]);
    }

    public function test_inventory_from_multiple_owned_events_is_added(): void
    {
        $first = $this->createEvent();

        $second = $this->createEvent();

        $this->createTicketType($first, [
            'capacity' => 100,
            'sold' => 30,
        ]);

        $this->createTicketType($second, [
            'capacity' => 200,
            'sold' => 60,
        ]);

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.totalEvents' => 2,
            'summary.totalTicketTypes' => 2,
            'summary.capacity' => 300,
            'summary.sold' => 90,
            'summary.available' => 210,
        ]);
    }

    public function test_inactive_ticket_types_are_included(): void
    {
        $event = $this->createEvent();

        $this->createTicketType($event, [
            'status' => 'inactive',
            'capacity' => 100,
            'sold' => 30,
        ]);

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.totalTicketTypes' => 1,
            'summary.sold' => 30,
            'records.0.ticketTypeStatus' => 'inactive',
            'inventoryPolicy.includesInactiveTicketTypes' => true,
        ]);
    }

    public function test_draft_and_unpublished_events_are_included(): void
    {
        foreach (['draft', 'unpublished'] as $status) {
            $event = $this->createEvent(
                $this->sellerId,
                ['status' => $status]
            );

            $this->createTicketType($event);
        }

        $report = $this->report();

        $this->assertIndicator(
            $report,
            'summary.totalEvents',
            2
        );

        $this->assertEqualsCanonicalizing(
            ['draft', 'unpublished'],
            array_column(
                $report['records'],
                'eventStatus'
            )
        );
    }

    public function test_inventory_formula_is_correct(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event, [
            'capacity' => 100,
            'sold' => 40,
            'reserved' => 20,
        ]);

        $this->createReservation(
            $event,
            $type,
            10
        );

        $this->createReservation(
            $event,
            $type,
            10
        );

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.capacity' => 100,
            'summary.sold' => 40,
            'summary.reserved' => 20,
            'summary.available' => 40,
            'summary.activeReserved' => 20,
            'summary.expiredReserved' => 0,
            'summary.reservationDifference' => 0,
            'summary.isConsistent' => true,
        ]);
    }

    public function test_active_reservations_are_counted(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event, [
            'reserved' => 3,
        ]);

        $this->createReservation(
            $event,
            $type,
            3
        );

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.reserved' => 3,
            'summary.activeReserved' => 3,
            'summary.expiredReserved' => 0,
            'summary.available' => 97,
            'summary.isConsistent' => true,
        ]);
    }

    public function test_expired_reservations_remain_reserved(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event, [
            'sold' => 40,
            'reserved' => 5,
        ]);

        $this->createReservation(
            $event,
            $type,
            5,
            [
                'expiresAt' => $this->timestamp('-1 minute'),
            ]
        );

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.reserved' => 5,
            'summary.activeReserved' => 0,
            'summary.expiredReserved' => 5,
            'summary.available' => 55,
            'summary.availableAfterExpirationRelease' => 60,
            'summary.isConsistent' => true,
        ]);
    }

    public function test_active_and_expired_reservations_are_distinguished(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event, [
            'sold' => 40,
            'reserved' => 20,
        ]);

        $this->createReservation($event, $type, 10);

        $this->createReservation($event, $type, 5);

        $this->createReservation(
            $event,
            $type,
            5,
            [
                'expiresAt' => $this->timestamp('-1 hour'),
            ]
        );

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.activeReserved' => 15,
            'summary.expiredReserved' => 5,
            'summary.identifiedReserved' => 20,
            'summary.available' => 40,
            'summary.availableAfterExpirationRelease' => 45,
            'summary.isConsistent' => true,
        ]);
    }

    public function test_closed_reservations_are_not_counted(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event, [
            'sold' => 4,
        ]);

        foreach ([
            'cancelled',
            'expired',
            'confirmed',
        ] as $status) {
            $this->createReservation(
                $event,
                $type,
                2,
                ['status' => $status]
            );
        }

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.sold' => 4,
            'summary.reserved' => 0,
            'summary.activeReserved' => 0,
            'summary.expiredReserved' => 0,
            'summary.available' => 96,
            'summary.isConsistent' => true,
        ]);
    }

    public function test_multiple_reservations_count_each_type_once(): void
    {
        $event = $this->createEvent();

        $general = $this->createTicketType(
            $event,
            [
                'capacity' => 100,
                'reserved' => 3,
            ],
            'general'
        );

        $vip = $this->createTicketType(
            $event,
            [
                'capacity' => 50,
                'reserved' => 2,
            ],
            'vip'
        );

        $this->createMultipleReservation(
            $event,
            [
                [
                    'ticketTypeId' => $general,
                    'quantity' => 3,
                ],
                [
                    'ticketTypeId' => $vip,
                    'quantity' => 2,
                ],
            ]
        );

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.capacity' => 150,
            'summary.reserved' => 5,
            'summary.activeReserved' => 5,
            'summary.available' => 145,
            'summary.isConsistent' => true,
        ]);

        $generalRecord = $this->findRecord(
            $report,
            $event,
            $general
        );

        $vipRecord = $this->findRecord(
            $report,
            $event,
            $vip
        );

        $this->assertSame(
            3,
            $generalRecord['activeReserved']
        );

        $this->assertSame(
            2,
            $vipRecord['activeReserved']
        );
    }

    public function test_expired_multiple_reservations_are_counted_correctly(): void
    {
        $event = $this->createEvent();

        $first = $this->createTicketType($event, [
            'reserved' => 2,
        ]);

        $second = $this->createTicketType($event, [
            'reserved' => 3,
        ]);

        $this->createMultipleReservation(
            $event,
            [
                [
                    'ticketTypeId' => $first,
                    'quantity' => 2,
                ],
                [
                    'ticketTypeId' => $second,
                    'quantity' => 3,
                ],
            ],
            [
                'expiresAt' => $this->timestamp('-1 hour'),
            ]
        );

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.activeReserved' => 0,
            'summary.expiredReserved' => 5,
            'summary.available' => 195,
            'summary.availableAfterExpirationRelease' => 200,
            'summary.isConsistent' => true,
        ]);
    }

    public function test_single_and_multiple_reservations_can_coexist(): void
    {
        $event = $this->createEvent();

        $first = $this->createTicketType($event, [
            'reserved' => 5,
        ]);

        $second = $this->createTicketType($event, [
            'reserved' => 2,
        ]);

        $this->createReservation(
            $event,
            $first,
            3
        );

        $this->createMultipleReservation(
            $event,
            [
                [
                    'ticketTypeId' => $first,
                    'quantity' => 2,
                ],
                [
                    'ticketTypeId' => $second,
                    'quantity' => 2,
                ],
            ]
        );

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.reserved' => 7,
            'summary.activeReserved' => 7,
            'summary.available' => 193,
            'summary.reservationDifference' => 0,
            'summary.isConsistent' => true,
        ]);
    }

    public function test_sold_out_inventory_has_zero_available(): void
    {
        $event = $this->createEvent();

        $this->createTicketType($event, [
            'capacity' => 100,
            'sold' => 100,
        ]);

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.available' => 0,
            'records.0.isSoldOut' => true,
        ]);
    }

    public function test_reservations_can_exhaust_availability(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event, [
            'capacity' => 10,
            'sold' => 8,
            'reserved' => 2,
        ]);

        $this->createReservation($event, $type, 2);

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.available' => 0,
            'records.0.isSoldOut' => true,
            'summary.isConsistent' => true,
        ]);
    }

    public function test_legacy_ticket_without_reserved_field_is_supported(): void
    {
        $event = $this->createEvent();

        $this->createDocument(
            $this->eventDocument($event)
                ->collection('ticketTypes'),
            [
                'name' => 'Boleto anterior',
                'status' => 'active',
                'capacity' => 100,
                'sold' => 30,
            ]
        );

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.reserved' => 0,
            'summary.available' => 70,
            'summary.isConsistent' => true,
        ]);
    }

    public function test_inventory_difference_is_detected(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event, [
            'reserved' => 5,
        ]);

        $this->createReservation($event, $type, 3);

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.reserved' => 5,
            'summary.identifiedReserved' => 3,
            'summary.reservationDifference' => 2,
            'summary.inconsistentTicketTypes' => 1,
            'summary.isConsistent' => false,
            'summary.availableAfterExpirationRelease' => null,
            'records.0.isConsistent' => false,
        ]);
    }

    public function test_identified_reservations_above_counter_are_detected(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event, [
            'reserved' => 2,
        ]);

        $this->createReservation($event, $type, 5);

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.reservationDifference' => -3,
            'summary.isConsistent' => false,
            'summary.availableAfterExpirationRelease' => null,
        ]);
    }

    public function test_opposite_differences_do_not_hide_inconsistencies(): void
    {
        $event = $this->createEvent();

        $first = $this->createTicketType($event, [
            'reserved' => 5,
        ]);

        $second = $this->createTicketType($event, [
            'reserved' => 3,
        ]);

        $this->createReservation($event, $first, 3);

        $this->createReservation($event, $second, 5);

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.reservationDifference' => 0,
            'summary.inconsistentTicketTypes' => 2,
            'summary.isConsistent' => false,
            'summary.availableAfterExpirationRelease' => null,
        ]);
    }

    public function test_invalid_reservation_quantity_is_detected(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createReservation(
            $event,
            $type,
            2,
            ['quantity' => -1]
        );

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.invalidReservations' => 1,
            'summary.isConsistent' => false,
            'records.0.reservationDataComplete' => false,
        ]);
    }

    public function test_reservation_without_valid_expiration_is_detected(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createReservation(
            $event,
            $type,
            2,
            ['expiresAt' => null]
        );

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.invalidReservations' => 1,
            'summary.activeReserved' => 0,
            'summary.expiredReserved' => 0,
            'summary.isConsistent' => false,
        ]);
    }

    public function test_reservation_with_wrong_event_is_detected(): void
    {
        $event = $this->createEvent();

        $foreign = $this->createEvent(
            $this->otherSellerId
        );

        $type = $this->createTicketType($event);

        $this->createReservation(
            $event,
            $type,
            2,
            ['eventId' => $foreign]
        );

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.invalidReservations' => 1,
            'summary.isConsistent' => false,
            'summary.activeReserved' => 0,
        ]);
    }

    public function test_reservation_for_missing_ticket_type_is_detected(): void
    {
        $event = $this->createEvent();

        $this->createTicketType($event);

        $this->createReservation(
            $event,
            $this->newId(),
            2
        );

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.invalidReservations' => 1,
            'summary.isConsistent' => false,
        ]);
    }

    public function test_duplicate_types_in_multiple_reservation_are_rejected(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createMultipleReservation(
            $event,
            [
                [
                    'ticketTypeId' => $type,
                    'quantity' => 2,
                ],
                [
                    'ticketTypeId' => $type,
                    'quantity' => 2,
                ],
            ]
        );

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.invalidReservations' => 1,
            'summary.activeReserved' => 0,
            'summary.isConsistent' => false,
        ]);
    }

    public function test_multiple_reservation_wrong_total_is_detected(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createMultipleReservation(
            $event,
            [
                [
                    'ticketTypeId' => $type,
                    'quantity' => 2,
                ],
            ],
            ['quantity' => 5]
        );

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.invalidReservations' => 1,
            'summary.activeReserved' => 0,
            'summary.isConsistent' => false,
        ]);
    }

    public function test_invalid_multiple_reservation_is_not_partially_counted(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createMultipleReservation(
            $event,
            [
                [
                    'ticketTypeId' => $type,
                    'quantity' => 2,
                ],
                [
                    'ticketTypeId' => $this->newId(),
                    'quantity' => 3,
                ],
            ]
        );

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.invalidReservations' => 1,
            'summary.activeReserved' => 0,
            'summary.isConsistent' => false,
        ]);
    }

    public function test_invalid_inventory_counters_return_conflict(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $invalidInventories = [
            [
                'capacity' => -1,
                'sold' => 0,
                'reserved' => 0,
            ],
            [
                'capacity' => 100,
                'sold' => -1,
                'reserved' => 0,
            ],
            [
                'capacity' => 100,
                'sold' => 0,
                'reserved' => -1,
            ],
            [
                'capacity' => 100,
                'sold' => 101,
                'reserved' => 0,
            ],
            [
                'capacity' => 100,
                'sold' => 90,
                'reserved' => 11,
            ],
            [
                'capacity' => 100,
                'sold' => 0,
                'reserved' => 1.5,
            ],
            [
                'capacity' => '100',
                'sold' => 0,
                'reserved' => 0,
            ],
            [
                'capacity' => 100,
                'sold' => 0,
                'reserved' => null,
            ],
        ];

        foreach ($invalidInventories as $inventory) {
            $this->ticketDocument($event, $type)
                ->set($inventory, ['merge' => true]);

            $this->getJson(
                '/api/seller/reports/inventory'
            )->assertStatus(409)
                ->assertJsonPath(
                    'code',
                    'INCONSISTENT_INVENTORY'
                )
                ->assertJsonMissingPath('report');
        }
    }

    public function test_foreign_inconsistent_inventory_does_not_affect_seller(): void
    {
        $owned = $this->createEvent();

        $foreign = $this->createEvent(
            $this->otherSellerId
        );

        $this->createTicketType($owned);

        $this->createTicketType($foreign, [
            'capacity' => 10,
            'sold' => 500,
        ]);

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.capacity' => 100,
            'summary.available' => 100,
            'summary.isConsistent' => true,
        ]);
    }

    public function test_changed_owner_prevents_previous_seller_access(): void
    {
        $event = $this->createEvent();

        $this->createTicketType($event);

        $before = $this->report();

        $this->assertIndicator(
            $before,
            'summary.capacity',
            100
        );

        $this->eventDocument($event)
            ->update([
                [
                    'path' => 'sellerId',
                    'value' => $this->otherSellerId,
                ],
            ]);

        $after = $this->report();

        $this->assertIndicators($after, [
            'summary.capacity' => 0,
            'summary.totalEvents' => 0,
            'count' => 0,
        ]);
    }

    public function test_deleted_event_inventory_is_excluded(): void
    {
        $event = $this->createEvent();

        $this->createTicketType($event);

        $this->eventDocument($event)->delete();

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.capacity' => 0,
            'summary.totalEvents' => 0,
            'summary.totalTicketTypes' => 0,
        ]);
    }

    public function test_inventory_pagination_preserves_totals(): void
    {
        $event = $this->createEvent();

        foreach ([
            'type-a',
            'type-b',
            'type-c',
        ] as $typeId) {
            $this->createTicketType(
                $event,
                [],
                $typeId
            );
        }

        $first = $this->report(
            '/api/seller/reports/inventory?page=1&limit=2'
        );

        $second = $this->report(
            '/api/seller/reports/inventory?page=2&limit=2'
        );

        $this->assertSame(
            ['type-a', 'type-b'],
            array_column(
                $first['records'],
                'ticketTypeId'
            )
        );

        $this->assertSame(
            ['type-c'],
            array_column(
                $second['records'],
                'ticketTypeId'
            )
        );

        $this->assertIndicators($first, [
            'summary.capacity' => 300,
            'pagination.matched' => 3,
            'pagination.hasMore' => true,
            'pagination.nextPage' => 2,
        ]);

        $this->assertIndicators($second, [
            'summary.capacity' => 300,
            'pagination.hasMore' => false,
            'pagination.nextPage' => null,
        ]);
    }

    public function test_page_beyond_results_returns_empty_records(): void
    {
        $event = $this->createEvent();

        $this->createTicketType($event);

        $report = $this->report(
            '/api/seller/reports/inventory?page=10&limit=2'
        );

        $this->assertSame([], $report['records']);

        $this->assertIndicators($report, [
            'summary.capacity' => 100,
            'count' => 0,
            'pagination.hasMore' => false,
            'pagination.nextPage' => null,
        ]);
    }

    public function test_invalid_pagination_is_rejected(): void
    {
        foreach ([
            'page=0',
            'page=-1',
            'page=10001',
            'page=1.5',
            'page=abc',
            'page[]=1',
            'page=',
            'limit=0',
            'limit=51',
            'limit=-1',
            'limit=1.5',
            'limit[]=2',
            'limit=',
        ] as $query) {
            $this->getJson(
                '/api/seller/reports/inventory?' . $query
            )->assertStatus(422);
        }
    }

    public function test_seller_cannot_override_scope(): void
    {
        foreach ([
            'sellerId=' . $this->otherSellerId,
            'role=admin',
            'scope=admin',
            'unknown=value',
        ] as $query) {
            $this->getJson(
                '/api/seller/reports/inventory?' . $query
            )->assertStatus(422);
        }
    }

    public function test_request_body_with_fields_is_rejected(): void
    {
        $this->json(
            'GET',
            '/api/seller/reports/inventory',
            [
                'sellerId' => $this->otherSellerId,
            ]
        )->assertStatus(422);
    }

    public function test_empty_json_body_is_accepted(): void
    {
        foreach (['[]', '{}'] as $content) {
            $this->call(
                'GET',
                '/api/seller/reports/inventory',
                [],
                [],
                [],
                [
                    'CONTENT_TYPE' => 'application/json',
                    'HTTP_ACCEPT' => 'application/json',
                    'HTTP_AUTHORIZATION' =>
                        'Bearer inventory-report-test-token',
                ],
                $content
            )->assertStatus(200);
        }
    }

    public function test_malformed_json_body_is_rejected(): void
    {
        $this->call(
            'GET',
            '/api/seller/reports/inventory',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_AUTHORIZATION' =>
                    'Bearer inventory-report-test-token',
            ],
            '{"invalid":'
        )->assertStatus(422);
    }

    public function test_inventory_does_not_expose_private_reservation_data(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event, [
            'reserved' => 2,
        ]);

        $reservationId = $this->createReservation(
            $event,
            $type,
            2,
            [
                'privateData' => 'PRIVATE_RESERVATION_DATA',
            ]
        );

        $response = $this->getJson(
            '/api/seller/reports/inventory'
        )->assertStatus(200);

        foreach ([
            $this->customerId,
            $reservationId,
            'PRIVATE_RESERVATION_DATA',
        ] as $value) {
            $this->assertStringNotContainsString(
                $value,
                $response->getContent()
            );
        }
    }

    public function test_foreign_event_information_is_not_exposed(): void
    {
        $foreign = $this->createEvent(
            $this->otherSellerId,
            ['name' => 'PRIVATE_FOREIGN_EVENT']
        );

        $this->createTicketType($foreign, [
            'name' => 'PRIVATE_FOREIGN_TICKET',
        ]);

        $response = $this->getJson(
            '/api/seller/reports/inventory'
        )->assertStatus(200);

        foreach ([
            $foreign,
            $this->otherSellerId,
            'PRIVATE_FOREIGN_EVENT',
            'PRIVATE_FOREIGN_TICKET',
        ] as $value) {
            $this->assertStringNotContainsString(
                $value,
                $response->getContent()
            );
        }
    }

    public function test_report_disables_private_cache(): void
    {
        $response = $this->getJson(
            '/api/seller/reports/inventory'
        )->assertStatus(200);

        $cache = $response->headers->get(
            'Cache-Control'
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

    public function test_report_does_not_modify_expired_reservations(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event, [
            'reserved' => 2,
        ]);

        $reservation = $this->createReservation(
            $event,
            $type,
            2,
            [
                'expiresAt' => $this->timestamp('-1 hour'),
            ]
        );

        $ticketReference = $this->ticketDocument(
            $event,
            $type
        );

        $reservationReference =
            $this->eventDocument($event)
                ->collection('reservations')
                ->document($reservation);

        $ticketBefore = $ticketReference
            ->snapshot()
            ->data();

        $reservationBefore = $reservationReference
            ->snapshot()
            ->data();

        $this->report();

        $this->assertEquals(
            $ticketBefore,
            $ticketReference->snapshot()->data()
        );

        $this->assertEquals(
            $reservationBefore,
            $reservationReference->snapshot()->data()
        );
    }

    public function test_released_reservation_increases_availability(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event, [
            'reserved' => 2,
        ]);

        $reservation = $this->createReservation(
            $event,
            $type,
            2
        );

        $before = $this->report();

        $this->assertIndicators($before, [
            'summary.reserved' => 2,
            'summary.available' => 98,
        ]);

        // Ejecutar el endpoint real de liberacion.
        $this->authenticate($this->customerId);

        $this->deleteJson(
            '/api/events/' . $event .
            '/reservations/' . $reservation
        )->assertStatus(200)
            ->assertJsonPath('released', true);

        $this->authenticate($this->sellerId);

        $after = $this->report();

        $this->assertIndicators($after, [
            'summary.reserved' => 0,
            'summary.activeReserved' => 0,
            'summary.expiredReserved' => 0,
            'summary.available' => 100,
            'summary.isConsistent' => true,
        ]);
    }

    public function test_expired_reservation_release_restores_inventory(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event, [
            'reserved' => 3,
        ]);

        $reservation = $this->createReservation(
            $event,
            $type,
            3,
            [
                'expiresAt' => $this->timestamp('-1 hour'),
            ]
        );

        $before = $this->report();

        $this->assertIndicators($before, [
            'summary.expiredReserved' => 3,
            'summary.available' => 97,
        ]);

        $this->authenticate($this->customerId);

        $this->deleteJson(
            '/api/events/' . $event .
            '/reservations/' . $reservation
        )->assertStatus(200)
            ->assertJsonPath('released', true)
            ->assertJsonPath('status', 'expired');

        $this->authenticate($this->sellerId);

        $after = $this->report();

        $this->assertIndicators($after, [
            'summary.reserved' => 0,
            'summary.expiredReserved' => 0,
            'summary.available' => 100,
            'summary.isConsistent' => true,
        ]);
    }

    public function test_used_tickets_do_not_reduce_inventory_twice(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event, [
            'capacity' => 100,
            'sold' => 10,
        ]);

        $before = $this->report();

        $this->createDocument(
            'tickets',
            [
                'eventId' => $event,
                'ticketTypeId' => $type,
                'userId' => $this->customerId,
                'sellerId' => $this->sellerId,
                'status' => 'used',
                'issuedAt' => $this->timestamp('-1 hour'),
                'usedAt' => $this->timestamp(),
            ]
        );

        $after = $this->report();

        $this->assertSame(
            $before['summary'],
            $after['summary']
        );

        $this->assertIndicators($after, [
            'summary.sold' => 10,
            'summary.available' => 90,
        ]);
    }

    public function test_report_limit_returns_service_unavailable(): void
    {
        $service = Mockery::mock(
            InventoryReportService::class
        );

        $service->shouldReceive('generate')
            ->with(
                $this->firestore,
                $this->sellerId,
                1,
                20
            )
            ->once()
            ->andThrow(
                new OverflowException(
                    'Limite de consulta.'
                )
            );

        $this->app->instance(
            InventoryReportService::class,
            $service
        );

        $this->getJson(
            '/api/seller/reports/inventory'
        )->assertStatus(503)
            ->assertJsonMissingPath('report');
    }

    public function test_inconsistent_inventory_error_is_controlled(): void
    {
        $service = Mockery::mock(
            InventoryReportService::class
        );

        $service->shouldReceive('generate')
            ->once()
            ->andThrow(
                new DomainException(
                    'PRIVATE_INVENTORY_ERROR'
                )
            );

        $this->app->instance(
            InventoryReportService::class,
            $service
        );

        $response = $this->getJson(
            '/api/seller/reports/inventory'
        )->assertStatus(409)
            ->assertJsonPath(
                'code',
                'INCONSISTENT_INVENTORY'
            )
            ->assertJsonMissingPath('report');

        $this->assertStringNotContainsString(
            'PRIVATE_INVENTORY_ERROR',
            $response->getContent()
        );
    }

    public function test_internal_errors_are_not_exposed(): void
    {
        $service = Mockery::mock(
            InventoryReportService::class
        );

        $service->shouldReceive('generate')
            ->once()
            ->andThrow(
                new RuntimeException(
                    'PRIVATE_INTERNAL_ERROR'
                )
            );

        $this->app->instance(
            InventoryReportService::class,
            $service
        );

        $response = $this->getJson(
            '/api/seller/reports/inventory'
        )->assertStatus(500)
            ->assertJsonMissingPath('report');

        $this->assertStringNotContainsString(
            'PRIVATE_INTERNAL_ERROR',
            $response->getContent()
        );
    }
}