<?php

namespace Tests\Feature;

use App\Services\SalesReportService;
use DateTimeImmutable;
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

class SalesReportControllerTest extends TestCase
{
    private FirestoreClient $firestore;

    private array $documents = [];

    private string $prefix;

    private string $adminId;

    private string $sellerId;

    private string $otherSellerId;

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

        $this->prefix = 'sales-report-test-' .
            bin2hex(random_bytes(8));

        $this->adminId = $this->createUser('admin');

        $this->sellerId = $this->createUser('seller');

        $this->otherSellerId = $this->createUser('seller');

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
            ->with('sales-report-test-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(
            Auth::class,
            $auth
        );

        $this->withToken(
            'sales-report-test-token'
        );
    }

    private function endpoints(): array
    {
        return [
            '/api/admin/reports/orders',
            '/api/admin/reports/payments',
            '/api/seller/reports/orders',
            '/api/seller/reports/payments',
        ];
    }

    private function createEvent(
        ?string $sellerId = null
    ): string {
        return $this->createDocument(
            'events',
            [
                'name' => 'Evento de prueba',
                'sellerId' => $sellerId ?? $this->sellerId,
                'status' => 'published',
                'timezone' => 'America/Mexico_City',
                'date' => $this->timestamp('+10 days'),
                'endAt' => $this->timestamp('+11 days'),
                'createdAt' => $this->timestamp(),
                'updatedAt' => $this->timestamp(),
            ]
        );
    }

    private function createOrder(
        string $eventId,
        ?string $sellerId = null,
        array $changes = [],
        ?string $id = null
    ): string {
        return $this->createDocument(
            'orders',
            array_merge([
                'eventId' => $eventId,
                'sellerId' => $sellerId ?? $this->sellerId,
                'userId' => $this->customerId,
                'status' => 'pending',
                'channel' => 'web',
                'currency' => 'MXN',
                'quantity' => 2,
                'subtotal' => 20000,
                'fees' => 1000,
                'total' => 21000,
                'createdAt' => $this->timestamp('-5 minutes'),
                'expiresAt' => $this->timestamp('+5 minutes'),
                'updatedAt' => $this->timestamp(),
            ], $changes),
            $id
        );
    }

    private function createPaymentReference(
        string $orderId,
        string $reference,
        array $changes = []
    ): void {
        $this->createDocument(
            'paymentReferences',
            array_merge([
                'orderId' => $orderId,
                'paymentReference' => $reference,
                'createdAt' => $this->timestamp(),
            ], $changes),
            hash('sha256', $reference)
        );
    }

    private function createPaidOrder(
        string $eventId,
        ?string $sellerId = null,
        array $changes = [],
        bool $createReference = true
    ): string {
        $reference = $changes['paymentReference']
            ?? 'payment-' . $this->newId();

        $orderId = $this->createOrder(
            $eventId,
            $sellerId,
            array_merge([
                'status' => 'paid',
                'paidAt' => $this->timestamp('-1 minute'),
                'paymentReference' => $reference,
            ], $changes)
        );

        if (
            $createReference &&
            is_string($reference) &&
            $reference !== ''
        ) {
            $this->createPaymentReference(
                $orderId,
                $reference
            );
        }

        return $orderId;
    }

    /**
     * Consultar un reporte y obtener sus datos.
     */
    private function report(
        string $endpoint = '/api/seller/reports/orders'
    ): array {
        return $this->getJson($endpoint)
            ->assertStatus(200)
            ->json('report');
    }

    private function assertIndicator(
        array $report,
        string $path,
        int $expected
    ): void {
        $this->assertSame(
            $expected,
            data_get($report, $path),
            'Indicador incorrecto: ' . $path
        );
    }

    private function assertIncrease(
        array $before,
        array $after,
        string $path,
        int $expected
    ): void {
        $previous = data_get($before, $path);
        $current = data_get($after, $path);

        $this->assertIsInt($previous);
        $this->assertIsInt($current);

        $this->assertSame(
            $expected,
            $current - $previous,
            'Indicador incorrecto: ' . $path
        );
    }

    private function recordIds(array $report): array
    {
        return array_column(
            $report['records'],
            'orderId'
        );
    }

    public function test_guest_cannot_access_reports(): void
    {
        $this->withHeaders([
            'Authorization' => '',
        ]);

        foreach ($this->endpoints() as $endpoint) {
            $this->getJson($endpoint)
                ->assertStatus(401);
        }
    }

    public function test_customer_cannot_access_reports(): void
    {
        $this->authenticate($this->customerId);

        foreach ($this->endpoints() as $endpoint) {
            $this->getJson($endpoint)
                ->assertStatus(403);
        }
    }

    public function test_staff_cannot_access_reports(): void
    {
        $this->authenticate($this->staffId);

        foreach ($this->endpoints() as $endpoint) {
            $this->getJson($endpoint)
                ->assertStatus(403);
        }
    }

    public function test_seller_cannot_access_admin_reports(): void
    {
        $this->getJson('/api/admin/reports/orders')
            ->assertStatus(403);

        $this->getJson('/api/admin/reports/payments')
            ->assertStatus(403);
    }

    public function test_admin_cannot_access_seller_reports(): void
    {
        $this->authenticate($this->adminId);

        $this->getJson('/api/seller/reports/orders')
            ->assertStatus(403);

        $this->getJson('/api/seller/reports/payments')
            ->assertStatus(403);
    }

    public function test_suspended_seller_cannot_access_reports(): void
    {
        $uid = $this->createUser(
            'seller',
            'suspended'
        );

        $this->authenticate($uid);

        $this->getJson('/api/seller/reports/orders')
            ->assertStatus(403);

        $this->getJson('/api/seller/reports/payments')
            ->assertStatus(403);
    }

    public function test_inactive_admin_cannot_access_reports(): void
    {
        $uid = $this->createUser(
            'admin',
            'inactive'
        );

        $this->authenticate($uid);

        $this->getJson('/api/admin/reports/orders')
            ->assertStatus(403);

        $this->getJson('/api/admin/reports/payments')
            ->assertStatus(403);
    }

    public function test_disabled_firebase_user_cannot_access(): void
    {
        $this->authenticate(
            $this->sellerId,
            disabled: true
        );

        $this->getJson('/api/seller/reports/orders')
            ->assertStatus(403);

        $this->getJson('/api/seller/reports/payments')
            ->assertStatus(403);
    }

    public function test_unverified_user_cannot_access(): void
    {
        $this->authenticate(
            $this->sellerId,
            emailVerified: false
        );

        $this->getJson('/api/seller/reports/orders')
            ->assertStatus(403);

        $this->getJson('/api/seller/reports/payments')
            ->assertStatus(403);
    }

    public function test_admin_can_access_both_reports(): void
    {
        $this->authenticate($this->adminId);

        foreach (['orders', 'payments'] as $type) {
            $this->getJson('/api/admin/reports/' . $type)
                ->assertStatus(200)
                ->assertJsonPath('report.scope', 'admin')
                ->assertJsonPath('report.type', $type)
                ->assertJsonPath(
                    'report.paymentVerification.providerReconciled',
                    false
                );
        }
    }

    public function test_seller_can_access_both_reports(): void
    {
        foreach (['orders', 'payments'] as $type) {
            $this->getJson('/api/seller/reports/' . $type)
                ->assertStatus(200)
                ->assertJsonPath('report.scope', 'seller')
                ->assertJsonPath('report.type', $type)
                ->assertJsonPath(
                    'report.paymentVerification.source',
                    'internal_records'
                );
        }
    }

    public function test_report_has_expected_contract(): void
    {
        $this->getJson('/api/seller/reports/orders')
            ->assertStatus(200)
            ->assertJsonStructure([
                'message',
                'report' => [
                    'generatedAt',
                    'scope',
                    'type',
                    'summary' => [
                        'total',
                        'byStatus',
                        'confirmedOrders',
                        'confirmedTicketQuantity',
                        'currency',
                        'subtotal',
                        'fees',
                        'totalAmount',
                    ],
                    'records',
                    'count',
                    'filters' => [
                        'status',
                    ],
                    'pagination' => [
                        'page',
                        'limit',
                        'matched',
                        'hasMore',
                        'nextPage',
                    ],
                    'paymentVerification',
                ],
            ]);
    }

    public function test_empty_seller_report_returns_zero_totals(): void
    {
        foreach (['orders', 'payments'] as $type) {
            $report = $this->report(
                '/api/seller/reports/' . $type
            );

            $this->assertSame([], $report['records']);

            foreach ([
                'summary.total',
                'summary.confirmedOrders',
                'summary.confirmedTicketQuantity',
                'summary.subtotal',
                'summary.fees',
                'summary.totalAmount',
                'count',
                'pagination.matched',
            ] as $path) {
                $this->assertIndicator(
                    $report,
                    $path,
                    0
                );
            }
        }
    }

    public function test_admin_counts_orders_from_multiple_sellers(): void
    {
        $this->authenticate($this->adminId);

        $endpoint = '/api/admin/reports/orders';

        $before = $this->report($endpoint);

        $firstEvent = $this->createEvent();

        $secondEvent = $this->createEvent(
            $this->otherSellerId
        );

        $this->createPaidOrder($firstEvent);

        $this->createPaidOrder(
            $secondEvent,
            $this->otherSellerId
        );

        $after = $this->report($endpoint);

        foreach ([
            'summary.total' => 2,
            'summary.confirmedOrders' => 2,
            'summary.totalAmount' => 42000,
        ] as $path => $expected) {
            $this->assertIncrease(
                $before,
                $after,
                $path,
                $expected
            );
        }
    }

    public function test_admin_counts_payments_from_multiple_sellers(): void
    {
        $this->authenticate($this->adminId);

        $endpoint = '/api/admin/reports/payments';

        $before = $this->report($endpoint);

        $firstEvent = $this->createEvent();

        $secondEvent = $this->createEvent(
            $this->otherSellerId
        );

        $this->createPaidOrder($firstEvent);

        $this->createPaidOrder(
            $secondEvent,
            $this->otherSellerId
        );

        $after = $this->report($endpoint);

        $this->assertIncrease(
            $before,
            $after,
            'summary.byStatus.confirmed',
            2
        );

        $this->assertIncrease(
            $before,
            $after,
            'summary.totalAmount',
            42000
        );
    }

    public function test_seller_only_receives_own_orders(): void
    {
        $ownEvent = $this->createEvent();

        $foreignEvent = $this->createEvent(
            $this->otherSellerId
        );

        $ownOrder = $this->createOrder($ownEvent);

        $foreignOrder = $this->createOrder(
            $foreignEvent,
            $this->otherSellerId
        );

        $report = $this->report();

        $this->assertSame(
            [$ownOrder],
            $this->recordIds($report)
        );

        $this->assertNotContains(
            $foreignOrder,
            $this->recordIds($report)
        );

        $this->assertIndicator(
            $report,
            'summary.total',
            1
        );
    }

    public function test_seller_only_receives_own_payments(): void
    {
        $ownEvent = $this->createEvent();

        $foreignEvent = $this->createEvent(
            $this->otherSellerId
        );

        $ownOrder = $this->createPaidOrder($ownEvent);

        $this->createPaidOrder(
            $foreignEvent,
            $this->otherSellerId,
            [
                'quantity' => 5,
                'subtotal' => 50000,
                'fees' => 2500,
                'total' => 52500,
            ]
        );

        $report = $this->report(
            '/api/seller/reports/payments'
        );

        $this->assertSame(
            [$ownOrder],
            $this->recordIds($report)
        );

        $this->assertIndicator(
            $report,
            'summary.totalAmount',
            21000
        );
    }

    public function test_order_linked_to_foreign_event_is_excluded(): void
    {
        $foreignEvent = $this->createEvent(
            $this->otherSellerId
        );

        $this->createPaidOrder(
            $foreignEvent,
            $this->sellerId
        );

        foreach (['orders', 'payments'] as $type) {
            $report = $this->report(
                '/api/seller/reports/' . $type
            );

            $this->assertIndicator(
                $report,
                'summary.total',
                0
            );
        }
    }

    public function test_foreign_order_linked_to_owned_event_is_excluded(): void
    {
        $event = $this->createEvent();

        $this->createPaidOrder(
            $event,
            $this->otherSellerId
        );

        $report = $this->report();

        $this->assertSame([], $report['records']);

        $this->assertIndicator(
            $report,
            'summary.total',
            0
        );
    }

    public function test_missing_event_orders_are_excluded(): void
    {
        $this->createPaidOrder($this->newId());

        $report = $this->report();

        $this->assertIndicator(
            $report,
            'summary.total',
            0
        );
    }

    public function test_invalid_event_id_is_excluded(): void
    {
        $this->createOrder('invalid event id');

        $report = $this->report();

        $this->assertSame([], $report['records']);
    }

    public function test_changed_event_owner_prevents_access(): void
    {
        $event = $this->createEvent();

        $this->createPaidOrder($event);

        $before = $this->report();

        $this->assertIndicator(
            $before,
            'summary.total',
            1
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

        $after = $this->report();

        $this->assertIndicator(
            $after,
            'summary.total',
            0
        );
    }

    public function test_orders_are_classified_by_status(): void
    {
        $event = $this->createEvent();

        foreach ([
            'pending',
            'cancelled',
            'expired',
            'invalid',
        ] as $status) {
            $this->createOrder(
                $event,
                $this->sellerId,
                ['status' => $status]
            );
        }

        $this->createPaidOrder($event);

        $report = $this->report();

        foreach ([
            'pending',
            'paid',
            'cancelled',
            'expired',
            'unknown',
        ] as $status) {
            $this->assertIndicator(
                $report,
                'summary.byStatus.' . $status,
                1
            );
        }

        $this->assertIndicator(
            $report,
            'summary.total',
            5
        );
    }

    public function test_expired_pending_order_is_classified_correctly(): void
    {
        $event = $this->createEvent();

        $orderId = $this->createOrder(
            $event,
            $this->sellerId,
            [
                'expiresAt' => $this->timestamp('-1 hour'),
            ]
        );

        $report = $this->report();

        $this->assertIndicator(
            $report,
            'summary.byStatus.expired',
            1
        );

        $this->assertSame(
            'expired',
            $report['records'][0]['orderStatus']
        );

        $this->assertSame(
            'expired',
            $report['records'][0]['paymentStatus']
        );

        $order = $this->firestore
            ->collection('orders')
            ->document($orderId)
            ->snapshot()
            ->data();

        $this->assertSame(
            'pending',
            $order['status']
        );
    }

    public function test_payments_are_classified_by_status(): void
    {
        $event = $this->createEvent();

        foreach ([
            'pending',
            'cancelled',
            'expired',
            'invalid',
        ] as $status) {
            $this->createOrder(
                $event,
                $this->sellerId,
                ['status' => $status]
            );
        }

        $this->createPaidOrder($event);

        $this->createPaidOrder(
            $event,
            $this->sellerId,
            [],
            false
        );

        $report = $this->report(
            '/api/seller/reports/payments'
        );

        foreach ([
            'confirmed',
            'pending',
            'cancelled',
            'expired',
            'inconsistent',
            'unknown',
        ] as $status) {
            $this->assertIndicator(
                $report,
                'summary.byStatus.' . $status,
                1
            );
        }
    }

    public function test_valid_payment_generates_confirmed_amounts(): void
    {
        $event = $this->createEvent();

        $this->createPaidOrder($event);

        $report = $this->report(
            '/api/seller/reports/payments'
        );

        foreach ([
            'summary.confirmedOrders' => 1,
            'summary.confirmedTicketQuantity' => 2,
            'summary.subtotal' => 20000,
            'summary.fees' => 1000,
            'summary.totalAmount' => 21000,
        ] as $path => $expected) {
            $this->assertIndicator(
                $report,
                $path,
                $expected
            );
        }

        $this->assertSame(
            'confirmed',
            $report['records'][0]['paymentStatus']
        );
    }

    public function test_multiple_confirmed_payments_are_added(): void
    {
        $event = $this->createEvent();

        $this->createPaidOrder($event);

        $this->createPaidOrder(
            $event,
            $this->sellerId,
            [
                'quantity' => 3,
                'subtotal' => 30000,
                'fees' => 1500,
                'total' => 31500,
            ]
        );

        $report = $this->report(
            '/api/seller/reports/payments'
        );

        foreach ([
            'summary.confirmedOrders' => 2,
            'summary.confirmedTicketQuantity' => 5,
            'summary.subtotal' => 50000,
            'summary.fees' => 2500,
            'summary.totalAmount' => 52500,
        ] as $path => $expected) {
            $this->assertIndicator(
                $report,
                $path,
                $expected
            );
        }
    }

    public function test_pending_cancelled_and_expired_orders_do_not_generate_revenue(): void
    {
        $event = $this->createEvent();

        foreach ([
            'pending',
            'cancelled',
            'expired',
        ] as $status) {
            $this->createOrder(
                $event,
                $this->sellerId,
                ['status' => $status]
            );
        }

        $report = $this->report();

        $this->assertIndicator(
            $report,
            'summary.confirmedOrders',
            0
        );

        $this->assertIndicator(
            $report,
            'summary.totalAmount',
            0
        );
    }

    public function test_paid_order_without_payment_reference_is_inconsistent(): void
    {
        $event = $this->createEvent();

        $this->createPaidOrder(
            $event,
            $this->sellerId,
            [],
            false
        );

        $report = $this->report(
            '/api/seller/reports/payments'
        );

        $this->assertIndicator(
            $report,
            'summary.byStatus.inconsistent',
            1
        );

        $this->assertIndicator(
            $report,
            'summary.totalAmount',
            0
        );
    }

    public function test_payment_reference_must_match_order(): void
    {
        $event = $this->createEvent();

        $reference = 'payment-' . $this->newId();

        $this->createPaidOrder(
            $event,
            $this->sellerId,
            ['paymentReference' => $reference],
            false
        );

        $this->createPaymentReference(
            $this->newId(),
            $reference
        );

        $report = $this->report(
            '/api/seller/reports/payments'
        );

        $this->assertIndicator(
            $report,
            'summary.byStatus.inconsistent',
            1
        );

        $this->assertIndicator(
            $report,
            'summary.totalAmount',
            0
        );
    }

    public function test_reference_contents_must_match(): void
    {
        $event = $this->createEvent();

        $reference = 'payment-' . $this->newId();

        $orderId = $this->createPaidOrder(
            $event,
            $this->sellerId,
            ['paymentReference' => $reference],
            false
        );

        $this->createPaymentReference(
            $orderId,
            $reference,
            [
                'paymentReference' => 'different-reference',
            ]
        );

        $report = $this->report(
            '/api/seller/reports/payments'
        );

        $this->assertIndicator(
            $report,
            'summary.byStatus.inconsistent',
            1
        );
    }

    public function test_shared_payment_reference_is_not_counted_twice(): void
    {
        $event = $this->createEvent();

        $reference = 'payment-' . $this->newId();

        $this->createPaidOrder(
            $event,
            $this->sellerId,
            ['paymentReference' => $reference]
        );

        $this->createPaidOrder(
            $event,
            $this->sellerId,
            ['paymentReference' => $reference],
            false
        );

        $report = $this->report(
            '/api/seller/reports/payments'
        );

        foreach ([
            'summary.byStatus.confirmed' => 1,
            'summary.byStatus.inconsistent' => 1,
            'summary.confirmedOrders' => 1,
            'summary.totalAmount' => 21000,
        ] as $path => $expected) {
            $this->assertIndicator(
                $report,
                $path,
                $expected
            );
        }
    }

    public function test_invalid_financial_data_is_excluded(): void
    {
        $event = $this->createEvent();

        $invalidOrders = [
            ['currency' => 'USD'],
            ['subtotal' => -20000],
            ['fees' => -1000],
            ['total' => 999999],
            ['subtotal' => 20000.50],
            ['quantity' => 0],
            ['paidAt' => null],
            ['paidAt' => $this->timestamp('+1 day')],
            ['paymentReference' => 'bad'],
        ];

        foreach ($invalidOrders as $changes) {
            $this->createPaidOrder(
                $event,
                $this->sellerId,
                $changes
            );
        }

        $report = $this->report(
            '/api/seller/reports/payments'
        );

        $this->assertIndicator(
            $report,
            'summary.byStatus.inconsistent',
            count($invalidOrders)
        );

        $this->assertIndicator(
            $report,
            'summary.confirmedOrders',
            0
        );

        $this->assertIndicator(
            $report,
            'summary.totalAmount',
            0
        );
    }

    public function test_non_paid_orders_with_payment_evidence_are_inconsistent(): void
    {
        $event = $this->createEvent();

        foreach ([
            'pending',
            'cancelled',
            'expired',
        ] as $status) {
            $this->createOrder(
                $event,
                $this->sellerId,
                [
                    'status' => $status,
                    'paymentReference' =>
                        'payment-' . $this->newId(),
                    'paidAt' => $this->timestamp(),
                ]
            );
        }

        $report = $this->report(
            '/api/seller/reports/payments'
        );

        $this->assertIndicator(
            $report,
            'summary.byStatus.inconsistent',
            3
        );

        $this->assertIndicator(
            $report,
            'summary.totalAmount',
            0
        );
    }

    public function test_free_order_can_be_confirmed(): void
    {
        $event = $this->createEvent();

        $this->createPaidOrder(
            $event,
            $this->sellerId,
            [
                'subtotal' => 0,
                'fees' => 0,
                'total' => 0,
            ]
        );

        $report = $this->report(
            '/api/seller/reports/payments'
        );

        $this->assertIndicator(
            $report,
            'summary.confirmedOrders',
            1
        );

        $this->assertIndicator(
            $report,
            'summary.totalAmount',
            0
        );
    }

    public function test_orders_can_be_filtered_by_status(): void
    {
        $event = $this->createEvent();

        $pendingOrder = $this->createOrder($event);

        $this->createPaidOrder($event);

        $report = $this->report(
            '/api/seller/reports/orders?status=pending'
        );

        $this->assertSame(
            [$pendingOrder],
            $this->recordIds($report)
        );

        $this->assertSame(
            'pending',
            $report['filters']['status']
        );

        // El resumen conserva todo el alcance autorizado.
        $this->assertIndicator(
            $report,
            'summary.total',
            2
        );

        $this->assertIndicator(
            $report,
            'pagination.matched',
            1
        );
    }

    public function test_payments_can_be_filtered_by_status(): void
    {
        $event = $this->createEvent();

        $confirmedOrder = $this->createPaidOrder($event);

        $this->createOrder($event);

        $this->createPaidOrder(
            $event,
            $this->sellerId,
            [],
            false
        );

        $report = $this->report(
            '/api/seller/reports/payments?status=confirmed'
        );

        $this->assertSame(
            [$confirmedOrder],
            $this->recordIds($report)
        );

        $this->assertIndicator(
            $report,
            'summary.total',
            3
        );

        $this->assertIndicator(
            $report,
            'pagination.matched',
            1
        );
    }

    public function test_filter_without_matches_returns_empty_records(): void
    {
        $event = $this->createEvent();

        $this->createOrder($event);

        $report = $this->report(
            '/api/seller/reports/orders?status=paid'
        );

        $this->assertSame([], $report['records']);

        $this->assertIndicator(
            $report,
            'summary.total',
            1
        );

        $this->assertIndicator(
            $report,
            'pagination.matched',
            0
        );

        $this->assertFalse(
            $report['pagination']['hasMore']
        );

        $this->assertNull(
            $report['pagination']['nextPage']
        );
    }

    public function test_orders_are_paginated_without_duplicates(): void
    {
        $event = $this->createEvent();

        $ids = [];

        for ($index = 1; $index <= 5; $index++) {
            $ids[] = $this->createOrder(
                $event,
                $this->sellerId,
                [],
                $this->prefix . '-order-' . $index
            );
        }

        $first = $this->report(
            '/api/seller/reports/orders?page=1&limit=2'
        );

        $second = $this->report(
            '/api/seller/reports/orders?page=2&limit=2'
        );

        $third = $this->report(
            '/api/seller/reports/orders?page=3&limit=2'
        );

        $this->assertSame(
            array_slice($ids, 0, 2),
            $this->recordIds($first)
        );

        $this->assertSame(
            array_slice($ids, 2, 2),
            $this->recordIds($second)
        );

        $this->assertSame(
            array_slice($ids, 4, 1),
            $this->recordIds($third)
        );

        $this->assertTrue(
            $first['pagination']['hasMore']
        );

        $this->assertSame(
            2,
            $first['pagination']['nextPage']
        );

        $this->assertFalse(
            $third['pagination']['hasMore']
        );

        $this->assertNull(
            $third['pagination']['nextPage']
        );
    }

    public function test_payment_pagination_preserves_summary(): void
    {
        $event = $this->createEvent();

        for ($index = 0; $index < 3; $index++) {
            $this->createPaidOrder($event);
        }

        $report = $this->report(
            '/api/seller/reports/payments?page=1&limit=1'
        );

        $this->assertIndicator(
            $report,
            'count',
            1
        );

        $this->assertIndicator(
            $report,
            'pagination.matched',
            3
        );

        $this->assertIndicator(
            $report,
            'summary.confirmedOrders',
            3
        );

        $this->assertIndicator(
            $report,
            'summary.totalAmount',
            63000
        );
    }

    public function test_page_beyond_results_returns_empty_records(): void
    {
        $event = $this->createEvent();

        $this->createOrder($event);

        $report = $this->report(
            '/api/seller/reports/orders?page=10&limit=2'
        );

        $this->assertSame([], $report['records']);

        $this->assertFalse(
            $report['pagination']['hasMore']
        );

        $this->assertNull(
            $report['pagination']['nextPage']
        );
    }

    public function test_invalid_pagination_is_rejected(): void
    {
        $queries = [
            'page=0',
            'page=-1',
            'page=1001',
            'page=1.5',
            'page=abc',
            'page[]=1',
            'limit=0',
            'limit=51',
            'limit=-1',
            'limit=1.5',
            'limit[]=2',
        ];

        foreach ($queries as $query) {
            $this->getJson(
                '/api/seller/reports/orders?' . $query
            )->assertStatus(422);
        }
    }

    public function test_invalid_status_filters_are_rejected(): void
    {
        foreach ([
            '/api/seller/reports/orders?status=confirmed',
            '/api/seller/reports/payments?status=paid',
            '/api/seller/reports/orders?status=invalid',
            '/api/seller/reports/payments?status[]=confirmed',
            '/api/seller/reports/orders?status=',
        ] as $endpoint) {
            $this->getJson($endpoint)
                ->assertStatus(422);
        }
    }

    public function test_seller_cannot_override_scope(): void
    {
        foreach ([
            'sellerId=' . $this->otherSellerId,
            'role=admin',
            'scope=admin',
            'userId=' . $this->customerId,
        ] as $query) {
            $this->getJson(
                '/api/seller/reports/orders?' . $query
            )->assertStatus(422);

            $this->getJson(
                '/api/seller/reports/payments?' . $query
            )->assertStatus(422);
        }
    }

    public function test_request_body_is_rejected(): void
    {
        $this->json(
            'GET',
            '/api/seller/reports/orders',
            [
                'sellerId' => $this->otherSellerId,
            ]
        )->assertStatus(422);
    }

    public function test_unknown_query_parameters_are_rejected(): void
    {
        $this->getJson(
            '/api/seller/reports/orders?unknown=value'
        )->assertStatus(422);

        $this->authenticate($this->adminId);

        $this->getJson(
            '/api/admin/reports/payments?unknown=value'
        )->assertStatus(422);
    }

    public function test_report_does_not_expose_private_information(): void
    {
        $event = $this->createEvent();

        $this->createPaidOrder(
            $event,
            $this->sellerId,
            [
                'buyer' => [
                    'name' => 'PRIVATE_REPORT_CUSTOMER',
                    'email' => 'private-report@example.com',
                ],
                'paymentReference' =>
                    'PRIVATE-PAYMENT-' . $this->newId(),
                'issuedTicketIds' => [
                    'PRIVATE-TICKET-ID',
                ],
                'qrTokenEncrypted' => 'PRIVATE-QR-TOKEN',
            ]
        );

        foreach (['orders', 'payments'] as $type) {
            $response = $this->getJson(
                '/api/seller/reports/' . $type
            )->assertStatus(200);

            foreach ([
                'PRIVATE_REPORT_CUSTOMER',
                'private-report@example.com',
                'PRIVATE-PAYMENT-',
                'PRIVATE-TICKET-ID',
                'PRIVATE-QR-TOKEN',
                $this->customerId,
            ] as $privateValue) {
                $this->assertStringNotContainsString(
                    $privateValue,
                    $response->getContent()
                );
            }
        }
    }

    public function test_invalid_record_fields_are_not_exposed(): void
    {
        $event = $this->createEvent();

        $this->createOrder(
            $event,
            $this->sellerId,
            [
                'quantity' => -1,
                'currency' => 'USD',
                'subtotal' => 'PRIVATE_INVALID_AMOUNT',
                'fees' => -10,
                'channel' => 'PRIVATE_INVALID_CHANNEL',
            ]
        );

        $report = $this->report();

        $record = $report['records'][0];

        foreach ([
            'quantity',
            'currency',
            'subtotal',
            'fees',
            'channel',
        ] as $field) {
            $this->assertNull($record[$field]);
        }
    }

    public function test_reports_disable_private_cache(): void
    {
        foreach (['orders', 'payments'] as $type) {
            $response = $this->getJson(
                '/api/seller/reports/' . $type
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

    public function test_reports_do_not_modify_documents(): void
    {
        $event = $this->createEvent();

        $orderId = $this->createPaidOrder($event);

        $orderReference = $this->firestore
            ->collection('orders')
            ->document($orderId);

        $before = $orderReference->snapshot()->data();

        $paymentReference = $this->firestore
            ->collection('paymentReferences')
            ->document(
                hash(
                    'sha256',
                    $before['paymentReference']
                )
            );

        $paymentBefore = $paymentReference
            ->snapshot()
            ->data();

        $this->report();

        $this->report(
            '/api/seller/reports/payments'
        );

        $this->assertEquals(
            $before,
            $orderReference->snapshot()->data()
        );

        $this->assertEquals(
            $paymentBefore,
            $paymentReference->snapshot()->data()
        );
    }

    public function test_report_totals_match_seller_dashboard(): void
    {
        $event = $this->createEvent();

        $this->createPaidOrder($event);

        $this->createOrder($event);

        $this->createPaidOrder(
            $event,
            $this->sellerId,
            [],
            false
        );

        $dashboard = $this->getJson(
            '/api/seller/dashboard'
        )->assertStatus(200)
            ->json('dashboard.sales');

        $orders = $this->report();

        $payments = $this->report(
            '/api/seller/reports/payments'
        );

        foreach ([$orders, $payments] as $report) {
            $summary = $report['summary'];

            $this->assertSame(
                $dashboard['totalOrders'],
                $summary['total']
            );

            $this->assertSame(
                $dashboard['confirmedOrders'],
                $summary['confirmedOrders']
            );

            $this->assertSame(
                $dashboard['confirmedTicketQuantity'],
                $summary['confirmedTicketQuantity']
            );

            $this->assertSame(
                $dashboard['total'],
                $summary['totalAmount']
            );
        }
    }

    public function test_report_limit_returns_service_unavailable(): void
    {
        $service = Mockery::mock(
            SalesReportService::class
        );

        $service->shouldReceive('orders')
            ->once()
            ->andThrow(
                new OverflowException(
                    'Limite de consulta.'
                )
            );

        $this->app->instance(
            SalesReportService::class,
            $service
        );

        $this->getJson('/api/seller/reports/orders')
            ->assertStatus(503)
            ->assertJsonMissingPath('report');
    }

    public function test_internal_errors_are_not_exposed(): void
    {
        $service = Mockery::mock(
            SalesReportService::class
        );

        $service->shouldReceive('payments')
            ->once()
            ->andThrow(
                new RuntimeException(
                    'PRIVATE_REPORT_INTERNAL_ERROR'
                )
            );

        $this->app->instance(
            SalesReportService::class,
            $service
        );

        $response = $this->getJson(
            '/api/seller/reports/payments'
        )->assertStatus(500)
            ->assertJsonMissingPath('report');

        $this->assertStringNotContainsString(
            'PRIVATE_REPORT_INTERNAL_ERROR',
            $response->getContent()
        );
    }
}