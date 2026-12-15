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

class DashboardReportFiltersTest extends TestCase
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

        // Ejecutar exclusivamente en el emulador.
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

        $this->prefix = 'dashboard-filters-' .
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

    private function createDocument(
        string $collection,
        array $data,
        ?string $id = null
    ): string {
        $id ??= $this->newId();

        $reference = $this->firestore
            ->collection($collection)
            ->document($id);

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
            ->with('dashboard-filters-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(Auth::class, $auth);

        $this->withToken(
            'dashboard-filters-token'
        );
    }

    /**
     * Crear eventos con fechas controladas.
     */
    private function createEvent(
        ?string $sellerId = null,
        array $changes = []
    ): string {
        return $this->createDocument(
            'events',
            array_merge([
                'name' => 'Evento de prueba',
                'sellerId' => $sellerId
                    ?? $this->sellerId,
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
            ], $changes)
        );
    }

    private function createOrder(
        string $eventId,
        array $changes = [],
        ?string $sellerId = null,
        ?string $orderId = null
    ): string {
        return $this->createDocument(
            'orders',
            array_merge([
                'eventId' => $eventId,
                'sellerId' => $sellerId
                    ?? $this->sellerId,
                'userId' => $this->customerId,
                'status' => 'pending',
                'channel' => 'web',
                'currency' => 'MXN',
                'quantity' => 2,
                'subtotal' => 20000,
                'fees' => 1000,
                'total' => 21000,
                'createdAt' => $this->timestamp(
                    '2025-12-04T12:00:00Z'
                ),
                'expiresAt' => $this->timestamp(
                    '+10 minutes'
                ),
                'updatedAt' => $this->timestamp(),
            ], $changes),
            $orderId
        );
    }

    /**
     * Crear un pedido pagado y su referencia interna.
     */
    private function createPaidOrder(
        string $eventId,
        array $changes = [],
        bool $registerReference = true,
        ?string $sellerId = null
    ): string {
        $orderId = $this->newId();

        $reference = 'payment-' . $orderId;

        $paidAt = $this->timestamp(
            '2025-12-04T13:00:00Z'
        );

        $order = array_merge([
            'status' => 'paid',
            'paidAt' => $paidAt,
            'paymentReference' => $reference,
        ], $changes);

        $this->createOrder(
            $eventId,
            $order,
            $sellerId,
            $orderId
        );

        if ($registerReference) {
            $this->createDocument(
                'paymentReferences',
                [
                    'orderId' => $orderId,
                    'paymentReference' => $reference,
                    'createdAt' => $order['paidAt'],
                ],
                hash('sha256', $reference)
            );
        }

        return $orderId;
    }

    /**
     * Crear solicitudes de soporte.
     */
    private function createIncident(
        ?string $orderId = null,
        array $changes = []
    ): string {
        return $this->createDocument(
            'support_requests',
            array_merge([
                'userId' => $this->customerId,
                'orderId' => $orderId,
                'category' => 'tickets',
                'description' => 'PRIVATE_SUPPORT_DESCRIPTION',
                'status' => 'pending',
                'createdAt' => $this->timestamp(
                    '2025-12-04T14:00:00Z'
                ),
                'updatedAt' => $this->timestamp(),
            ], $changes)
        );
    }

    private function endpoint(
        array $params = [],
        string $role = 'seller'
    ): string {
        $endpoint = '/api/' . $role . '/dashboard';

        if ($params !== []) {
            $endpoint .= '?' .
                http_build_query($params);
        }

        return $endpoint;
    }

    private function dashboard(
        array $params = [],
        string $role = 'seller'
    ): array {
        return $this->getJson(
            $this->endpoint($params, $role)
        )->assertStatus(200)
            ->json('dashboard');
    }

    private function salesReport(
        string $type,
        array $params = [],
        string $role = 'seller'
    ): array {
        $endpoint = '/api/' . $role .
            '/reports/' . $type;

        if ($params !== []) {
            $endpoint .= '?' .
                http_build_query($params);
        }

        return $this->getJson($endpoint)
            ->assertStatus(200)
            ->json('report');
    }

    private function assertIndicators(
        array $dashboard,
        array $expected
    ): void {
        foreach ($expected as $path => $value) {
            $this->assertSame(
                $value,
                data_get($dashboard, $path),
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

    private function eventPeriod(
        string $eventId
    ): array {
        return array_merge(
            $this->singleDay(),
            ['eventId' => $eventId]
        );
    }

    /*
     * Filtros de eventos.
     */

    public function test_seller_filters_owned_event(): void
    {
        $first = $this->createEvent();

        $second = $this->createEvent();

        $this->createPaidOrder($first);

        $this->createPaidOrder($second);

        $dashboard = $this->dashboard([
            'eventId' => $first,
        ]);

        $this->assertIndicators($dashboard, [
            'scope' => 'seller',
            'sellerId' => $this->sellerId,
            'events.total' => 1,
            'events.byStatus.published' => 1,
            'sales.totalOrders' => 1,
            'sales.confirmedOrders' => 1,
            'sales.total' => 21000,
            'filters.eventId' => $first,
        ]);

        $this->assertArrayNotHasKey(
            'incidents',
            $dashboard
        );
    }

    public function test_admin_filters_different_sellers(): void
    {
        $first = $this->createEvent();

        $second = $this->createEvent(
            $this->otherSellerId
        );

        $this->createPaidOrder($first);

        $this->createPaidOrder(
            $second,
            [
                'subtotal' => 40000,
                'fees' => 2000,
                'total' => 42000,
            ],
            sellerId: $this->otherSellerId
        );

        $this->authenticate($this->adminId);

        foreach ([
            $first => 21000,
            $second => 42000,
        ] as $eventId => $total) {
            $dashboard = $this->dashboard(
                ['eventId' => $eventId],
                'admin'
            );

            $this->assertIndicators($dashboard, [
                'scope' => 'admin',
                'events.total' => 1,
                'sales.totalOrders' => 1,
                'sales.confirmedOrders' => 1,
                'sales.total' => $total,
            ]);
        }
    }

    public function test_events_are_filtered_by_period(): void
    {
        $this->createEvent();

        $this->createEvent(
            changes: [
                'date' => $this->timestamp(
                    '2025-12-10T12:00:00Z'
                ),
                'endAt' => $this->timestamp(
                    '2025-12-10T20:00:00Z'
                ),
            ]
        );

        $dashboard = $this->dashboard(
            $this->singleDay()
        );

        $this->assertIndicators($dashboard, [
            'events.total' => 1,
            'events.byStatus.published' => 1,
        ]);
    }

    public function test_overlapping_events_are_included(): void
    {
        $this->createEvent(
            changes: [
                'date' => $this->timestamp(
                    '2025-12-03T12:00:00Z'
                ),
                'endAt' => $this->timestamp(
                    '2025-12-05T20:00:00Z'
                ),
            ]
        );

        $dashboard = $this->dashboard(
            $this->singleDay()
        );

        $this->assertIndicators($dashboard, [
            'events.total' => 1,
            'events.byStatus.published' => 1,
        ]);
    }

    public function test_event_period_respects_boundaries(): void
    {
        $this->createEvent(
            changes: [
                'date' => $this->timestamp(
                    '2025-12-04T06:00:00Z'
                ),
                'endAt' => $this->timestamp(
                    '2025-12-04T12:00:00Z'
                ),
            ]
        );

        $this->createEvent(
            changes: [
                'date' => $this->timestamp(
                    '2025-12-03T12:00:00Z'
                ),
                'endAt' => $this->timestamp(
                    '2025-12-04T06:00:00Z'
                ),
            ]
        );

        $this->createEvent(
            changes: [
                'date' => $this->timestamp(
                    '2025-12-05T06:00:00Z'
                ),
                'endAt' => $this->timestamp(
                    '2025-12-05T12:00:00Z'
                ),
            ]
        );

        $dashboard = $this->dashboard(
            $this->singleDay()
        );

        $this->assertIndicators($dashboard, [
            'events.total' => 1,
        ]);
    }

    public function test_invalid_event_dates_are_excluded_with_period(): void
    {
        $this->createEvent(
            changes: [
                'date' => null,
                'endAt' => null,
            ]
        );

        $filtered = $this->dashboard(
            $this->singleDay()
        );

        $unfiltered = $this->dashboard();

        $this->assertIndicators($filtered, [
            'events.total' => 0,
        ]);

        $this->assertIndicators($unfiltered, [
            'events.total' => 1,
            'events.publishedByPeriod.unknown' => 1,
        ]);
    }

    public function test_event_and_period_can_be_combined(): void
    {
        $first = $this->createEvent();

        $second = $this->createEvent();

        $this->createPaidOrder($first);

        $this->createPaidOrder($second);

        $dashboard = $this->dashboard(
            $this->eventPeriod($first)
        );

        $this->assertIndicators($dashboard, [
            'events.total' => 1,
            'sales.totalOrders' => 1,
            'sales.confirmedOrders' => 1,
            'sales.total' => 21000,
        ]);
    }

    public function test_single_date_bounds_are_supported(): void
    {
        foreach ([
            '2025-12-03',
            '2025-12-04',
            '2025-12-05',
        ] as $date) {
            $this->createEvent(
                changes: [
                    'date' => $this->timestamp(
                        $date . 'T12:00:00Z'
                    ),
                    'endAt' => $this->timestamp(
                        $date . 'T20:00:00Z'
                    ),
                ]
            );
        }

        foreach ([
            ['from' => '2025-12-04'],
            ['to' => '2025-12-04'],
        ] as $params) {
            $dashboard = $this->dashboard($params);

            $this->assertIndicators($dashboard, [
                'events.total' => 2,
            ]);
        }
    }

    /*
     * Filtros de pedidos y ventas.
     */

    public function test_order_indicators_use_creation_date(): void
    {
        $event = $this->createEvent();

        $this->createOrder($event);

        $this->createOrder($event, [
            'createdAt' => $this->timestamp(
                '2025-12-03T12:00:00Z'
            ),
        ]);

        $this->createOrder($event, [
            'createdAt' => $this->timestamp(
                '2025-12-05T12:00:00Z'
            ),
        ]);

        $dashboard = $this->dashboard(
            $this->eventPeriod($event)
        );

        $this->assertIndicators($dashboard, [
            'sales.totalOrders' => 1,
            'sales.ordersByStatus.pending' => 1,
            'sales.confirmedOrders' => 0,
            'sales.total' => 0,
        ]);
    }

    public function test_payment_indicators_use_payment_date(): void
    {
        $event = $this->createEvent();

        $this->createPaidOrder($event, [
            'createdAt' => $this->timestamp(
                '2025-12-03T12:00:00Z'
            ),
            'paidAt' => $this->timestamp(
                '2025-12-04T12:00:00Z'
            ),
        ]);

        $dashboard = $this->dashboard(
            $this->eventPeriod($event)
        );

        $this->assertIndicators($dashboard, [
            'sales.totalOrders' => 0,
            'sales.confirmedCreatedOrders' => 0,
            'sales.confirmedOrders' => 1,
            'sales.confirmedTicketQuantity' => 2,
            'sales.total' => 21000,
        ]);
    }

    public function test_order_created_in_period_but_paid_later(): void
    {
        $event = $this->createEvent();

        $this->createPaidOrder($event, [
            'paidAt' => $this->timestamp(
                '2025-12-05T12:00:00Z'
            ),
        ]);

        $dashboard = $this->dashboard(
            $this->eventPeriod($event)
        );

        $this->assertIndicators($dashboard, [
            'sales.totalOrders' => 1,
            'sales.ordersByStatus.paid' => 1,
            'sales.confirmedCreatedOrders' => 1,
            'sales.confirmedOrders' => 0,
            'sales.total' => 0,
        ]);
    }

    public function test_event_dates_do_not_restrict_sales(): void
    {
        $event = $this->createEvent(
            changes: [
                'date' => $this->timestamp(
                    '2026-01-10T12:00:00Z'
                ),
                'endAt' => $this->timestamp(
                    '2026-01-10T20:00:00Z'
                ),
            ]
        );

        $this->createPaidOrder($event);

        $dashboard = $this->dashboard(
            $this->eventPeriod($event)
        );

        $this->assertIndicators($dashboard, [
            'events.total' => 0,
            'sales.totalOrders' => 1,
            'sales.confirmedOrders' => 1,
            'sales.total' => 21000,
            'periodPolicy.eventPeriodRestrictsSales' => false,
        ]);
    }

    public function test_inconsistent_payments_do_not_generate_revenue(): void
    {
        $event = $this->createEvent();

        $this->createPaidOrder($event);

        $this->createPaidOrder(
            $event,
            registerReference: false
        );

        $dashboard = $this->dashboard(
            $this->eventPeriod($event)
        );

        $this->assertIndicators($dashboard, [
            'sales.totalOrders' => 2,
            'sales.ordersByStatus.paid' => 2,
            'sales.confirmedCreatedOrders' => 1,
            'sales.confirmedOrders' => 1,
            'sales.inconsistentPaidOrders' => 1,
            'sales.inconsistentPayments' => 1,
            'sales.total' => 21000,
        ]);
    }

    public function test_payment_without_date_is_excluded_from_period(): void
    {
        $event = $this->createEvent();

        $this->createPaidOrder(
            $event,
            ['paidAt' => null]
        );

        $filtered = $this->dashboard(
            $this->eventPeriod($event)
        );

        $unfiltered = $this->dashboard([
            'eventId' => $event,
        ]);

        $this->assertIndicators($filtered, [
            'sales.totalOrders' => 1,
            'sales.inconsistentPaidOrders' => 1,
            'sales.inconsistentPayments' => 0,
            'sales.confirmedOrders' => 0,
            'sales.total' => 0,
        ]);

        $this->assertIndicators($unfiltered, [
            'sales.inconsistentPaidOrders' => 1,
            'sales.inconsistentPayments' => 1,
        ]);
    }

    public function test_foreign_orders_linked_to_owned_event_are_excluded(): void
    {
        $event = $this->createEvent();

        $this->createPaidOrder($event);

        $this->createPaidOrder(
            $event,
            sellerId: $this->otherSellerId
        );

        $dashboard = $this->dashboard(
            $this->eventPeriod($event)
        );

        $this->assertIndicators($dashboard, [
            'sales.totalOrders' => 1,
            'sales.confirmedOrders' => 1,
            'sales.total' => 21000,
        ]);
    }

    public function test_period_without_sales_returns_zero(): void
    {
        $event = $this->createEvent();

        $this->createPaidOrder($event);

        $dashboard = $this->dashboard([
            'eventId' => $event,
            'from' => '2025-11-01',
            'to' => '2025-11-30',
        ]);

        $this->assertIndicators($dashboard, [
            'events.total' => 0,
            'sales.totalOrders' => 0,
            'sales.confirmedOrders' => 0,
            'sales.confirmedTicketQuantity' => 0,
            'sales.total' => 0,
        ]);
    }

    public function test_filtered_dashboard_matches_sales_reports(): void
    {
        $event = $this->createEvent();

        // Pedido creado antes del periodo y pagado dentro.
        $this->createPaidOrder($event, [
            'createdAt' => $this->timestamp(
                '2025-12-03T12:00:00Z'
            ),
        ]);

        // Pedido creado dentro y pagado despues.
        $this->createPaidOrder($event, [
            'paidAt' => $this->timestamp(
                '2025-12-05T12:00:00Z'
            ),
        ]);

        $this->createPaidOrder($event);

        $this->createPaidOrder(
            $event,
            registerReference: false
        );

        $this->createOrder($event);

        $params = $this->eventPeriod($event);

        foreach ([
            'seller' => $this->sellerId,
            'admin' => $this->adminId,
        ] as $role => $uid) {
            $this->authenticate($uid);

            $dashboard = $this->dashboard(
                $params,
                $role
            );

            $orders = $this->salesReport(
                'orders',
                $params,
                $role
            )['summary'];

            $payments = $this->salesReport(
                'payments',
                $params,
                $role
            )['summary'];

            $this->assertIndicators($dashboard, [
                'sales.totalOrders' =>
                    $orders['total'],
                'sales.ordersByStatus' =>
                    $orders['byStatus'],
                'sales.confirmedCreatedOrders' =>
                    $orders['confirmedOrders'],
                'sales.confirmedOrders' =>
                    $payments['confirmedOrders'],
                'sales.confirmedTicketQuantity' =>
                    $payments['confirmedTicketQuantity'],
                'sales.subtotal' =>
                    $payments['subtotal'],
                'sales.fees' =>
                    $payments['fees'],
                'sales.total' =>
                    $payments['totalAmount'],
                'sales.paymentsByStatus' =>
                    $payments['byStatus'],
                'sales.paymentRecords' =>
                    $payments['total'],
                'sales.inconsistentPayments' =>
                    $payments['byStatus']['inconsistent'],
            ]);
        }
    }

    /*
     * Filtros de incidencias administrativas.
     */

    public function test_incidents_are_filtered_by_creation_date(): void
    {
        $event = $this->createEvent();

        $order = $this->createOrder($event);

        $this->createIncident($order);

        $this->createIncident($order, [
            'createdAt' => $this->timestamp(
                '2025-12-03T12:00:00Z'
            ),
        ]);

        $this->createIncident($order, [
            'createdAt' => $this->timestamp(
                '2025-12-05T12:00:00Z'
            ),
        ]);

        $this->authenticate($this->adminId);

        $dashboard = $this->dashboard(
            $this->eventPeriod($event),
            'admin'
        );

        $this->assertIndicators($dashboard, [
            'incidents.total' => 1,
            'incidents.open' => 1,
            'incidents.byStatus.pending' => 1,
        ]);
    }

    public function test_incident_period_respects_day_boundaries(): void
    {
        $event = $this->createEvent();

        $order = $this->createOrder($event);

        foreach ([
            '2025-12-04T05:59:59Z',
            '2025-12-04T06:00:00Z',
            '2025-12-05T05:59:59Z',
            '2025-12-05T06:00:00Z',
        ] as $date) {
            $this->createIncident($order, [
                'createdAt' => $this->timestamp($date),
            ]);
        }

        $this->authenticate($this->adminId);

        $dashboard = $this->dashboard(
            $this->eventPeriod($event),
            'admin'
        );

        $this->assertIndicators($dashboard, [
            'incidents.total' => 2,
            'incidents.open' => 2,
        ]);
    }

    public function test_incidents_are_associated_through_orders(): void
    {
        $first = $this->createEvent();

        $second = $this->createEvent();

        $firstOrder = $this->createOrder($first);

        $secondOrder = $this->createOrder($second);

        $this->createIncident($firstOrder);

        $this->createIncident($firstOrder, [
            'status' => 'resolved',
            'category' => 'payments',
        ]);

        $this->createIncident($secondOrder);

        $this->createIncident();

        $this->authenticate($this->adminId);

        $dashboard = $this->dashboard(
            ['eventId' => $first],
            'admin'
        );

        $this->assertIndicators($dashboard, [
            'incidents.total' => 2,
            'incidents.open' => 1,
            'incidents.completed' => 1,
            'incidents.byCategory.tickets' => 1,
            'incidents.byCategory.payments' => 1,
        ]);
    }

    public function test_general_incidents_are_not_assigned_to_event(): void
    {
        $event = $this->createEvent();

        $this->authenticate($this->adminId);

        $before = $this->dashboard(
            $this->singleDay(),
            'admin'
        );

        $this->createIncident();

        $after = $this->dashboard(
            $this->singleDay(),
            'admin'
        );

        $filtered = $this->dashboard(
            $this->eventPeriod($event),
            'admin'
        );

        $this->assertSame(
            $before['incidents']['total'] + 1,
            $after['incidents']['total']
        );

        $this->assertIndicators($filtered, [
            'incidents.total' => 0,
        ]);
    }

    public function test_incident_buyer_must_match_order_buyer(): void
    {
        $event = $this->createEvent();

        $order = $this->createOrder($event);

        $otherCustomer = $this->createUser(
            'customer'
        );

        $this->createIncident($order);

        $this->createIncident($order, [
            'userId' => $otherCustomer,
        ]);

        $this->authenticate($this->adminId);

        $dashboard = $this->dashboard(
            ['eventId' => $event],
            'admin'
        );

        $this->assertIndicators($dashboard, [
            'incidents.total' => 1,
        ]);
    }

    public function test_incident_with_missing_order_is_excluded(): void
    {
        $event = $this->createEvent();

        $this->createIncident(
            $this->newId()
        );

        $this->authenticate($this->adminId);

        $dashboard = $this->dashboard(
            ['eventId' => $event],
            'admin'
        );

        $this->assertIndicators($dashboard, [
            'incidents.total' => 0,
        ]);
    }

    public function test_incidents_without_valid_dates_are_excluded_from_period(): void
    {
        $event = $this->createEvent();

        $order = $this->createOrder($event);

        $this->createIncident($order, [
            'createdAt' => null,
        ]);

        $this->createIncident($order, [
            'createdAt' => 'invalid-date',
        ]);

        $this->authenticate($this->adminId);

        $filtered = $this->dashboard(
            $this->eventPeriod($event),
            'admin'
        );

        $unfiltered = $this->dashboard(
            ['eventId' => $event],
            'admin'
        );

        $this->assertIndicators($filtered, [
            'incidents.total' => 0,
        ]);

        $this->assertIndicators($unfiltered, [
            'incidents.total' => 2,
        ]);
    }

    public function test_seller_does_not_receive_incidents(): void
    {
        $event = $this->createEvent();

        $order = $this->createOrder($event);

        $this->createIncident($order);

        $dashboard = $this->dashboard(
            $this->eventPeriod($event)
        );

        $this->assertArrayNotHasKey(
            'incidents',
            $dashboard
        );
    }

    /*
     * Permisos y validacion.
     */

    public function test_foreign_event_returns_not_found(): void
    {
        $event = $this->createEvent(
            $this->otherSellerId
        );

        $this->getJson(
            $this->endpoint(
                $this->eventPeriod($event)
            )
        )->assertStatus(404)
            ->assertJsonPath(
                'message',
                'El evento no existe.'
            )
            ->assertJsonMissingPath('dashboard');
    }

    public function test_missing_event_returns_not_found_for_both_roles(): void
    {
        foreach ([
            'seller' => $this->sellerId,
            'admin' => $this->adminId,
        ] as $role => $uid) {
            $this->authenticate($uid);

            $this->getJson(
                $this->endpoint(
                    ['eventId' => $this->newId()],
                    $role
                )
            )->assertStatus(404);
        }
    }

    public function test_foreign_and_missing_events_return_same_response(): void
    {
        $foreign = $this->createEvent(
            $this->otherSellerId
        );

        $first = $this->getJson(
            $this->endpoint([
                'eventId' => $foreign,
            ])
        )->assertStatus(404);

        $second = $this->getJson(
            $this->endpoint([
                'eventId' => $this->newId(),
            ])
        )->assertStatus(404);

        $this->assertSame(
            $second->json(),
            $first->json()
        );
    }

    public function test_changed_owner_prevents_filtered_access(): void
    {
        $event = $this->createEvent();

        $this->createPaidOrder($event);

        $this->dashboard([
            'eventId' => $event,
        ]);

        $this->firestore
            ->collection('events')
            ->document($event)
            ->update([
                [
                    'path' => 'sellerId',
                    'value' => $this->otherSellerId,
                ],
            ]);

        $this->getJson(
            $this->endpoint([
                'eventId' => $event,
            ])
        )->assertStatus(404);
    }

    public function test_deleted_event_prevents_filtered_access(): void
    {
        $event = $this->createEvent();

        $this->createPaidOrder($event);

        $this->firestore
            ->collection('events')
            ->document($event)
            ->delete();

        $this->getJson(
            $this->endpoint([
                'eventId' => $event,
            ])
        )->assertStatus(404);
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

        foreach ([
            'seller' => $this->sellerId,
            'admin' => $this->adminId,
        ] as $role => $uid) {
            $this->authenticate($uid);

            foreach ($queries as $query) {
                $this->getJson(
                    $this->endpoint([], $role) .
                    '?' . $query
                )->assertStatus(422);
            }
        }
    }

    public function test_invalid_event_identifiers_are_rejected(): void
    {
        foreach ([
            'seller' => $this->sellerId,
            'admin' => $this->adminId,
        ] as $role => $uid) {
            $this->authenticate($uid);

            foreach ([
                'eventId=',
                'eventId=invalid%2Fevent',
                'eventId[]=event-1',
                'eventId=' . str_repeat('a', 129),
            ] as $query) {
                $this->getJson(
                    $this->endpoint([], $role) .
                    '?' . $query
                )->assertStatus(422);
            }
        }
    }

    public function test_unsupported_dashboard_parameters_are_rejected(): void
    {
        foreach ([
            'seller' => $this->sellerId,
            'admin' => $this->adminId,
        ] as $role => $uid) {
            $this->authenticate($uid);

            foreach ([
                ['sellerId' => $this->otherSellerId],
                ['role' => 'admin'],
                ['scope' => 'admin'],
                ['status' => 'paid'],
                ['page' => 1],
                ['limit' => 20],
                ['unknown' => 'value'],
            ] as $params) {
                $this->getJson(
                    $this->endpoint($params, $role)
                )->assertStatus(422);
            }
        }
    }

    public function test_filters_in_request_body_are_rejected(): void
    {
        $event = $this->createEvent();

        foreach ([
            'seller' => $this->sellerId,
            'admin' => $this->adminId,
        ] as $role => $uid) {
            $this->authenticate($uid);

            $this->json(
                'GET',
                $this->endpoint([], $role),
                [
                    'eventId' => $event,
                    'from' => '2025-12-04',
                ]
            )->assertStatus(422);
        }
    }

    public function test_guest_cannot_use_dashboard_filters(): void
    {
        $event = $this->createEvent();

        $this->withHeaders([
            'Authorization' => '',
        ]);

        foreach (['admin', 'seller'] as $role) {
            $this->getJson(
                $this->endpoint(
                    ['eventId' => $event],
                    $role
                )
            )->assertStatus(401);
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
                $this->getJson(
                    $this->endpoint(
                        ['eventId' => $event],
                        $role
                    )
                )->assertStatus(403);
            }
        }
    }

    public function test_roles_cannot_use_opposite_dashboards(): void
    {
        $event = $this->createEvent();

        $this->getJson(
            $this->endpoint(
                ['eventId' => $event],
                'admin'
            )
        )->assertStatus(403);

        $this->authenticate($this->adminId);

        $this->getJson(
            $this->endpoint(
                ['eventId' => $event],
                'seller'
            )
        )->assertStatus(403);
    }

    public function test_suspended_seller_cannot_filter_own_event(): void
    {
        $seller = $this->createUser(
            'seller',
            'suspended'
        );

        $event = $this->createEvent($seller);

        $this->authenticate($seller);

        $this->getJson(
            $this->endpoint([
                'eventId' => $event,
            ])
        )->assertStatus(403);
    }

    public function test_disabled_and_unverified_users_cannot_use_filters(): void
    {
        $event = $this->createEvent();

        foreach ([
            'seller' => $this->sellerId,
            'admin' => $this->adminId,
        ] as $role => $uid) {
            $this->authenticate(
                $uid,
                disabled: true
            );

            $this->getJson(
                $this->endpoint(
                    ['eventId' => $event],
                    $role
                )
            )->assertStatus(403);

            $this->authenticate(
                $uid,
                emailVerified: false
            );

            $this->getJson(
                $this->endpoint(
                    ['eventId' => $event],
                    $role
                )
            )->assertStatus(403);
        }
    }

    /*
     * Privacidad e integridad de los datos.
     */

    public function test_filtered_dashboard_disables_private_cache(): void
    {
        $event = $this->createEvent();

        foreach ([
            'seller' => $this->sellerId,
            'admin' => $this->adminId,
        ] as $role => $uid) {
            $this->authenticate($uid);

            $response = $this->getJson(
                $this->endpoint(
                    $this->eventPeriod($event),
                    $role
                )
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

    public function test_filtered_dashboard_does_not_expose_private_data(): void
    {
        $event = $this->createEvent();

        $order = $this->createPaidOrder($event, [
            'buyer' => [
                'name' => 'PRIVATE_BUYER_NAME',
                'email' => 'private@example.com',
            ],
        ]);

        $incident = $this->createIncident($order);

        foreach ([
            'seller' => $this->sellerId,
            'admin' => $this->adminId,
        ] as $role => $uid) {
            $this->authenticate($uid);

            $response = $this->getJson(
                $this->endpoint(
                    $this->eventPeriod($event),
                    $role
                )
            )->assertStatus(200);

            foreach ([
                $this->customerId,
                $order,
                $incident,
                'PRIVATE_BUYER_NAME',
                'private@example.com',
                'PRIVATE_SUPPORT_DESCRIPTION',
                'payment-' . $order,
            ] as $privateValue) {
                $this->assertStringNotContainsString(
                    $privateValue,
                    $response->getContent()
                );
            }
        }
    }

    public function test_filtered_dashboard_does_not_modify_documents(): void
    {
        $event = $this->createEvent();

        $order = $this->createPaidOrder($event);

        $incident = $this->createIncident($order);

        $references = [
            $this->firestore
                ->collection('events')
                ->document($event),

            $this->firestore
                ->collection('orders')
                ->document($order),

            $this->firestore
                ->collection('support_requests')
                ->document($incident),

            $this->firestore
                ->collection('paymentReferences')
                ->document(
                    hash('sha256', 'payment-' . $order)
                ),
        ];

        $before = [];

        foreach ($references as $reference) {
            $before[] = $reference
                ->snapshot()
                ->data();
        }

        $params = $this->eventPeriod($event);

        $this->dashboard($params);

        $this->authenticate($this->adminId);

        $this->dashboard($params, 'admin');

        foreach ($references as $index => $reference) {
            $this->assertEquals(
                $before[$index],
                $reference->snapshot()->data()
            );
        }
    }

    public function test_dashboard_describes_applied_filters(): void
    {
        $event = $this->createEvent();

        $dashboard = $this->dashboard(
            $this->eventPeriod($event)
        );

        $this->assertSame([
            'eventId' => $event,
            'from' => '2025-12-04',
            'to' => '2025-12-04',
            'timezone' => 'America/Mexico_City',
        ], $dashboard['filters']);

        $this->assertIndicators($dashboard, [
            'periodPolicy.startInclusive' => true,
            'periodPolicy.endDateInclusive' => true,
            'periodPolicy.eventDateFields' => [
                'date',
                'endAt',
            ],
            'periodPolicy.includesOverlappingEvents' => true,
            'periodPolicy.orderDateField' => 'createdAt',
            'periodPolicy.confirmedPaymentDateField' => 'paidAt',
            'periodPolicy.incidentDateField' => 'createdAt',
            'periodPolicy.incidentEventAssociation' => 'verified_order',
            'periodPolicy.eventPeriodRestrictsSales' => false,
            'periodPolicy.historicalStatusSnapshot' => false,
            'periodPolicy.atomicSnapshot' => false,
            'paymentVerification.source' => 'internal_records',
            'paymentVerification.providerReconciled' => false,
        ]);
    }
}