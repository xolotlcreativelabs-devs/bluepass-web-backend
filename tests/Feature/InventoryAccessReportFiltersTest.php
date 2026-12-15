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

class InventoryAccessReportFiltersTest extends TestCase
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

        $this->prefix = 'inventory-access-filters-' .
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
        string $date = 'now'
    ): Timestamp {
        return new Timestamp(
            new DateTimeImmutable($date)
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
            ->with('inventory-access-filters-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(Auth::class, $auth);

        $this->withToken(
            'inventory-access-filters-token'
        );
    }

    private function eventDocument(
        string $eventId
    ) {
        return $this->firestore
            ->collection('events')
            ->document($eventId);
    }

    private function ticketTypeDocument(
        string $eventId,
        string $typeId
    ) {
        return $this->eventDocument($eventId)
            ->collection('ticketTypes')
            ->document($typeId);
    }

    private function ticketDocument(
        string $ticketId
    ) {
        return $this->firestore
            ->collection('tickets')
            ->document($ticketId);
    }

    /**
     * Crear eventos con fechas controladas.
     */
    private function createEvent(
        ?string $sellerId = null,
        array $changes = [],
        ?string $eventId = null
    ): string {
        return $this->createDocument(
            'events',
            array_merge([
                'name' => 'Evento de prueba',
                'sellerId' => $sellerId ?? $this->sellerId,
                'status' => 'published',
                'timezone' => 'America/Mexico_City',
                'date' => $this->timestamp(
                    '2025-12-04T12:00:00Z'
                ),
                'endAt' => $this->timestamp(
                    '2025-12-04T20:00:00Z'
                ),
                'createdAt' => $this->timestamp(),
                'updatedAt' => $this->timestamp(),
            ], $changes),
            $eventId
        );
    }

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
                'category' => 'general',
                'status' => 'active',
                'currency' => 'MXN',
                'price' => 10000,
                'capacity' => 100,
                'sold' => 0,
                'reserved' => 0,
                'createdAt' => $this->timestamp(),
                'updatedAt' => $this->timestamp(),
            ], $changes),
            $typeId
        );
    }

    private function createReservation(
        string $eventId,
        string $typeId,
        int $quantity,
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
                'status' => 'active',
                'unitPrice' => 10000,
                'currency' => 'MXN',
                'expiresAt' => $this->timestamp('+10 minutes'),
                'createdAt' => $this->timestamp('-1 minute'),
                'updatedAt' => $this->timestamp(),
            ], $changes)
        );
    }

    /**
     * Crear un pedido pagado con sus boletos individuales.
     */
    private function createPurchase(
        string $eventId,
        array $definitions,
        ?string $sellerId = null,
        array $orderChanges = []
    ): array {
        $orderId = $this->newId();

        $sellerId ??= $this->sellerId;

        $ticketIds = [];
        $quantities = [];

        foreach ($definitions as $definition) {
            $ticketIds[] = $this->newId();

            $typeId = $definition['ticketTypeId'];

            $quantities[$typeId] =
                ($quantities[$typeId] ?? 0) + 1;
        }

        $items = [];

        foreach ($quantities as $typeId => $quantity) {
            $items[] = [
                'ticketTypeId' => $typeId,
                'quantity' => $quantity,
                'unitPrice' => 10000,
                'currency' => 'MXN',
            ];
        }

        $quantity = count($definitions);

        $paidAt = $this->timestamp(
            '2025-12-01T12:00:00Z'
        );

        $reference = 'payment-' . $orderId;

        $order = [
            'eventId' => $eventId,
            'sellerId' => $sellerId,
            'userId' => $this->customerId,
            'status' => 'paid',
            'quantity' => $quantity,
            'items' => $items,
            'currency' => 'MXN',
            'subtotal' => $quantity * 10000,
            'fees' => 0,
            'total' => $quantity * 10000,
            'issuedTicketIds' => $ticketIds,
            'paymentReference' => $reference,
            'createdAt' => $this->timestamp(
                '2025-12-01T11:00:00Z'
            ),
            'paidAt' => $paidAt,
            'updatedAt' => $paidAt,
        ];

        if (count($items) === 1) {
            $order['ticketTypeId'] =
                $items[0]['ticketTypeId'];
        }

        $this->createDocument(
            'orders',
            array_merge($order, $orderChanges),
            $orderId
        );

        $this->createDocument(
            'paymentReferences',
            [
                'orderId' => $orderId,
                'paymentReference' => $reference,
                'createdAt' => $paidAt,
            ],
            hash('sha256', $reference)
        );

        foreach ($definitions as $index => $definition) {
            $status = $definition['status'] ?? 'valid';

            $ticket = [
                'orderId' => $orderId,
                'eventId' => $eventId,
                'ticketTypeId' => $definition['ticketTypeId'],
                'userId' => $this->customerId,
                'position' => $index + 1,
                'status' => $status,
                'issuedAt' => $paidAt,
                'usedAt' => $status === 'used'
                    ? $this->timestamp(
                        '2025-12-04T12:00:00Z'
                    )
                    : null,
                'updatedAt' => $this->timestamp(),
                'qrTokenHash' => 'PRIVATE_QR_HASH',
                'qrTokenEncrypted' => 'PRIVATE_QR_ENCRYPTED',
            ];

            $this->createDocument(
                'tickets',
                array_merge($ticket, $definition),
                $ticketIds[$index]
            );
        }

        return [
            'orderId' => $orderId,
            'ticketIds' => $ticketIds,
        ];
    }

    private function endpoint(
        string $type,
        array $params = [],
        string $role = 'seller'
    ): string {
        $endpoint = '/api/' . $role .
            '/reports/' . $type;

        if ($params !== []) {
            $endpoint .= '?' .
                http_build_query($params);
        }

        return $endpoint;
    }

    private function report(
        string $type,
        array $params = [],
        string $role = 'seller'
    ): array {
        return $this->getJson(
            $this->endpoint(
                $type,
                $params,
                $role
            )
        )->assertStatus(200)
            ->json('report');
    }

    private function assertIndicators(
        array $report,
        array $expected
    ): void {
        foreach ($expected as $path => $value) {
            $this->assertSame(
                $value,
                data_get($report, $path),
                'Indicador incorrecto: ' . $path
            );
        }
    }

    private function singleDay(): array
    {
        return [
            'from' => '2025-12-04',
            'to' => '2025-12-04',
        ];
    }

    private function assertEventIds(
        array $report,
        array $expected
    ): void {
        $this->assertEqualsCanonicalizing(
            $expected,
            array_values(
                array_unique(
                    array_column(
                        $report['records'],
                        'eventId'
                    )
                )
            )
        );
    }

    /*
     * Pruebas de filtros de inventario.
     */

    public function test_inventory_filters_owned_event(): void
    {
        $first = $this->createEvent();
        $second = $this->createEvent();

        $this->createTicketType($first, [
            'capacity' => 100,
            'sold' => 40,
        ]);

        $this->createTicketType($second, [
            'capacity' => 500,
            'sold' => 200,
        ]);

        $report = $this->report('inventory', [
            'eventId' => $first,
        ]);

        $this->assertEventIds($report, [$first]);

        $this->assertIndicators($report, [
            'summary.totalEvents' => 1,
            'summary.totalTicketTypes' => 1,
            'summary.capacity' => 100,
            'summary.sold' => 40,
            'summary.available' => 60,
            'filters.eventId' => $first,
        ]);
    }

    public function test_inventory_admin_filters_different_sellers(): void
    {
        $first = $this->createEvent();

        $second = $this->createEvent(
            $this->otherSellerId
        );

        $this->createTicketType($first, [
            'capacity' => 100,
        ]);

        $this->createTicketType($second, [
            'capacity' => 200,
        ]);

        $this->authenticate($this->adminId);

        foreach ([
            $first => 100,
            $second => 200,
        ] as $eventId => $capacity) {
            $report = $this->report(
                'inventory',
                ['eventId' => $eventId],
                'admin'
            );

            $this->assertEventIds(
                $report,
                [$eventId]
            );

            $this->assertIndicators($report, [
                'scope' => 'admin',
                'summary.capacity' => $capacity,
                'summary.totalEvents' => 1,
            ]);
        }
    }

    public function test_inventory_selects_events_inside_period(): void
    {
        $inside = $this->createEvent();

        $outside = $this->createEvent(
            changes: [
                'date' => $this->timestamp(
                    '2025-12-10T12:00:00Z'
                ),
                'endAt' => $this->timestamp(
                    '2025-12-10T20:00:00Z'
                ),
            ]
        );

        $this->createTicketType($inside, [
            'capacity' => 100,
        ]);

        $this->createTicketType($outside, [
            'capacity' => 500,
        ]);

        $report = $this->report(
            'inventory',
            $this->singleDay()
        );

        $this->assertEventIds($report, [$inside]);

        $this->assertIndicators($report, [
            'summary.totalEvents' => 1,
            'summary.capacity' => 100,
        ]);
    }

    public function test_inventory_includes_overlapping_events(): void
    {
        $event = $this->createEvent(
            changes: [
                'date' => $this->timestamp(
                    '2025-12-03T12:00:00Z'
                ),
                'endAt' => $this->timestamp(
                    '2025-12-05T20:00:00Z'
                ),
            ]
        );

        $this->createTicketType($event);

        $report = $this->report(
            'inventory',
            $this->singleDay()
        );

        $this->assertEventIds($report, [$event]);

        $this->assertIndicators($report, [
            'summary.totalEvents' => 1,
            'summary.capacity' => 100,
        ]);
    }

    public function test_inventory_respects_period_boundaries(): void
    {
        $inside = $this->createEvent(
            changes: [
                'date' => $this->timestamp(
                    '2025-12-04T06:00:00Z'
                ),
                'endAt' => $this->timestamp(
                    '2025-12-04T12:00:00Z'
                ),
            ]
        );

        $before = $this->createEvent(
            changes: [
                'date' => $this->timestamp(
                    '2025-12-03T12:00:00Z'
                ),
                'endAt' => $this->timestamp(
                    '2025-12-04T06:00:00Z'
                ),
            ]
        );

        $after = $this->createEvent(
            changes: [
                'date' => $this->timestamp(
                    '2025-12-05T06:00:00Z'
                ),
                'endAt' => $this->timestamp(
                    '2025-12-05T12:00:00Z'
                ),
            ]
        );

        foreach ([$inside, $before, $after] as $event) {
            $this->createTicketType($event);
        }

        $report = $this->report(
            'inventory',
            $this->singleDay()
        );

        $this->assertEventIds($report, [$inside]);

        $this->assertIndicators($report, [
            'summary.totalEvents' => 1,
            'summary.capacity' => 100,
        ]);
    }

    public function test_inventory_supports_only_start_date(): void
    {
        $inside = $this->createEvent();

        $before = $this->createEvent(
            changes: [
                'date' => $this->timestamp(
                    '2025-12-02T12:00:00Z'
                ),
                'endAt' => $this->timestamp(
                    '2025-12-02T20:00:00Z'
                ),
            ]
        );

        $this->createTicketType($inside);
        $this->createTicketType($before);

        $report = $this->report('inventory', [
            'from' => '2025-12-04',
        ]);

        $this->assertEventIds($report, [$inside]);
    }

    public function test_inventory_supports_only_end_date(): void
    {
        $inside = $this->createEvent();

        $after = $this->createEvent(
            changes: [
                'date' => $this->timestamp(
                    '2025-12-06T12:00:00Z'
                ),
                'endAt' => $this->timestamp(
                    '2025-12-06T20:00:00Z'
                ),
            ]
        );

        $this->createTicketType($inside);
        $this->createTicketType($after);

        $report = $this->report('inventory', [
            'to' => '2025-12-04',
        ]);

        $this->assertEventIds($report, [$inside]);
    }

    public function test_inventory_excludes_invalid_event_dates_with_period(): void
    {
        $event = $this->createEvent(
            changes: [
                'date' => null,
                'endAt' => null,
            ]
        );

        $this->createTicketType($event);

        $filtered = $this->report(
            'inventory',
            $this->singleDay()
        );

        $unfiltered = $this->report('inventory');

        $this->assertIndicators($filtered, [
            'summary.totalEvents' => 0,
            'summary.capacity' => 0,
            'count' => 0,
        ]);

        $this->assertIndicators($unfiltered, [
            'summary.totalEvents' => 1,
            'summary.capacity' => 100,
        ]);
    }

    public function test_inventory_combines_event_and_period(): void
    {
        $first = $this->createEvent();
        $second = $this->createEvent();

        $this->createTicketType($first, [
            'capacity' => 150,
        ]);

        $this->createTicketType($second, [
            'capacity' => 300,
        ]);

        $report = $this->report(
            'inventory',
            array_merge(
                $this->singleDay(),
                ['eventId' => $first]
            )
        );

        $this->assertEventIds($report, [$first]);

        $this->assertIndicators($report, [
            'summary.totalEvents' => 1,
            'summary.capacity' => 150,
        ]);
    }

    public function test_inventory_event_outside_period_returns_zero(): void
    {
        $event = $this->createEvent();

        $this->createTicketType($event);

        $report = $this->report('inventory', [
            'eventId' => $event,
            'from' => '2025-12-10',
            'to' => '2025-12-20',
        ]);

        $this->assertIndicators($report, [
            'summary.totalEvents' => 0,
            'summary.totalTicketTypes' => 0,
            'summary.capacity' => 0,
            'summary.available' => 0,
            'count' => 0,
        ]);

        $this->assertSame([], $report['records']);
    }

    public function test_inventory_period_returns_current_counters(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event, [
            'capacity' => 100,
            'sold' => 40,
            'reserved' => 10,
        ]);

        $this->createReservation(
            $event,
            $type,
            7
        );

        $this->createReservation(
            $event,
            $type,
            3,
            [
                'expiresAt' => $this->timestamp('-1 hour'),
            ]
        );

        $report = $this->report(
            'inventory',
            array_merge(
                $this->singleDay(),
                ['eventId' => $event]
            )
        );

        $this->assertIndicators($report, [
            'summary.capacity' => 100,
            'summary.sold' => 40,
            'summary.reserved' => 10,
            'summary.available' => 50,
            'summary.activeReserved' => 7,
            'summary.expiredReserved' => 3,
            'summary.availableAfterExpirationRelease' => 53,
            'summary.isConsistent' => true,
            'periodPolicy.currentInventory' => true,
            'periodPolicy.historicalInventorySnapshot' => false,
        ]);
    }

    public function test_inventory_ignores_inconsistent_event_outside_scope(): void
    {
        $first = $this->createEvent();

        $second = $this->createEvent();

        $this->createTicketType($first);

        $this->createTicketType($second, [
            'capacity' => 10,
            'sold' => 20,
        ]);

        $report = $this->report('inventory', [
            'eventId' => $first,
        ]);

        $this->assertIndicators($report, [
            'summary.capacity' => 100,
            'summary.isConsistent' => true,
        ]);
    }

    public function test_inventory_selected_inconsistent_event_returns_conflict(): void
    {
        $event = $this->createEvent();

        $this->createTicketType($event, [
            'capacity' => 10,
            'sold' => 20,
        ]);

        $this->getJson(
            $this->endpoint('inventory', [
                'eventId' => $event,
            ])
        )->assertStatus(409)
            ->assertJsonPath(
                'code',
                'INCONSISTENT_INVENTORY'
            )
            ->assertJsonMissingPath('report');
    }

    public function test_inventory_filtered_pagination_preserves_totals(): void
    {
        $event = $this->createEvent();

        foreach (['a', 'b', 'c'] as $typeId) {
            $this->createTicketType(
                $event,
                [],
                $typeId
            );
        }

        $params = array_merge(
            $this->singleDay(),
            [
                'eventId' => $event,
                'limit' => 2,
            ]
        );

        $first = $this->report(
            'inventory',
            array_merge($params, ['page' => 1])
        );

        $second = $this->report(
            'inventory',
            array_merge($params, ['page' => 2])
        );

        $this->assertSame(
            ['a', 'b'],
            array_column(
                $first['records'],
                'ticketTypeId'
            )
        );

        $this->assertSame(
            ['c'],
            array_column(
                $second['records'],
                'ticketTypeId'
            )
        );

        $this->assertSame(
            $first['summary'],
            $second['summary']
        );

        $this->assertIndicators($first, [
            'summary.capacity' => 300,
            'pagination.matched' => 3,
            'pagination.hasMore' => true,
        ]);

        $this->assertIndicators($second, [
            'summary.capacity' => 300,
            'pagination.hasMore' => false,
        ]);
    }

    /*
     * Pruebas de filtros de accesos.
     */

    public function test_access_filters_owned_event(): void
    {
        $first = $this->createEvent();
        $second = $this->createEvent();

        $firstType = $this->createTicketType($first);

        $secondType = $this->createTicketType($second);

        $this->createPurchase($first, [
            [
                'ticketTypeId' => $firstType,
                'status' => 'used',
            ],
        ]);

        $this->createPurchase($second, [
            [
                'ticketTypeId' => $secondType,
                'status' => 'used',
            ],
        ]);

        $report = $this->report('access', [
            'eventId' => $first,
        ]);

        $this->assertEventIds($report, [$first]);

        $this->assertIndicators($report, [
            'summary.totalEvents' => 1,
            'summary.totalTickets' => 1,
            'summary.usedTickets' => 1,
            'summary.usedTicketsInPeriod' => 1,
        ]);
    }

    public function test_access_admin_filters_different_sellers(): void
    {
        $first = $this->createEvent();

        $second = $this->createEvent(
            $this->otherSellerId
        );

        $firstType = $this->createTicketType($first);

        $secondType = $this->createTicketType($second);

        $this->createPurchase($first, [
            [
                'ticketTypeId' => $firstType,
                'status' => 'used',
            ],
        ]);

        $this->createPurchase(
            $second,
            [
                [
                    'ticketTypeId' => $secondType,
                    'status' => 'valid',
                ],
            ],
            $this->otherSellerId
        );

        $this->authenticate($this->adminId);

        $firstReport = $this->report(
            'access',
            ['eventId' => $first],
            'admin'
        );

        $secondReport = $this->report(
            'access',
            ['eventId' => $second],
            'admin'
        );

        $this->assertIndicators($firstReport, [
            'summary.usedTickets' => 1,
            'summary.validTickets' => 0,
        ]);

        $this->assertIndicators($secondReport, [
            'summary.usedTickets' => 0,
            'summary.validTickets' => 1,
        ]);
    }

    public function test_access_period_uses_usage_date(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createPurchase($event, [
            [
                'ticketTypeId' => $type,
                'status' => 'used',
                'usedAt' => $this->timestamp(
                    '2025-12-03T12:00:00Z'
                ),
            ],
            [
                'ticketTypeId' => $type,
                'status' => 'used',
                'usedAt' => $this->timestamp(
                    '2025-12-04T12:00:00Z'
                ),
            ],
            [
                'ticketTypeId' => $type,
                'status' => 'used',
                'usedAt' => $this->timestamp(
                    '2025-12-05T12:00:00Z'
                ),
            ],
            [
                'ticketTypeId' => $type,
                'status' => 'valid',
            ],
        ]);

        $report = $this->report(
            'access',
            $this->singleDay()
        );

        $this->assertIndicators($report, [
            'summary.totalTickets' => 4,
            'summary.usedTickets' => 3,
            'summary.usedTicketsInPeriod' => 1,
            'summary.validTickets' => 1,
            'summary.eligibleTickets' => 4,
            'summary.isConsistent' => true,
        ]);

        $this->assertEqualsWithDelta(
            75.0,
            (float) $report['summary']['accessRate'],
            0.001
        );
    }

    public function test_access_period_respects_day_boundaries(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $definitions = [];

        foreach ([
            '2025-12-04T05:59:59Z',
            '2025-12-04T06:00:00Z',
            '2025-12-05T05:59:59Z',
            '2025-12-05T06:00:00Z',
        ] as $date) {
            $definitions[] = [
                'ticketTypeId' => $type,
                'status' => 'used',
                'usedAt' => $this->timestamp($date),
            ];
        }

        $this->createPurchase(
            $event,
            $definitions
        );

        $report = $this->report(
            'access',
            $this->singleDay()
        );

        $this->assertIndicators($report, [
            'summary.usedTickets' => 4,
            'summary.usedTicketsInPeriod' => 2,
            'records.0.usedTicketsInPeriod' => 2,
            'records.0.ticketTypes.0.usedTicketsInPeriod' => 2,
        ]);
    }

    public function test_access_without_period_matches_total_usage(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createPurchase($event, [
            [
                'ticketTypeId' => $type,
                'status' => 'used',
            ],
            [
                'ticketTypeId' => $type,
                'status' => 'used',
            ],
            [
                'ticketTypeId' => $type,
                'status' => 'valid',
            ],
        ]);

        $report = $this->report('access');

        $this->assertIndicators($report, [
            'summary.usedTickets' => 2,
            'summary.usedTicketsInPeriod' => 2,
            'records.0.usedTicketsInPeriod' => 2,
            'records.0.ticketTypes.0.usedTicketsInPeriod' => 2,
        ]);
    }

    public function test_access_without_period_matches_returns_zero_period_usage(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createPurchase($event, [
            [
                'ticketTypeId' => $type,
                'status' => 'used',
            ],
        ]);

        $report = $this->report('access', [
            'eventId' => $event,
            'from' => '2025-11-01',
            'to' => '2025-11-30',
        ]);

        $this->assertIndicators($report, [
            'summary.totalTickets' => 1,
            'summary.usedTickets' => 1,
            'summary.usedTicketsInPeriod' => 0,
            'summary.totalEvents' => 1,
        ]);
    }

    public function test_access_period_does_not_filter_event_dates(): void
    {
        $event = $this->createEvent(
            changes: [
                'date' => $this->timestamp(
                    '2025-12-10T12:00:00Z'
                ),
                'endAt' => $this->timestamp(
                    '2025-12-10T20:00:00Z'
                ),
            ]
        );

        $type = $this->createTicketType($event);

        // Registro de uso simulado dentro del periodo.
        $this->createPurchase($event, [
            [
                'ticketTypeId' => $type,
                'status' => 'used',
            ],
        ]);

        $report = $this->report(
            'access',
            $this->singleDay()
        );

        $this->assertIndicators($report, [
            'summary.totalEvents' => 1,
            'summary.usedTicketsInPeriod' => 1,
        ]);
    }

    public function test_access_period_can_use_single_date_bound(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $definitions = [];

        foreach ([
            '2025-12-03T12:00:00Z',
            '2025-12-04T12:00:00Z',
            '2025-12-05T12:00:00Z',
        ] as $date) {
            $definitions[] = [
                'ticketTypeId' => $type,
                'status' => 'used',
                'usedAt' => $this->timestamp($date),
            ];
        }

        $this->createPurchase(
            $event,
            $definitions
        );

        foreach ([
            ['from' => '2025-12-04'],
            ['to' => '2025-12-04'],
        ] as $params) {
            $report = $this->report(
                'access',
                $params
            );

            $this->assertIndicators($report, [
                'summary.usedTickets' => 3,
                'summary.usedTicketsInPeriod' => 2,
            ]);
        }
    }

    public function test_access_period_excludes_invalid_usage(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createPurchase($event, [
            [
                'ticketTypeId' => $type,
                'status' => 'used',
                'usedAt' => null,
            ],
            [
                'ticketTypeId' => $type,
                'status' => 'used',
                'usedAt' => $this->timestamp(
                    '2025-12-04T12:00:00Z'
                ),
            ],
            [
                'ticketTypeId' => $type,
                'status' => 'valid',
                'usedAt' => $this->timestamp(
                    '2025-12-04T12:00:00Z'
                ),
            ],
        ]);

        $report = $this->report(
            'access',
            $this->singleDay()
        );

        $this->assertIndicators($report, [
            'summary.totalTickets' => 3,
            'summary.inconsistentTickets' => 2,
            'summary.usedTickets' => 1,
            'summary.usedTicketsInPeriod' => 1,
            'summary.isConsistent' => false,
        ]);
    }

    public function test_access_period_counts_each_ticket_category(): void
    {
        $event = $this->createEvent();

        $general = $this->createTicketType(
            $event,
            ['name' => 'General'],
            'general'
        );

        $vip = $this->createTicketType(
            $event,
            ['name' => 'VIP'],
            'vip'
        );

        $this->createPurchase($event, [
            [
                'ticketTypeId' => $general,
                'status' => 'used',
            ],
            [
                'ticketTypeId' => $general,
                'status' => 'used',
                'usedAt' => $this->timestamp(
                    '2025-12-03T12:00:00Z'
                ),
            ],
            [
                'ticketTypeId' => $vip,
                'status' => 'used',
            ],
        ]);

        $report = $this->report(
            'access',
            array_merge(
                $this->singleDay(),
                ['eventId' => $event]
            )
        );

        $this->assertIndicators($report, [
            'summary.usedTickets' => 3,
            'summary.usedTicketsInPeriod' => 2,
            'records.0.ticketTypes.0.ticketTypeId' => 'general',
            'records.0.ticketTypes.0.usedTickets' => 2,
            'records.0.ticketTypes.0.usedTicketsInPeriod' => 1,
            'records.0.ticketTypes.1.ticketTypeId' => 'vip',
            'records.0.ticketTypes.1.usedTickets' => 1,
            'records.0.ticketTypes.1.usedTicketsInPeriod' => 1,
        ]);
    }

    public function test_exceeded_category_quantity_is_inconsistent(): void
    {
        $event = $this->createEvent();

        $general = $this->createTicketType(
            $event,
            [],
            'general'
        );

        $vip = $this->createTicketType(
            $event,
            [],
            'vip'
        );

        $purchase = $this->createPurchase($event, [
            [
                'ticketTypeId' => $general,
                'status' => 'used',
            ],
            [
                'ticketTypeId' => $general,
                'status' => 'used',
            ],
            [
                'ticketTypeId' => $vip,
                'status' => 'used',
            ],
        ]);

        // Convertir indebidamente el boleto VIP en general.
        $this->ticketDocument(
            $purchase['ticketIds'][2]
        )->update([
            [
                'path' => 'ticketTypeId',
                'value' => $general,
            ],
        ]);

        $report = $this->report(
            'access',
            $this->singleDay()
        );

        $this->assertIndicators($report, [
            'summary.totalTickets' => 3,
            'summary.usedTickets' => 0,
            'summary.usedTicketsInPeriod' => 0,
            'summary.inconsistentTickets' => 3,
            'summary.isConsistent' => false,
            'records.0.ticketTypes.0.inconsistentTickets' => 3,
            'records.0.ticketTypes.1.totalTickets' => 0,
        ]);
    }

    public function test_category_quantity_validation_is_independent_of_usage_period(): void
    {
        $event = $this->createEvent();

        $general = $this->createTicketType(
            $event,
            [],
            'general'
        );

        $vip = $this->createTicketType(
            $event,
            [],
            'vip'
        );

        $purchase = $this->createPurchase($event, [
            [
                'ticketTypeId' => $general,
                'status' => 'used',
                'usedAt' => $this->timestamp(
                    '2025-12-03T12:00:00Z'
                ),
            ],
            [
                'ticketTypeId' => $vip,
                'status' => 'used',
            ],
        ]);

        $this->ticketDocument(
            $purchase['ticketIds'][1]
        )->update([
            [
                'path' => 'ticketTypeId',
                'value' => $general,
            ],
        ]);

        $report = $this->report(
            'access',
            $this->singleDay()
        );

        $this->assertIndicators($report, [
            'summary.totalTickets' => 2,
            'summary.inconsistentTickets' => 2,
            'summary.usedTickets' => 0,
            'summary.usedTicketsInPeriod' => 0,
        ]);
    }

    public function test_access_category_counts_include_valid_tickets(): void
    {
        $event = $this->createEvent();

        $general = $this->createTicketType(
            $event,
            [],
            'general'
        );

        $vip = $this->createTicketType(
            $event,
            [],
            'vip'
        );

        $purchase = $this->createPurchase($event, [
            [
                'ticketTypeId' => $general,
                'status' => 'used',
            ],
            [
                'ticketTypeId' => $vip,
                'status' => 'valid',
            ],
        ]);

        $this->ticketDocument(
            $purchase['ticketIds'][1]
        )->update([
            [
                'path' => 'ticketTypeId',
                'value' => $general,
            ],
        ]);

        $report = $this->report('access');

        $this->assertIndicators($report, [
            'summary.totalTickets' => 2,
            'summary.inconsistentTickets' => 2,
            'summary.validTickets' => 0,
            'summary.usedTickets' => 0,
            'summary.usedTicketsInPeriod' => 0,
        ]);
    }

    public function test_access_filtered_pagination_preserves_totals(): void
    {
        $eventIds = [];

        foreach (['a', 'b', 'c'] as $suffix) {
            $event = $this->createEvent(
                eventId: $this->prefix .
                    '-event-' . $suffix
            );

            $eventIds[] = $event;

            $type = $this->createTicketType($event);

            $this->createPurchase($event, [
                [
                    'ticketTypeId' => $type,
                    'status' => 'used',
                ],
            ]);
        }

        $params = array_merge(
            $this->singleDay(),
            ['limit' => 2]
        );

        $first = $this->report(
            'access',
            array_merge($params, ['page' => 1])
        );

        $second = $this->report(
            'access',
            array_merge($params, ['page' => 2])
        );

        $this->assertSame(
            array_slice($eventIds, 0, 2),
            array_column(
                $first['records'],
                'eventId'
            )
        );

        $this->assertSame(
            array_slice($eventIds, 2),
            array_column(
                $second['records'],
                'eventId'
            )
        );

        $this->assertSame(
            $first['summary'],
            $second['summary']
        );

        $this->assertIndicators($first, [
            'summary.usedTicketsInPeriod' => 3,
            'pagination.hasMore' => true,
        ]);

        $this->assertIndicators($second, [
            'summary.usedTicketsInPeriod' => 3,
            'pagination.hasMore' => false,
        ]);
    }

    /*
     * Pruebas compartidas de seguridad y validacion.
     */

    public function test_foreign_event_filters_return_not_found(): void
    {
        $event = $this->createEvent(
            $this->otherSellerId
        );

        foreach (['inventory', 'access'] as $type) {
            $this->getJson(
                $this->endpoint($type, [
                    'eventId' => $event,
                ])
            )->assertStatus(404)
                ->assertJsonPath(
                    'message',
                    'El evento no existe.'
                )
                ->assertJsonMissingPath('report');
        }
    }

    public function test_nonexistent_event_returns_not_found(): void
    {
        foreach ([
            'seller' => $this->sellerId,
            'admin' => $this->adminId,
        ] as $role => $uid) {
            $this->authenticate($uid);

            foreach (['inventory', 'access'] as $type) {
                $this->getJson(
                    $this->endpoint(
                        $type,
                        ['eventId' => $this->newId()],
                        $role
                    )
                )->assertStatus(404);
            }
        }
    }

    public function test_foreign_and_missing_events_return_same_response(): void
    {
        $event = $this->createEvent(
            $this->otherSellerId
        );

        foreach (['inventory', 'access'] as $type) {
            $foreign = $this->getJson(
                $this->endpoint($type, [
                    'eventId' => $event,
                ])
            )->assertStatus(404);

            $missing = $this->getJson(
                $this->endpoint($type, [
                    'eventId' => $this->newId(),
                ])
            )->assertStatus(404);

            $this->assertSame(
                $missing->json(),
                $foreign->json()
            );
        }
    }

    public function test_invalid_periods_are_rejected(): void
    {
        $queries = [
            'from=2025-02-30',
            'to=2025-13-01',
            'from=04-12-2025',
            'from=2025-12-05&to=2025-12-04',
            'from=',
            'to=',
            'from[]=2025-12-04',
            'to[]=2025-12-04',
        ];

        foreach (['inventory', 'access'] as $type) {
            foreach ($queries as $query) {
                $this->getJson(
                    $this->endpoint($type) .
                    '?' . $query
                )->assertStatus(422);
            }
        }
    }

    public function test_invalid_event_ids_are_rejected(): void
    {
        foreach (['inventory', 'access'] as $type) {
            foreach ([
                'eventId=',
                'eventId=invalid%2Fevent',
                'eventId[]=event-1',
                'eventId=' . str_repeat('a', 129),
            ] as $query) {
                $this->getJson(
                    $this->endpoint($type) .
                    '?' . $query
                )->assertStatus(422);
            }
        }
    }

    public function test_scope_override_and_unsupported_status_are_rejected(): void
    {
        $event = $this->createEvent();

        foreach (['inventory', 'access'] as $type) {
            foreach ([
                ['sellerId' => $this->otherSellerId],
                ['role' => 'admin'],
                ['scope' => 'admin'],
                ['status' => 'used'],
            ] as $params) {
                $this->getJson(
                    $this->endpoint(
                        $type,
                        array_merge(
                            ['eventId' => $event],
                            $params
                        )
                    )
                )->assertStatus(422);
            }
        }
    }

    public function test_filters_in_request_body_are_rejected(): void
    {
        $event = $this->createEvent();

        foreach (['inventory', 'access'] as $type) {
            $this->json(
                'GET',
                $this->endpoint($type),
                [
                    'eventId' => $event,
                    'from' => '2025-12-04',
                ]
            )->assertStatus(422);
        }
    }

    public function test_guest_cannot_use_filters(): void
    {
        $event = $this->createEvent();

        $this->withHeaders([
            'Authorization' => '',
        ]);

        foreach (['admin', 'seller'] as $role) {
            foreach (['inventory', 'access'] as $type) {
                $this->getJson(
                    $this->endpoint(
                        $type,
                        ['eventId' => $event],
                        $role
                    )
                )->assertStatus(401);
            }
        }
    }

    public function test_customer_and_staff_cannot_use_filters(): void
    {
        $event = $this->createEvent();

        foreach ([
            $this->customerId,
            $this->staffId,
        ] as $uid) {
            $this->authenticate($uid);

            foreach (['admin', 'seller'] as $role) {
                foreach (['inventory', 'access'] as $type) {
                    $this->getJson(
                        $this->endpoint(
                            $type,
                            ['eventId' => $event],
                            $role
                        )
                    )->assertStatus(403);
                }
            }
        }
    }

    public function test_suspended_seller_cannot_use_filters(): void
    {
        $seller = $this->createUser(
            'seller',
            'suspended'
        );

        $event = $this->createEvent($seller);

        $this->authenticate($seller);

        foreach (['inventory', 'access'] as $type) {
            $this->getJson(
                $this->endpoint($type, [
                    'eventId' => $event,
                ])
            )->assertStatus(403);
        }
    }

    public function test_changed_owner_prevents_filtered_access(): void
    {
        $event = $this->createEvent();

        foreach (['inventory', 'access'] as $type) {
            $this->report($type, [
                'eventId' => $event,
            ]);
        }

        $this->eventDocument($event)
            ->update([
                [
                    'path' => 'sellerId',
                    'value' => $this->otherSellerId,
                ],
            ]);

        foreach (['inventory', 'access'] as $type) {
            $this->getJson(
                $this->endpoint($type, [
                    'eventId' => $event,
                ])
            )->assertStatus(404);
        }
    }

    public function test_deleted_event_prevents_filtered_access(): void
    {
        $event = $this->createEvent();

        $this->eventDocument($event)->delete();

        foreach (['inventory', 'access'] as $type) {
            $this->getJson(
                $this->endpoint($type, [
                    'eventId' => $event,
                ])
            )->assertStatus(404);
        }
    }

    public function test_filtered_reports_disable_private_cache(): void
    {
        $event = $this->createEvent();

        foreach (['inventory', 'access'] as $type) {
            $response = $this->getJson(
                $this->endpoint($type, [
                    'eventId' => $event,
                ])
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
    }

    public function test_filtered_reports_do_not_expose_private_data(): void
    {
        $event = $this->createEvent();

        $typeId = $this->createTicketType($event, [
            'sold' => 1,
            'reserved' => 2,
        ]);

        $reservation = $this->createReservation(
            $event,
            $typeId,
            2
        );

        $purchase = $this->createPurchase($event, [
            [
                'ticketTypeId' => $typeId,
                'status' => 'used',
            ],
        ]);

        foreach (['inventory', 'access'] as $type) {
            $response = $this->getJson(
                $this->endpoint(
                    $type,
                    array_merge(
                        $this->singleDay(),
                        ['eventId' => $event]
                    )
                )
            )->assertStatus(200);

            foreach ([
                $this->customerId,
                $reservation,
                $purchase['orderId'],
                $purchase['ticketIds'][0],
                'PRIVATE_QR_HASH',
                'PRIVATE_QR_ENCRYPTED',
            ] as $privateValue) {
                $this->assertStringNotContainsString(
                    $privateValue,
                    $response->getContent()
                );
            }
        }
    }

    public function test_filtered_reports_do_not_modify_documents(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event, [
            'sold' => 1,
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

        $purchase = $this->createPurchase($event, [
            [
                'ticketTypeId' => $type,
                'status' => 'used',
            ],
        ]);

        $references = [
            $this->eventDocument($event),
            $this->ticketTypeDocument($event, $type),
            $this->eventDocument($event)
                ->collection('reservations')
                ->document($reservation),
            $this->firestore
                ->collection('orders')
                ->document($purchase['orderId']),
            $this->ticketDocument(
                $purchase['ticketIds'][0]
            ),
            $this->firestore
                ->collection('paymentReferences')
                ->document(
                    hash(
                        'sha256',
                        'payment-' . $purchase['orderId']
                    )
                ),
        ];

        $before = [];

        foreach ($references as $reference) {
            $before[] = $reference
                ->snapshot()
                ->data();
        }

        $params = array_merge(
            $this->singleDay(),
            ['eventId' => $event]
        );

        $this->report('inventory', $params);
        $this->report('access', $params);

        foreach ($references as $index => $reference) {
            $this->assertEquals(
                $before[$index],
                $reference->snapshot()->data()
            );
        }
    }

    public function test_period_usage_does_not_change_inventory(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event, [
            'capacity' => 100,
            'sold' => 2,
        ]);

        $purchase = $this->createPurchase($event, [
            ['ticketTypeId' => $type],
            ['ticketTypeId' => $type],
        ]);

        $params = array_merge(
            $this->singleDay(),
            ['eventId' => $event]
        );

        $inventoryBefore = $this->report(
            'inventory',
            $params
        );

        $accessBefore = $this->report(
            'access',
            $params
        );

        $this->assertIndicators($accessBefore, [
            'summary.usedTicketsInPeriod' => 0,
        ]);

        // Simular el uso registrado de un boleto.
        $this->ticketDocument(
            $purchase['ticketIds'][0]
        )->update([
            [
                'path' => 'status',
                'value' => 'used',
            ],
            [
                'path' => 'usedAt',
                'value' => $this->timestamp(
                    '2025-12-04T12:00:00Z'
                ),
            ],
        ]);

        $inventoryAfter = $this->report(
            'inventory',
            $params
        );

        $accessAfter = $this->report(
            'access',
            $params
        );

        $this->assertSame(
            $inventoryBefore['summary'],
            $inventoryAfter['summary']
        );

        $this->assertIndicators($inventoryAfter, [
            'summary.sold' => 2,
            'summary.available' => 98,
        ]);

        $this->assertIndicators($accessAfter, [
            'summary.validTickets' => 1,
            'summary.usedTickets' => 1,
            'summary.usedTicketsInPeriod' => 1,
        ]);
    }

    public function test_responses_describe_applied_filters(): void
    {
        $event = $this->createEvent();

        $params = array_merge(
            $this->singleDay(),
            ['eventId' => $event]
        );

        $inventory = $this->report(
            'inventory',
            $params
        );

        $access = $this->report(
            'access',
            $params
        );

        $expected = [
            'eventId' => $event,
            'from' => '2025-12-04',
            'to' => '2025-12-04',
            'timezone' => 'America/Mexico_City',
        ];

        $this->assertSame(
            $expected,
            $inventory['filters']
        );

        $this->assertSame(
            $expected,
            $access['filters']
        );

        $this->assertIndicators($inventory, [
            'periodPolicy.includesOverlappingEvents' => true,
            'periodPolicy.currentInventory' => true,
            'periodPolicy.historicalInventorySnapshot' => false,
            'inventoryPolicy.modifiesInventory' => false,
        ]);

        $this->assertIndicators($access, [
            'periodPolicy.usageDateField' => 'usedAt',
            'periodPolicy.periodCounter' => 'usedTicketsInPeriod',
            'periodPolicy.generalCountersAreLifetime' => true,
            'periodPolicy.accessRateIsLifetime' => true,
            'accessPolicy.checksRecognizedCategoryQuantities' => true,
            'accessPolicy.scannerVerified' => false,
            'accessPolicy.modifiesInventory' => false,
        ]);
    }
}