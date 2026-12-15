<?php

namespace Tests\Feature;

use App\Services\DashboardReportService;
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

class AdminDashboardControllerTest extends TestCase
{
    private FirestoreClient $firestore;

    private array $documents = [];

    private string $prefix;

    private string $adminId;

    private string $sellerId;

    private string $customerId;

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

        $this->prefix = 'dashboard-test-' .
            bin2hex(random_bytes(8));

        $this->adminId = $this->createUser('admin');

        $this->sellerId = $this->createUser('seller');

        $this->customerId = $this->createUser('customer');

        $this->authenticate($this->adminId);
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

    /**
     * Preparar fechas de prueba.
     */
    private function timestamp(
        string $modifier = 'now'
    ): Timestamp {
        return new Timestamp(
            new DateTimeImmutable($modifier)
        );
    }

    /**
     * Generar identificadores independientes.
     */
    private function newId(): string
    {
        return $this->prefix . '-' .
            bin2hex(random_bytes(6));
    }

    /**
     * Crear documentos y conservar sus referencias
     * para eliminarlos al finalizar la prueba.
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
            ->with('dashboard-test-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(
            Auth::class,
            $auth
        );

        $this->withToken(
            'dashboard-test-token'
        );
    }

    private function dashboard(): array
    {
        return $this->getJson(
            '/api/admin/dashboard'
        )
            ->assertStatus(200)
            ->json('dashboard');
    }

    /**
     * Crear un evento de prueba.
     */
    private function createEvent(
        array $changes = []
    ): string {
        return $this->createDocument(
            'events',
            array_merge([
                'name' => 'Evento de prueba',
                'sellerId' => $this->sellerId,
                'status' => 'published',
                'visibility' => 'public',
                'timezone' => 'America/Mexico_City',
                'date' => $this->timestamp('+10 days'),
                'endAt' => $this->timestamp('+11 days'),
                'createdAt' => $this->timestamp(),
                'updatedAt' => $this->timestamp(),
            ], $changes)
        );
    }

    /**
     * Crear un pedido sin confirmar el pago.
     */
    private function createOrder(
        array $changes = []
    ): string {
        $eventId = $changes['eventId']
            ?? $this->createEvent();

        return $this->createDocument(
            'orders',
            array_merge([
                'eventId' => $eventId,
                'sellerId' => $this->sellerId,
                'userId' => $this->customerId,
                'status' => 'pending',
                'currency' => 'MXN',
                'quantity' => 2,
                'subtotal' => 20000,
                'fees' => 1000,
                'total' => 21000,
                'createdAt' => $this->timestamp('-5 minutes'),
                'expiresAt' => $this->timestamp('+5 minutes'),
                'updatedAt' => $this->timestamp(),
            ], $changes)
        );
    }

    /**
     * Crear una referencia interna de pago.
     */
    private function createPaymentReference(
        string $orderId,
        string $paymentReference,
        array $changes = []
    ): void {
        $this->createDocument(
            'paymentReferences',
            array_merge([
                'orderId' => $orderId,
                'paymentReference' => $paymentReference,
                'createdAt' => $this->timestamp(),
            ], $changes),
            hash('sha256', $paymentReference)
        );
    }

    /**
     * Preparar un pedido registrado como pagado.
     */
    private function createPaidOrder(
        array $changes = [],
        bool $createReference = true
    ): string {
        $reference = $changes['paymentReference']
            ?? 'payment-' . $this->newId();

        $orderId = $this->createOrder(
            array_merge([
                'status' => 'paid',
                'paymentReference' => $reference,
                'paidAt' => $this->timestamp('-1 minute'),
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
     * Crear una incidencia de soporte.
     */
    private function createIncident(
        array $changes = []
    ): string {
        return $this->createDocument(
            'support_requests',
            array_merge([
                'userId' => $this->customerId,
                'category' => 'purchases',
                'description' =>
                    'Solicitud de soporte creada para pruebas.',
                'orderId' => null,
                'status' => 'pending',
                'createdAt' => $this->timestamp(),
                'updatedAt' => $this->timestamp(),
            ], $changes)
        );
    }

    /**
     * Comprobar el incremento de un indicador.
     */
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

    public function test_guest_cannot_access_dashboard(): void
    {
        $this->withHeaders([
            'Authorization' => '',
        ]);

        $this->getJson('/api/admin/dashboard')
            ->assertStatus(401);
    }

    public function test_customer_cannot_access_dashboard(): void
    {
        $this->authenticate($this->customerId);

        $this->getJson('/api/admin/dashboard')
            ->assertStatus(403);
    }

    public function test_seller_cannot_access_dashboard(): void
    {
        $this->authenticate($this->sellerId);

        $this->getJson('/api/admin/dashboard')
            ->assertStatus(403);
    }

    public function test_staff_cannot_access_dashboard(): void
    {
        $staffId = $this->createUser('staff');

        $this->authenticate($staffId);

        $this->getJson('/api/admin/dashboard')
            ->assertStatus(403);
    }

    public function test_suspended_admin_cannot_access(): void
    {
        $adminId = $this->createUser(
            'admin',
            'suspended'
        );

        $this->authenticate($adminId);

        $this->getJson('/api/admin/dashboard')
            ->assertStatus(403);
    }

    public function test_inactive_admin_cannot_access(): void
    {
        $adminId = $this->createUser(
            'admin',
            'inactive'
        );

        $this->authenticate($adminId);

        $this->getJson('/api/admin/dashboard')
            ->assertStatus(403);
    }

    public function test_disabled_firebase_admin_cannot_access(): void
    {
        $this->authenticate(
            $this->adminId,
            disabled: true
        );

        $this->getJson('/api/admin/dashboard')
            ->assertStatus(403);
    }

    public function test_unverified_admin_cannot_access(): void
    {
        $this->authenticate(
            $this->adminId,
            emailVerified: false
        );

        $this->getJson('/api/admin/dashboard')
            ->assertStatus(403);
    }

    public function test_admin_can_access_dashboard(): void
    {
        $this->getJson('/api/admin/dashboard')
            ->assertStatus(200)
            ->assertJsonPath(
                'dashboard.scope',
                'admin'
            )
            ->assertJsonPath(
                'dashboard.sales.currency',
                'MXN'
            )
            ->assertJsonPath(
                'dashboard.paymentVerification.source',
                'internal_records'
            )
            ->assertJsonPath(
                'dashboard.paymentVerification.providerReconciled',
                false
            )
            ->assertJsonStructure([
                'message',
                'dashboard' => [
                    'generatedAt',
                    'scope',
                    'events',
                    'sales',
                    'incidents',
                    'paymentVerification',
                ],
            ]);
    }

    public function test_unknown_query_parameters_are_rejected(): void
    {
        $this->getJson(
            '/api/admin/dashboard?unknown=value'
        )->assertStatus(422);
    }

    public function test_dashboard_cannot_override_seller_scope(): void
    {
        $this->getJson(
            '/api/admin/dashboard?sellerId=' .
            $this->sellerId
        )->assertStatus(422);
    }

    public function test_events_are_counted_by_status(): void
    {
        $before = $this->dashboard();

        $this->createEvent([
            'status' => 'draft',
        ]);

        $this->createEvent([
            'status' => 'published',
        ]);

        $this->createEvent([
            'status' => 'unpublished',
        ]);

        $after = $this->dashboard();

        $this->assertIncrease(
            $before,
            $after,
            'events.total',
            3
        );

        foreach ([
            'draft',
            'published',
            'unpublished',
        ] as $status) {
            $this->assertIncrease(
                $before,
                $after,
                'events.byStatus.' . $status,
                1
            );
        }
    }

    public function test_published_events_are_classified_by_period(): void
    {
        $before = $this->dashboard();

        $this->createEvent();

        $this->createEvent([
            'date' => $this->timestamp('-1 hour'),
            'endAt' => $this->timestamp('+1 hour'),
        ]);

        $this->createEvent([
            'date' => $this->timestamp('-2 days'),
            'endAt' => $this->timestamp('-1 day'),
        ]);

        $after = $this->dashboard();

        foreach ([
            'upcoming',
            'ongoing',
            'past',
        ] as $period) {
            $this->assertIncrease(
                $before,
                $after,
                'events.publishedByPeriod.' . $period,
                1
            );
        }
    }

    public function test_invalid_event_status_is_reported_as_unknown(): void
    {
        $before = $this->dashboard();

        $this->createEvent([
            'status' => 'invalid',
        ]);

        $after = $this->dashboard();

        $this->assertIncrease(
            $before,
            $after,
            'events.byStatus.unknown',
            1
        );
    }

    public function test_invalid_event_dates_are_reported_as_unknown(): void
    {
        $before = $this->dashboard();

        $this->createEvent([
            'date' => null,
        ]);

        $this->createEvent([
            'date' => $this->timestamp('+2 days'),
            'endAt' => $this->timestamp('+1 day'),
        ]);

        $after = $this->dashboard();

        $this->assertIncrease(
            $before,
            $after,
            'events.publishedByPeriod.unknown',
            2
        );
    }

    public function test_draft_event_is_not_classified_as_published(): void
    {
        $before = $this->dashboard();

        $this->createEvent([
            'status' => 'draft',
        ]);

        $after = $this->dashboard();

        $this->assertSame(
            $before['events']['publishedByPeriod'],
            $after['events']['publishedByPeriod']
        );
    }

    public function test_orders_are_counted_by_status(): void
    {
        $before = $this->dashboard();

        foreach ([
            'pending',
            'cancelled',
            'expired',
            'invalid',
        ] as $status) {
            $this->createOrder([
                'status' => $status,
            ]);
        }

        $after = $this->dashboard();

        $this->assertIncrease(
            $before,
            $after,
            'sales.totalOrders',
            4
        );

        foreach ([
            'pending',
            'cancelled',
            'expired',
            'unknown',
        ] as $status) {
            $this->assertIncrease(
                $before,
                $after,
                'sales.ordersByStatus.' . $status,
                1
            );
        }
    }

    public function test_expired_pending_order_is_classified_as_expired(): void
    {
        $before = $this->dashboard();

        $orderId = $this->createOrder([
            'expiresAt' => $this->timestamp('-1 hour'),
        ]);

        $after = $this->dashboard();

        $this->assertIncrease(
            $before,
            $after,
            'sales.ordersByStatus.expired',
            1
        );

        $this->assertIncrease(
            $before,
            $after,
            'sales.ordersByStatus.pending',
            0
        );

        // La consulta no debe modificar el pedido.
        $snapshot = $this->firestore
            ->collection('orders')
            ->document($orderId)
            ->snapshot();

        $this->assertSame(
            'pending',
            $snapshot->data()['status']
        );
    }

    public function test_valid_paid_order_increases_sales(): void
    {
        $before = $this->dashboard();

        $this->createPaidOrder();

        $after = $this->dashboard();

        foreach ([
            'sales.totalOrders' => 1,
            'sales.ordersByStatus.paid' => 1,
            'sales.confirmedOrders' => 1,
            'sales.confirmedTicketQuantity' => 2,
            'sales.subtotal' => 20000,
            'sales.fees' => 1000,
            'sales.total' => 21000,
        ] as $path => $expected) {
            $this->assertIncrease(
                $before,
                $after,
                $path,
                $expected
            );
        }
    }

    public function test_multiple_paid_orders_are_added_correctly(): void
    {
        $before = $this->dashboard();

        $this->createPaidOrder();

        $this->createPaidOrder([
            'quantity' => 3,
            'subtotal' => 30000,
            'fees' => 1500,
            'total' => 31500,
        ]);

        $after = $this->dashboard();

        foreach ([
            'sales.confirmedOrders' => 2,
            'sales.confirmedTicketQuantity' => 5,
            'sales.subtotal' => 50000,
            'sales.fees' => 2500,
            'sales.total' => 52500,
        ] as $path => $expected) {
            $this->assertIncrease(
                $before,
                $after,
                $path,
                $expected
            );
        }
    }

    public function test_pending_orders_do_not_generate_sales(): void
    {
        $before = $this->dashboard();

        $this->createOrder();

        $after = $this->dashboard();

        $this->assertIncrease(
            $before,
            $after,
            'sales.confirmedOrders',
            0
        );

        $this->assertIncrease(
            $before,
            $after,
            'sales.total',
            0
        );
    }

    public function test_cancelled_and_expired_orders_do_not_generate_sales(): void
    {
        $before = $this->dashboard();

        $this->createOrder([
            'status' => 'cancelled',
        ]);

        $this->createOrder([
            'status' => 'expired',
        ]);

        $after = $this->dashboard();

        $this->assertIncrease(
            $before,
            $after,
            'sales.confirmedOrders',
            0
        );

        $this->assertIncrease(
            $before,
            $after,
            'sales.total',
            0
        );
    }

    /**
     * Verificar pedidos pagados inconsistentes.
     */
    private function assertInconsistentPaidOrder(
        array $changes,
        bool $createReference = true
    ): void {
        $before = $this->dashboard();

        $this->createPaidOrder(
            $changes,
            $createReference
        );

        $after = $this->dashboard();

        $this->assertIncrease(
            $before,
            $after,
            'sales.ordersByStatus.paid',
            1
        );

        $this->assertIncrease(
            $before,
            $after,
            'sales.inconsistentPaidOrders',
            1
        );

        $this->assertIncrease(
            $before,
            $after,
            'sales.confirmedOrders',
            0
        );

        $this->assertIncrease(
            $before,
            $after,
            'sales.total',
            0
        );
    }

    public function test_paid_order_without_reference_is_excluded(): void
    {
        $this->assertInconsistentPaidOrder(
            [],
            false
        );
    }

    public function test_paid_order_without_payment_date_is_excluded(): void
    {
        $this->assertInconsistentPaidOrder([
            'paidAt' => null,
        ]);
    }

    public function test_future_payment_date_is_excluded(): void
    {
        $this->assertInconsistentPaidOrder([
            'paidAt' => $this->timestamp('+1 day'),
        ]);
    }

    public function test_paid_order_with_wrong_currency_is_excluded(): void
    {
        $this->assertInconsistentPaidOrder([
            'currency' => 'USD',
        ]);
    }

    public function test_paid_order_with_wrong_total_is_excluded(): void
    {
        $this->assertInconsistentPaidOrder([
            'total' => 50000,
        ]);
    }

    public function test_negative_amount_is_excluded(): void
    {
        $this->assertInconsistentPaidOrder([
            'subtotal' => -20000,
        ]);
    }

    public function test_decimal_amount_is_excluded(): void
    {
        $this->assertInconsistentPaidOrder([
            'subtotal' => 20000.50,
        ]);
    }

    public function test_invalid_quantity_is_excluded(): void
    {
        $this->assertInconsistentPaidOrder([
            'quantity' => 0,
        ]);
    }

    public function test_invalid_payment_reference_is_excluded(): void
    {
        $this->assertInconsistentPaidOrder([
            'paymentReference' => 'bad',
        ]);
    }

    public function test_payment_reference_must_belong_to_order(): void
    {
        $before = $this->dashboard();

        $reference = 'payment-' . $this->newId();

        $this->createPaidOrder([
            'paymentReference' => $reference,
        ], false);

        $this->createPaymentReference(
            'another-order',
            $reference
        );

        $after = $this->dashboard();

        $this->assertIncrease(
            $before,
            $after,
            'sales.inconsistentPaidOrders',
            1
        );

        $this->assertIncrease(
            $before,
            $after,
            'sales.total',
            0
        );
    }

    public function test_payment_reference_contents_must_match(): void
    {
        $before = $this->dashboard();

        $reference = 'payment-' . $this->newId();

        $orderId = $this->createPaidOrder([
            'paymentReference' => $reference,
        ], false);

        $this->createPaymentReference(
            $orderId,
            $reference,
            [
                'paymentReference' =>
                    'different-reference',
            ]
        );

        $after = $this->dashboard();

        $this->assertIncrease(
            $before,
            $after,
            'sales.inconsistentPaidOrders',
            1
        );

        $this->assertIncrease(
            $before,
            $after,
            'sales.total',
            0
        );
    }

    public function test_shared_payment_reference_is_not_counted_twice(): void
    {
        $before = $this->dashboard();

        $reference = 'payment-' . $this->newId();

        $this->createPaidOrder([
            'paymentReference' => $reference,
        ]);

        $this->createPaidOrder([
            'paymentReference' => $reference,
        ], false);

        $after = $this->dashboard();

        foreach ([
            'sales.ordersByStatus.paid' => 2,
            'sales.confirmedOrders' => 1,
            'sales.inconsistentPaidOrders' => 1,
            'sales.total' => 21000,
        ] as $path => $expected) {
            $this->assertIncrease(
                $before,
                $after,
                $path,
                $expected
            );
        }
    }

    public function test_free_paid_order_is_counted_without_revenue(): void
    {
        $before = $this->dashboard();

        $this->createPaidOrder([
            'subtotal' => 0,
            'fees' => 0,
            'total' => 0,
        ]);

        $after = $this->dashboard();

        $this->assertIncrease(
            $before,
            $after,
            'sales.confirmedOrders',
            1
        );

        $this->assertIncrease(
            $before,
            $after,
            'sales.total',
            0
        );
    }

    public function test_incidents_are_counted_by_status(): void
    {
        $before = $this->dashboard();

        foreach ([
            'pending',
            'in_progress',
            'resolved',
            'closed',
        ] as $status) {
            $this->createIncident([
                'status' => $status,
            ]);
        }

        $after = $this->dashboard();

        foreach ([
            'incidents.total' => 4,
            'incidents.open' => 2,
            'incidents.completed' => 2,
            'incidents.byStatus.pending' => 1,
            'incidents.byStatus.in_progress' => 1,
            'incidents.byStatus.resolved' => 1,
            'incidents.byStatus.closed' => 1,
        ] as $path => $expected) {
            $this->assertIncrease(
                $before,
                $after,
                $path,
                $expected
            );
        }
    }

    public function test_incidents_are_counted_by_category(): void
    {
        $before = $this->dashboard();

        $categories = [
            'purchases',
            'payments',
            'tickets',
            'account',
            'other',
        ];

        foreach ($categories as $category) {
            $this->createIncident([
                'category' => $category,
            ]);
        }

        $after = $this->dashboard();

        foreach ($categories as $category) {
            $this->assertIncrease(
                $before,
                $after,
                'incidents.byCategory.' . $category,
                1
            );
        }
    }

    public function test_unknown_incident_status_is_reported(): void
    {
        $before = $this->dashboard();

        $this->createIncident([
            'status' => 'invalid',
        ]);

        $after = $this->dashboard();

        $this->assertIncrease(
            $before,
            $after,
            'incidents.byStatus.unknown',
            1
        );

        $this->assertIncrease(
            $before,
            $after,
            'incidents.open',
            0
        );

        $this->assertIncrease(
            $before,
            $after,
            'incidents.completed',
            0
        );
    }

    public function test_unknown_incident_category_is_reported(): void
    {
        $before = $this->dashboard();

        $this->createIncident([
            'category' => 'invalid',
        ]);

        $after = $this->dashboard();

        $this->assertIncrease(
            $before,
            $after,
            'incidents.byCategory.unknown',
            1
        );
    }

    public function test_dashboard_does_not_expose_private_information(): void
    {
        $this->createPaidOrder([
            'buyer' => [
                'email' => 'private-dashboard@example.com',
                'name' => 'Private Dashboard Customer',
            ],
            'paymentReference' =>
                'private-payment-' . $this->newId(),
        ]);

        $this->createIncident([
            'description' =>
                'PRIVATE_DASHBOARD_DESCRIPTION_TEST',
        ]);

        $response = $this->getJson(
            '/api/admin/dashboard'
        )->assertStatus(200);

        $content = $response->getContent();

        foreach ([
            'private-dashboard@example.com',
            'Private Dashboard Customer',
            'private-payment-',
            'PRIVATE_DASHBOARD_DESCRIPTION_TEST',
            $this->customerId,
        ] as $privateValue) {
            $this->assertStringNotContainsString(
                $privateValue,
                $content
            );
        }
    }

    public function test_dashboard_response_disables_cache(): void
    {
        $response = $this->getJson(
            '/api/admin/dashboard'
        )->assertStatus(200);

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get('Cache-Control')
        );

        $this->assertStringContainsString(
            'private',
            $response->headers->get('Cache-Control')
        );
    }

    public function test_dashboard_queries_do_not_modify_documents(): void
    {
        $eventId = $this->createEvent();

        $orderId = $this->createPaidOrder([
            'eventId' => $eventId,
        ]);

        $incidentId = $this->createIncident([
            'orderId' => $orderId,
        ]);

        $references = [
            $this->firestore
                ->collection('events')
                ->document($eventId),

            $this->firestore
                ->collection('orders')
                ->document($orderId),

            $this->firestore
                ->collection('support_requests')
                ->document($incidentId),
        ];

        $before = [];

        foreach ($references as $reference) {
            $before[] = $reference
                ->snapshot()
                ->data();
        }

        $this->dashboard();

        foreach ($references as $index => $reference) {
            $this->assertEquals(
                $before[$index],
                $reference->snapshot()->data()
            );
        }
    }

    public function test_report_limit_returns_service_unavailable(): void
    {
        $reports = Mockery::mock(
            DashboardReportService::class
        );

        $reports->shouldReceive(
            'administrativeSummary'
        )->once()
            ->andThrow(
                new OverflowException(
                    'Limite de consulta.'
                )
            );

        $this->app->instance(
            DashboardReportService::class,
            $reports
        );

        $this->getJson('/api/admin/dashboard')
            ->assertStatus(503)
            ->assertJsonMissingPath('dashboard');
    }

    public function test_report_failure_does_not_expose_internal_error(): void
    {
        $reports = Mockery::mock(
            DashboardReportService::class
        );

        $reports->shouldReceive(
            'administrativeSummary'
        )->once()
            ->andThrow(
                new RuntimeException(
                    'PRIVATE_INTERNAL_ERROR_TEST'
                )
            );

        $this->app->instance(
            DashboardReportService::class,
            $reports
        );

        $response = $this->getJson(
            '/api/admin/dashboard'
        )->assertStatus(500)
            ->assertJsonMissingPath('dashboard');

        $this->assertStringNotContainsString(
            'PRIVATE_INTERNAL_ERROR_TEST',
            $response->getContent()
        );
    }
}