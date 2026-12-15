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

class SalesReportFiltersTest extends TestCase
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

        $this->prefix = 'sales-filters-test-' .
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
            ->with('sales-filters-test-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(Auth::class, $auth);

        $this->withToken(
            'sales-filters-test-token'
        );
    }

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
                'date' => $this->timestamp('+10 days'),
                'endAt' => $this->timestamp('+11 days'),
                'createdAt' => $this->timestamp(),
                'updatedAt' => $this->timestamp(),
            ], $changes)
        );
    }

    /**
     * Crear pedidos con fechas controladas.
     */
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
     * Crear evidencia interna de un pago confirmado.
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

        $this->createOrder(
            $eventId,
            array_merge([
                'status' => 'paid',
                'paidAt' => $paidAt,
                'paymentReference' => $reference,
            ], $changes),
            $sellerId,
            $orderId
        );

        if ($registerReference) {
            $this->createDocument(
                'paymentReferences',
                [
                    'orderId' => $orderId,
                    'paymentReference' => $reference,
                    'createdAt' => $paidAt,
                ],
                hash('sha256', $reference)
            );
        }

        return $orderId;
    }

    private function endpoint(
        string $type = 'orders',
        string $role = 'seller',
        array $params = []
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
        string $type = 'orders',
        array $params = [],
        string $role = 'seller'
    ): array {
        return $this->getJson(
            $this->endpoint(
                $type,
                $role,
                $params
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

    private function assertOrderIds(
        array $report,
        array $expected
    ): void {
        $this->assertEqualsCanonicalizing(
            $expected,
            array_column(
                $report['records'],
                'orderId'
            )
        );
    }

    private function singleDay(): array
    {
        return [
            'from' => '2025-12-04',
            'to' => '2025-12-04',
        ];
    }

    public function test_seller_can_filter_orders_by_owned_event(): void
    {
        $first = $this->createEvent();

        $second = $this->createEvent();

        $order = $this->createOrder($first);

        $this->createOrder($second);

        $report = $this->report(
            'orders',
            ['eventId' => $first]
        );

        $this->assertIndicators($report, [
            'summary.total' => 1,
            'count' => 1,
            'filters.eventId' => $first,
        ]);

        $this->assertOrderIds($report, [$order]);
    }

    public function test_seller_can_filter_payments_by_owned_event(): void
    {
        $first = $this->createEvent();

        $second = $this->createEvent();

        $order = $this->createPaidOrder($first);

        $this->createPaidOrder($second);

        $report = $this->report(
            'payments',
            ['eventId' => $first]
        );

        $this->assertIndicators($report, [
            'summary.total' => 1,
            'summary.confirmedOrders' => 1,
            'summary.totalAmount' => 21000,
        ]);

        $this->assertOrderIds($report, [$order]);
    }

    public function test_admin_can_filter_events_from_different_sellers(): void
    {
        $first = $this->createEvent();

        $second = $this->createEvent(
            $this->otherSellerId
        );

        $firstOrder = $this->createPaidOrder(
            $first
        );

        $secondOrder = $this->createPaidOrder(
            $second,
            sellerId: $this->otherSellerId
        );

        $this->authenticate($this->adminId);

        foreach ([
            $first => $firstOrder,
            $second => $secondOrder,
        ] as $eventId => $orderId) {
            foreach (['orders', 'payments'] as $type) {
                $report = $this->report(
                    $type,
                    ['eventId' => $eventId],
                    'admin'
                );

                $this->assertIndicators($report, [
                    'scope' => 'admin',
                    'summary.total' => 1,
                    'summary.confirmedOrders' => 1,
                ]);

                $this->assertOrderIds(
                    $report,
                    [$orderId]
                );
            }
        }
    }

    public function test_foreign_event_is_not_accessible_to_seller(): void
    {
        $event = $this->createEvent(
            $this->otherSellerId
        );

        foreach (['orders', 'payments'] as $type) {
            $this->getJson(
                $this->endpoint(
                    $type,
                    'seller',
                    ['eventId' => $event]
                )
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
        $event = $this->newId();

        foreach (['orders', 'payments'] as $type) {
            $this->getJson(
                $this->endpoint(
                    $type,
                    'seller',
                    ['eventId' => $event]
                )
            )->assertStatus(404);
        }

        $this->authenticate($this->adminId);

        foreach (['orders', 'payments'] as $type) {
            $this->getJson(
                $this->endpoint(
                    $type,
                    'admin',
                    ['eventId' => $event]
                )
            )->assertStatus(404);
        }
    }

    public function test_foreign_and_missing_events_return_same_response(): void
    {
        $event = $this->createEvent(
            $this->otherSellerId
        );

        foreach (['orders', 'payments'] as $type) {
            $foreign = $this->getJson(
                $this->endpoint(
                    $type,
                    'seller',
                    ['eventId' => $event]
                )
            )->assertStatus(404);

            $missing = $this->getJson(
                $this->endpoint(
                    $type,
                    'seller',
                    ['eventId' => $this->newId()]
                )
            )->assertStatus(404);

            $this->assertSame(
                $missing->json(),
                $foreign->json()
            );
        }
    }

    public function test_owned_event_without_orders_returns_zero(): void
    {
        $event = $this->createEvent();

        foreach (['orders', 'payments'] as $type) {
            $report = $this->report(
                $type,
                ['eventId' => $event]
            );

            $this->assertIndicators($report, [
                'summary.total' => 0,
                'summary.confirmedOrders' => 0,
                'summary.totalAmount' => 0,
                'count' => 0,
            ]);

            $this->assertSame([], $report['records']);
        }
    }

    public function test_foreign_order_linked_to_owned_event_is_excluded(): void
    {
        $event = $this->createEvent();

        $owned = $this->createPaidOrder($event);

        $this->createPaidOrder(
            $event,
            sellerId: $this->otherSellerId
        );

        foreach (['orders', 'payments'] as $type) {
            $report = $this->report(
                $type,
                ['eventId' => $event]
            );

            $this->assertOrderIds(
                $report,
                [$owned]
            );

            $this->assertIndicators($report, [
                'summary.total' => 1,
                'summary.totalAmount' => 21000,
            ]);
        }
    }

    public function test_orders_are_filtered_by_creation_date(): void
    {
        $event = $this->createEvent();

        $inside = $this->createOrder(
            $event,
            [
                'createdAt' => $this->timestamp(
                    '2025-12-04T12:00:00Z'
                ),
            ]
        );

        $this->createOrder(
            $event,
            [
                'createdAt' => $this->timestamp(
                    '2025-12-03T12:00:00Z'
                ),
            ]
        );

        $this->createOrder(
            $event,
            [
                'createdAt' => $this->timestamp(
                    '2025-12-05T12:00:00Z'
                ),
            ]
        );

        $report = $this->report(
            'orders',
            $this->singleDay()
        );

        $this->assertOrderIds($report, [$inside]);

        $this->assertIndicators($report, [
            'summary.total' => 1,
        ]);
    }

    public function test_order_period_includes_exact_start_boundary(): void
    {
        $event = $this->createEvent();

        $order = $this->createOrder(
            $event,
            [
                'createdAt' => $this->timestamp(
                    '2025-12-04T06:00:00Z'
                ),
            ]
        );

        $this->createOrder(
            $event,
            [
                'createdAt' => $this->timestamp(
                    '2025-12-04T05:59:59Z'
                ),
            ]
        );

        $report = $this->report(
            'orders',
            $this->singleDay()
        );

        $this->assertOrderIds($report, [$order]);
    }

    public function test_order_period_includes_entire_last_day(): void
    {
        $event = $this->createEvent();

        $inside = $this->createOrder(
            $event,
            [
                'createdAt' => $this->timestamp(
                    '2025-12-05T05:59:59Z'
                ),
            ]
        );

        $this->createOrder(
            $event,
            [
                'createdAt' => $this->timestamp(
                    '2025-12-05T06:00:00Z'
                ),
            ]
        );

        $report = $this->report(
            'orders',
            $this->singleDay()
        );

        $this->assertOrderIds($report, [$inside]);
    }

    public function test_confirmed_payments_use_paid_at(): void
    {
        $event = $this->createEvent();

        $order = $this->createPaidOrder(
            $event,
            [
                'createdAt' => $this->timestamp(
                    '2025-12-03T12:00:00Z'
                ),
                'paidAt' => $this->timestamp(
                    '2025-12-04T12:00:00Z'
                ),
            ]
        );

        $orders = $this->report(
            'orders',
            $this->singleDay()
        );

        $payments = $this->report(
            'payments',
            $this->singleDay()
        );

        $this->assertIndicators($orders, [
            'summary.total' => 0,
            'summary.totalAmount' => 0,
        ]);

        $this->assertIndicators($payments, [
            'summary.total' => 1,
            'summary.confirmedOrders' => 1,
            'summary.totalAmount' => 21000,
        ]);

        $this->assertOrderIds(
            $payments,
            [$order]
        );
    }

    public function test_order_created_in_period_but_paid_later(): void
    {
        $event = $this->createEvent();

        $order = $this->createPaidOrder(
            $event,
            [
                'createdAt' => $this->timestamp(
                    '2025-12-04T12:00:00Z'
                ),
                'paidAt' => $this->timestamp(
                    '2025-12-05T12:00:00Z'
                ),
            ]
        );

        $orders = $this->report(
            'orders',
            $this->singleDay()
        );

        $payments = $this->report(
            'payments',
            $this->singleDay()
        );

        $this->assertOrderIds(
            $orders,
            [$order]
        );

        $this->assertIndicators($orders, [
            'summary.total' => 1,
            'summary.confirmedOrders' => 1,
            'summary.totalAmount' => 21000,
        ]);

        $this->assertIndicators($payments, [
            'summary.total' => 0,
            'summary.totalAmount' => 0,
        ]);
    }

    public function test_payment_period_uses_correct_day_boundaries(): void
    {
        $event = $this->createEvent();

        $first = $this->createPaidOrder(
            $event,
            [
                'createdAt' => $this->timestamp(
                    '2025-12-03T12:00:00Z'
                ),
                'paidAt' => $this->timestamp(
                    '2025-12-04T06:00:00Z'
                ),
            ]
        );

        $second = $this->createPaidOrder(
            $event,
            [
                'paidAt' => $this->timestamp(
                    '2025-12-05T05:59:59Z'
                ),
            ]
        );

        $this->createPaidOrder(
            $event,
            [
                'createdAt' => $this->timestamp(
                    '2025-12-03T12:00:00Z'
                ),
                'paidAt' => $this->timestamp(
                    '2025-12-04T05:59:59Z'
                ),
            ]
        );

        $this->createPaidOrder(
            $event,
            [
                'paidAt' => $this->timestamp(
                    '2025-12-05T06:00:00Z'
                ),
            ]
        );

        $report = $this->report(
            'payments',
            $this->singleDay()
        );

        $this->assertOrderIds(
            $report,
            [$first, $second]
        );

        $this->assertIndicators($report, [
            'summary.confirmedOrders' => 2,
            'summary.confirmedTicketQuantity' => 4,
            'summary.totalAmount' => 42000,
        ]);
    }

    public function test_unpaid_orders_use_creation_date_in_payment_report(): void
    {
        $event = $this->createEvent();

        $ids = [];

        foreach ([
            'pending',
            'cancelled',
            'expired',
        ] as $status) {
            $ids[] = $this->createOrder(
                $event,
                ['status' => $status]
            );

            $this->createOrder(
                $event,
                [
                    'status' => $status,
                    'createdAt' => $this->timestamp(
                        '2025-12-03T12:00:00Z'
                    ),
                ]
            );
        }

        $report = $this->report(
            'payments',
            $this->singleDay()
        );

        $this->assertOrderIds($report, $ids);

        $this->assertIndicators($report, [
            'summary.total' => 3,
            'summary.byStatus.pending' => 1,
            'summary.byStatus.cancelled' => 1,
            'summary.byStatus.expired' => 1,
            'summary.confirmedOrders' => 0,
            'summary.totalAmount' => 0,
        ]);
    }

    public function test_inconsistent_payment_with_date_is_included_without_revenue(): void
    {
        $event = $this->createEvent();

        $order = $this->createPaidOrder(
            $event,
            registerReference: false
        );

        $report = $this->report(
            'payments',
            $this->singleDay()
        );

        $this->assertOrderIds($report, [$order]);

        $this->assertIndicators($report, [
            'summary.total' => 1,
            'summary.byStatus.inconsistent' => 1,
            'summary.confirmedOrders' => 0,
            'summary.totalAmount' => 0,
        ]);
    }

    public function test_inconsistent_payment_without_date_is_excluded_from_period(): void
    {
        $event = $this->createEvent();

        $order = $this->createPaidOrder(
            $event,
            ['paidAt' => null]
        );

        $filtered = $this->report(
            'payments',
            $this->singleDay()
        );

        $unfiltered = $this->report('payments');

        $this->assertIndicators($filtered, [
            'summary.total' => 0,
            'summary.totalAmount' => 0,
        ]);

        $this->assertIndicators($unfiltered, [
            'summary.total' => 1,
            'summary.byStatus.inconsistent' => 1,
            'summary.totalAmount' => 0,
        ]);

        $this->assertOrderIds(
            $unfiltered,
            [$order]
        );
    }

    public function test_future_payment_date_is_excluded_from_period(): void
    {
        $event = $this->createEvent();

        $this->createPaidOrder(
            $event,
            [
                'paidAt' => $this->timestamp(
                    '+2 days'
                ),
            ]
        );

        $report = $this->report(
            'payments',
            ['from' => '2025-12-01']
        );

        $this->assertIndicators($report, [
            'summary.total' => 0,
            'summary.confirmedOrders' => 0,
            'summary.totalAmount' => 0,
        ]);
    }

    public function test_orders_without_creation_date_are_excluded_from_period(): void
    {
        $event = $this->createEvent();

        $this->createOrder(
            $event,
            ['createdAt' => null]
        );

        $this->createOrder(
            $event,
            ['createdAt' => 'invalid-date']
        );

        $report = $this->report(
            'orders',
            $this->singleDay()
        );

        $this->assertIndicators($report, [
            'summary.total' => 0,
            'count' => 0,
        ]);
    }

    public function test_only_start_date_is_supported(): void
    {
        $event = $this->createEvent();

        $before = $this->createOrder(
            $event,
            [
                'createdAt' => $this->timestamp(
                    '2025-12-03T12:00:00Z'
                ),
            ]
        );

        $inside = $this->createOrder($event);

        $report = $this->report(
            'orders',
            ['from' => '2025-12-04']
        );

        $this->assertOrderIds($report, [$inside]);

        $this->assertNotContains(
            $before,
            array_column(
                $report['records'],
                'orderId'
            )
        );
    }

    public function test_only_end_date_is_supported(): void
    {
        $event = $this->createEvent();

        $inside = $this->createOrder($event);

        $this->createOrder(
            $event,
            [
                'createdAt' => $this->timestamp(
                    '2025-12-05T12:00:00Z'
                ),
            ]
        );

        $report = $this->report(
            'orders',
            ['to' => '2025-12-04']
        );

        $this->assertOrderIds($report, [$inside]);
    }

    public function test_event_and_period_filters_can_be_combined(): void
    {
        $first = $this->createEvent();

        $second = $this->createEvent();

        $inside = $this->createPaidOrder($first);

        $this->createPaidOrder($second);

        $this->createPaidOrder(
            $first,
            [
                'createdAt' => $this->timestamp(
                    '2025-12-03T12:00:00Z'
                ),
                'paidAt' => $this->timestamp(
                    '2025-12-03T13:00:00Z'
                ),
            ]
        );

        $params = array_merge(
            $this->singleDay(),
            ['eventId' => $first]
        );

        foreach (['orders', 'payments'] as $type) {
            $report = $this->report(
                $type,
                $params
            );

            $this->assertOrderIds(
                $report,
                [$inside]
            );

            $this->assertIndicators($report, [
                'summary.total' => 1,
                'summary.confirmedOrders' => 1,
                'summary.totalAmount' => 21000,
            ]);
        }
    }

    public function test_status_filter_preserves_event_and_period_summary(): void
    {
        $event = $this->createEvent();

        $paid = $this->createPaidOrder($event);

        $this->createOrder($event);

        $this->createOrder(
            $event,
            ['status' => 'cancelled']
        );

        $params = array_merge(
            $this->singleDay(),
            [
                'eventId' => $event,
                'status' => 'paid',
            ]
        );

        $report = $this->report(
            'orders',
            $params
        );

        $this->assertOrderIds($report, [$paid]);

        $this->assertIndicators($report, [
            'summary.total' => 3,
            'summary.byStatus.paid' => 1,
            'summary.byStatus.pending' => 1,
            'summary.byStatus.cancelled' => 1,
            'summary.totalAmount' => 21000,
            'count' => 1,
            'pagination.matched' => 1,
        ]);
    }

    public function test_payment_status_filter_preserves_summary(): void
    {
        $event = $this->createEvent();

        $paid = $this->createPaidOrder($event);

        $this->createOrder($event);

        $params = array_merge(
            $this->singleDay(),
            [
                'eventId' => $event,
                'status' => 'confirmed',
            ]
        );

        $report = $this->report(
            'payments',
            $params
        );

        $this->assertOrderIds($report, [$paid]);

        $this->assertIndicators($report, [
            'summary.total' => 2,
            'summary.byStatus.confirmed' => 1,
            'summary.byStatus.pending' => 1,
            'summary.totalAmount' => 21000,
            'count' => 1,
        ]);
    }

    public function test_filtered_pagination_preserves_totals(): void
    {
        $event = $this->createEvent();

        $ids = [];

        foreach (['a', 'b', 'c'] as $suffix) {
            $ids[] = $this->createOrder(
                $event,
                orderId: $this->prefix .
                    '-order-' . $suffix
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
            'orders',
            array_merge($params, ['page' => 1])
        );

        $second = $this->report(
            'orders',
            array_merge($params, ['page' => 2])
        );

        $this->assertSame(
            array_slice($ids, 0, 2),
            array_column(
                $first['records'],
                'orderId'
            )
        );

        $this->assertSame(
            array_slice($ids, 2),
            array_column(
                $second['records'],
                'orderId'
            )
        );

        $this->assertSame(
            $first['summary'],
            $second['summary']
        );

        $this->assertIndicators($first, [
            'summary.total' => 3,
            'pagination.matched' => 3,
            'pagination.hasMore' => true,
            'pagination.nextPage' => 2,
        ]);

        $this->assertIndicators($second, [
            'summary.total' => 3,
            'pagination.hasMore' => false,
            'pagination.nextPage' => null,
        ]);
    }

    public function test_period_without_matches_returns_zero_totals(): void
    {
        $event = $this->createEvent();

        $this->createPaidOrder($event);

        foreach (['orders', 'payments'] as $type) {
            $report = $this->report(
                $type,
                [
                    'eventId' => $event,
                    'from' => '2025-11-01',
                    'to' => '2025-11-30',
                ]
            );

            $this->assertIndicators($report, [
                'summary.total' => 0,
                'summary.confirmedOrders' => 0,
                'summary.totalAmount' => 0,
                'count' => 0,
            ]);

            $this->assertSame([], $report['records']);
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

        foreach (['orders', 'payments'] as $type) {
            foreach ($queries as $query) {
                $this->getJson(
                    $this->endpoint($type) .
                    '?' . $query
                )->assertStatus(422);
            }
        }
    }

    public function test_invalid_event_filters_are_rejected(): void
    {
        foreach ([
            'eventId=',
            'eventId=invalid%2Fevent',
            'eventId[]=event-1',
            'eventId=' . str_repeat('a', 129),
        ] as $query) {
            foreach (['orders', 'payments'] as $type) {
                $this->getJson(
                    $this->endpoint($type) .
                    '?' . $query
                )->assertStatus(422);
            }
        }
    }

    public function test_empty_pagination_parameters_are_rejected(): void
    {
        foreach (['orders', 'payments'] as $type) {
            foreach ([
                'page=',
                'limit=',
                'page=1001',
                'limit=51',
            ] as $query) {
                $this->getJson(
                    $this->endpoint($type) .
                    '?' . $query
                )->assertStatus(422);
            }
        }
    }

    public function test_event_filter_cannot_override_seller_scope(): void
    {
        $event = $this->createEvent();

        foreach (['orders', 'payments'] as $type) {
            $this->getJson(
                $this->endpoint(
                    $type,
                    'seller',
                    [
                        'eventId' => $event,
                        'sellerId' => $this->otherSellerId,
                    ]
                )
            )->assertStatus(422);
        }
    }

    public function test_filters_in_request_body_are_rejected(): void
    {
        $event = $this->createEvent();

        foreach (['orders', 'payments'] as $type) {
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

    public function test_guest_cannot_use_report_filters(): void
    {
        $this->withHeaders([
            'Authorization' => '',
        ]);

        $event = $this->createEvent();

        foreach (['admin', 'seller'] as $role) {
            foreach (['orders', 'payments'] as $type) {
                $this->getJson(
                    $this->endpoint(
                        $type,
                        $role,
                        ['eventId' => $event]
                    )
                )->assertStatus(401);
            }
        }
    }

    public function test_customer_and_staff_cannot_use_report_filters(): void
    {
        $event = $this->createEvent();

        foreach ([
            $this->customerId,
            $this->staffId,
        ] as $uid) {
            $this->authenticate($uid);

            foreach (['admin', 'seller'] as $role) {
                foreach (['orders', 'payments'] as $type) {
                    $this->getJson(
                        $this->endpoint(
                            $type,
                            $role,
                            ['eventId' => $event]
                        )
                    )->assertStatus(403);
                }
            }
        }
    }

    public function test_suspended_seller_cannot_filter_owned_event(): void
    {
        $seller = $this->createUser(
            'seller',
            'suspended'
        );

        $event = $this->createEvent($seller);

        $this->authenticate($seller);

        foreach (['orders', 'payments'] as $type) {
            $this->getJson(
                $this->endpoint(
                    $type,
                    'seller',
                    ['eventId' => $event]
                )
            )->assertStatus(403);
        }
    }

    public function test_changed_event_owner_prevents_filtered_access(): void
    {
        $event = $this->createEvent();

        $this->createPaidOrder($event);

        $this->report(
            'orders',
            ['eventId' => $event]
        );

        $this->firestore
            ->collection('events')
            ->document($event)
            ->update([
                [
                    'path' => 'sellerId',
                    'value' => $this->otherSellerId,
                ],
            ]);

        foreach (['orders', 'payments'] as $type) {
            $this->getJson(
                $this->endpoint(
                    $type,
                    'seller',
                    ['eventId' => $event]
                )
            )->assertStatus(404);
        }
    }

    public function test_deleted_event_prevents_filtered_access(): void
    {
        $event = $this->createEvent();

        $this->createPaidOrder($event);

        $this->firestore
            ->collection('events')
            ->document($event)
            ->delete();

        foreach (['orders', 'payments'] as $type) {
            $this->getJson(
                $this->endpoint(
                    $type,
                    'seller',
                    ['eventId' => $event]
                )
            )->assertStatus(404);
        }
    }

    public function test_filtered_reports_preserve_private_cache_policy(): void
    {
        $event = $this->createEvent();

        foreach (['orders', 'payments'] as $type) {
            $response = $this->getJson(
                $this->endpoint(
                    $type,
                    'seller',
                    ['eventId' => $event]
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

    public function test_filtered_report_does_not_expose_private_data(): void
    {
        $event = $this->createEvent();

        $order = $this->createPaidOrder(
            $event,
            [
                'buyer' => [
                    'name' => 'PRIVATE_BUYER_NAME',
                    'email' => 'private@example.com',
                ],
            ]
        );

        foreach (['orders', 'payments'] as $type) {
            $response = $this->getJson(
                $this->endpoint(
                    $type,
                    'seller',
                    array_merge(
                        $this->singleDay(),
                        ['eventId' => $event]
                    )
                )
            )->assertStatus(200);

            foreach ([
                $this->customerId,
                'PRIVATE_BUYER_NAME',
                'private@example.com',
                'payment-' . $order,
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

        $order = $this->createPaidOrder($event);

        $references = [
            $this->firestore
                ->collection('events')
                ->document($event),
            $this->firestore
                ->collection('orders')
                ->document($order),
            $this->firestore
                ->collection('paymentReferences')
                ->document(
                    hash(
                        'sha256',
                        'payment-' . $order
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

        $this->report('orders', $params);

        $this->report('payments', $params);

        foreach ($references as $index => $reference) {
            $this->assertEquals(
                $before[$index],
                $reference->snapshot()->data()
            );
        }
    }

    public function test_response_describes_applied_filters(): void
    {
        $event = $this->createEvent();

        $report = $this->report(
            'orders',
            [
                'eventId' => $event,
                'from' => '2025-12-04',
                'to' => '2025-12-04',
                'status' => 'paid',
                'page' => 1,
                'limit' => 10,
            ]
        );

        $this->assertSame([
            'eventId' => $event,
            'from' => '2025-12-04',
            'to' => '2025-12-04',
            'timezone' => 'America/Mexico_City',
            'status' => 'paid',
        ], $report['filters']);

        $this->assertIndicators($report, [
            'pagination.page' => 1,
            'pagination.limit' => 10,
            'periodPolicy.startInclusive' => true,
            'periodPolicy.endDateInclusive' => true,
            'periodPolicy.orderDateField' => 'createdAt',
            'periodPolicy.confirmedPaymentDateField'
                => 'paidAt',
            'periodPolicy.statusAffectsSummary' => false,
            'periodPolicy.historicalStatusSnapshot' => false,
            'paymentVerification.providerReconciled'
                => false,
        ]);
    }
}