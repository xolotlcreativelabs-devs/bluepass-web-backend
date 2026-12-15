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

class SellerDashboardControllerTest extends TestCase
{
    private FirestoreClient $firestore;

    private array $documents = [];

    private string $prefix;

    private string $sellerId;

    private string $otherSellerId;

    private string $customerId;

    private string $adminId;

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

        $this->prefix = 'seller-dashboard-test-' .
            bin2hex(random_bytes(8));

        $this->sellerId = $this->createUser('seller');

        $this->otherSellerId = $this->createUser('seller');

        $this->customerId = $this->createUser('customer');

        $this->adminId = $this->createUser('admin');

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
     * Crear documentos independientes de otras pruebas.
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
            ->with('seller-dashboard-test-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(
            Auth::class,
            $auth
        );

        $this->withToken(
            'seller-dashboard-test-token'
        );
    }

    /**
     * Consultar el resumen del vendedor autenticado.
     */
    private function dashboard(): array
    {
        return $this->getJson(
            '/api/seller/dashboard'
        )
            ->assertStatus(200)
            ->json('dashboard');
    }

    /**
     * Crear un evento asociado a un vendedor.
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
     * Crear un pedido asociado a un evento.
     */
    private function createOrder(
        string $eventId,
        ?string $sellerId = null,
        array $changes = []
    ): string {
        return $this->createDocument(
            'orders',
            array_merge([
                'eventId' => $eventId,
                'sellerId' => $sellerId ?? $this->sellerId,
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
     * Registrar una referencia interna de pago.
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
     * Crear un pedido registrado como pagado.
     */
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

    private function createIncident(
        ?string $orderId = null
    ): string {
        return $this->createDocument(
            'support_requests',
            [
                'userId' => $this->customerId,
                'category' => 'payments',
                'description' =>
                    'PRIVATE_SELLER_SUPPORT_DESCRIPTION',
                'orderId' => $orderId,
                'status' => 'pending',
                'createdAt' => $this->timestamp(),
                'updatedAt' => $this->timestamp(),
            ]
        );
    }

    /**
     * Comprobar un indicador concreto.
     */
    private function assertIndicator(
        array $dashboard,
        string $path,
        int $expected
    ): void {
        $this->assertSame(
            $expected,
            data_get($dashboard, $path),
            'Indicador incorrecto: ' . $path
        );
    }

    public function test_guest_cannot_access_seller_dashboard(): void
    {
        $this->withHeaders([
            'Authorization' => '',
        ]);

        $this->getJson('/api/seller/dashboard')
            ->assertStatus(401);
    }

    public function test_customer_cannot_access_seller_dashboard(): void
    {
        $this->authenticate($this->customerId);

        $this->getJson('/api/seller/dashboard')
            ->assertStatus(403);
    }

    public function test_admin_cannot_access_seller_dashboard(): void
    {
        $this->authenticate($this->adminId);

        $this->getJson('/api/seller/dashboard')
            ->assertStatus(403);
    }

    public function test_staff_cannot_access_seller_dashboard(): void
    {
        $staffId = $this->createUser('staff');

        $this->authenticate($staffId);

        $this->getJson('/api/seller/dashboard')
            ->assertStatus(403);
    }

    public function test_suspended_seller_cannot_access(): void
    {
        $sellerId = $this->createUser(
            'seller',
            'suspended'
        );

        $this->authenticate($sellerId);

        $this->getJson('/api/seller/dashboard')
            ->assertStatus(403);
    }

    public function test_inactive_seller_cannot_access(): void
    {
        $sellerId = $this->createUser(
            'seller',
            'inactive'
        );

        $this->authenticate($sellerId);

        $this->getJson('/api/seller/dashboard')
            ->assertStatus(403);
    }

    public function test_disabled_firebase_seller_cannot_access(): void
    {
        $this->authenticate(
            $this->sellerId,
            disabled: true
        );

        $this->getJson('/api/seller/dashboard')
            ->assertStatus(403);
    }

    public function test_unverified_seller_cannot_access(): void
    {
        $this->authenticate(
            $this->sellerId,
            emailVerified: false
        );

        $this->getJson('/api/seller/dashboard')
            ->assertStatus(403);
    }

    public function test_active_seller_can_access_dashboard(): void
    {
        $this->getJson('/api/seller/dashboard')
            ->assertStatus(200)
            ->assertJsonPath(
                'dashboard.scope',
                'seller'
            )
            ->assertJsonPath(
                'dashboard.sellerId',
                $this->sellerId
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
                    'sellerId',
                    'events',
                    'sales',
                    'paymentVerification',
                ],
            ]);
    }

    public function test_seller_cannot_override_owner_parameter(): void
    {
        $this->getJson(
            '/api/seller/dashboard?sellerId=' .
            $this->otherSellerId
        )->assertStatus(422);
    }

    public function test_seller_cannot_override_role_parameter(): void
    {
        $this->getJson(
            '/api/seller/dashboard?role=admin'
        )->assertStatus(422);
    }

    public function test_unknown_query_parameters_are_rejected(): void
    {
        $this->getJson(
            '/api/seller/dashboard?unknown=value'
        )->assertStatus(422);
    }

    public function test_query_body_cannot_override_scope(): void
    {
        $this->json(
            'GET',
            '/api/seller/dashboard',
            [
                'sellerId' => $this->otherSellerId,
            ]
        )->assertStatus(422);
    }

    public function test_seller_without_events_receives_zero_indicators(): void
    {
        $otherEvent = $this->createEvent(
            $this->otherSellerId
        );

        $this->createPaidOrder(
            $otherEvent,
            $this->otherSellerId
        );

        $dashboard = $this->dashboard();

        foreach ([
            'events.total',
            'sales.totalOrders',
            'sales.confirmedOrders',
            'sales.confirmedTicketQuantity',
            'sales.subtotal',
            'sales.fees',
            'sales.total',
        ] as $path) {
            $this->assertIndicator(
                $dashboard,
                $path,
                0
            );
        }
    }

    public function test_seller_only_counts_owned_events(): void
    {
        $this->createEvent();

        $this->createEvent();

        $this->createEvent(
            $this->otherSellerId
        );

        $this->createEvent(
            $this->otherSellerId
        );

        $dashboard = $this->dashboard();

        $this->assertIndicator(
            $dashboard,
            'events.total',
            2
        );

        $this->assertIndicator(
            $dashboard,
            'events.byStatus.published',
            2
        );
    }

    public function test_owned_events_are_counted_by_status(): void
    {
        foreach ([
            'draft',
            'published',
            'unpublished',
        ] as $status) {
            $this->createEvent(
                $this->sellerId,
                ['status' => $status]
            );

            $this->createEvent(
                $this->otherSellerId,
                ['status' => $status]
            );
        }

        $dashboard = $this->dashboard();

        $this->assertIndicator(
            $dashboard,
            'events.total',
            3
        );

        foreach ([
            'draft',
            'published',
            'unpublished',
        ] as $status) {
            $this->assertIndicator(
                $dashboard,
                'events.byStatus.' . $status,
                1
            );
        }
    }

    public function test_owned_events_are_classified_by_period(): void
    {
        $this->createEvent();

        $this->createEvent(
            $this->sellerId,
            [
                'date' => $this->timestamp('-1 hour'),
                'endAt' => $this->timestamp('+1 hour'),
            ]
        );

        $this->createEvent(
            $this->sellerId,
            [
                'date' => $this->timestamp('-2 days'),
                'endAt' => $this->timestamp('-1 day'),
            ]
        );

        $this->createEvent(
            $this->otherSellerId
        );

        $dashboard = $this->dashboard();

        foreach ([
            'upcoming',
            'ongoing',
            'past',
        ] as $period) {
            $this->assertIndicator(
                $dashboard,
                'events.publishedByPeriod.' . $period,
                1
            );
        }
    }

    public function test_invalid_owned_event_status_is_unknown(): void
    {
        $this->createEvent(
            $this->sellerId,
            ['status' => 'invalid']
        );

        $dashboard = $this->dashboard();

        $this->assertIndicator(
            $dashboard,
            'events.byStatus.unknown',
            1
        );
    }

    public function test_event_without_owner_is_not_counted(): void
    {
        $this->createEvent(
            $this->sellerId,
            ['sellerId' => null]
        );

        $dashboard = $this->dashboard();

        $this->assertIndicator(
            $dashboard,
            'events.total',
            0
        );
    }

    public function test_seller_only_counts_owned_orders(): void
    {
        $ownedEvent = $this->createEvent();

        $otherEvent = $this->createEvent(
            $this->otherSellerId
        );

        $this->createOrder($ownedEvent);

        $this->createOrder($ownedEvent);

        $this->createOrder(
            $otherEvent,
            $this->otherSellerId
        );

        $dashboard = $this->dashboard();

        $this->assertIndicator(
            $dashboard,
            'sales.totalOrders',
            2
        );

        $this->assertIndicator(
            $dashboard,
            'sales.ordersByStatus.pending',
            2
        );
    }

    public function test_order_claiming_seller_but_linked_to_foreign_event_is_excluded(): void
    {
        $this->createEvent();

        $foreignEvent = $this->createEvent(
            $this->otherSellerId
        );

        $this->createPaidOrder(
            $foreignEvent,
            $this->sellerId
        );

        $dashboard = $this->dashboard();

        foreach ([
            'sales.totalOrders',
            'sales.confirmedOrders',
            'sales.total',
        ] as $path) {
            $this->assertIndicator(
                $dashboard,
                $path,
                0
            );
        }
    }

    public function test_foreign_order_linked_to_owned_event_is_excluded(): void
    {
        $ownedEvent = $this->createEvent();

        $this->createPaidOrder(
            $ownedEvent,
            $this->otherSellerId
        );

        $dashboard = $this->dashboard();

        $this->assertIndicator(
            $dashboard,
            'sales.totalOrders',
            0
        );

        $this->assertIndicator(
            $dashboard,
            'sales.total',
            0
        );
    }

    public function test_order_linked_to_missing_event_is_excluded(): void
    {
        $this->createEvent();

        $this->createPaidOrder(
            $this->newId()
        );

        $dashboard = $this->dashboard();

        $this->assertIndicator(
            $dashboard,
            'sales.totalOrders',
            0
        );
    }

    public function test_order_with_invalid_event_id_is_excluded(): void
    {
        $this->createEvent();

        $this->createOrder(
            'invalid event identifier'
        );

        $dashboard = $this->dashboard();

        $this->assertIndicator(
            $dashboard,
            'sales.totalOrders',
            0
        );
    }

    public function test_order_without_event_id_is_excluded(): void
    {
        $eventId = $this->createEvent();

        $this->createOrder(
            $eventId,
            $this->sellerId,
            ['eventId' => null]
        );

        $dashboard = $this->dashboard();

        $this->assertIndicator(
            $dashboard,
            'sales.totalOrders',
            0
        );
    }

    public function test_order_without_seller_id_is_excluded(): void
    {
        $eventId = $this->createEvent();

        $this->createOrder(
            $eventId,
            $this->sellerId,
            ['sellerId' => null]
        );

        $dashboard = $this->dashboard();

        $this->assertIndicator(
            $dashboard,
            'sales.totalOrders',
            0
        );
    }

    public function test_seller_only_receives_own_confirmed_sales(): void
    {
        $ownedEvent = $this->createEvent();

        $foreignEvent = $this->createEvent(
            $this->otherSellerId
        );

        $this->createPaidOrder($ownedEvent);

        $this->createPaidOrder(
            $foreignEvent,
            $this->otherSellerId,
            [
                'quantity' => 10,
                'subtotal' => 100000,
                'fees' => 5000,
                'total' => 105000,
            ]
        );

        $dashboard = $this->dashboard();

        foreach ([
            'sales.totalOrders' => 1,
            'sales.confirmedOrders' => 1,
            'sales.confirmedTicketQuantity' => 2,
            'sales.subtotal' => 20000,
            'sales.fees' => 1000,
            'sales.total' => 21000,
        ] as $path => $expected) {
            $this->assertIndicator(
                $dashboard,
                $path,
                $expected
            );
        }
    }

    public function test_sales_from_multiple_owned_events_are_added(): void
    {
        $firstEvent = $this->createEvent();

        $secondEvent = $this->createEvent();

        $this->createPaidOrder($firstEvent);

        $this->createPaidOrder(
            $secondEvent,
            $this->sellerId,
            [
                'quantity' => 3,
                'subtotal' => 30000,
                'fees' => 1500,
                'total' => 31500,
            ]
        );

        $dashboard = $this->dashboard();

        foreach ([
            'sales.confirmedOrders' => 2,
            'sales.confirmedTicketQuantity' => 5,
            'sales.subtotal' => 50000,
            'sales.fees' => 2500,
            'sales.total' => 52500,
        ] as $path => $expected) {
            $this->assertIndicator(
                $dashboard,
                $path,
                $expected
            );
        }
    }

    public function test_owned_orders_are_counted_by_effective_status(): void
    {
        $eventId = $this->createEvent();

        foreach ([
            'pending',
            'cancelled',
            'expired',
            'invalid',
        ] as $status) {
            $this->createOrder(
                $eventId,
                $this->sellerId,
                ['status' => $status]
            );
        }

        $this->createOrder(
            $eventId,
            $this->sellerId,
            [
                'expiresAt' => $this->timestamp('-1 hour'),
            ]
        );

        $this->createPaidOrder($eventId);

        $dashboard = $this->dashboard();

        foreach ([
            'sales.totalOrders' => 6,
            'sales.ordersByStatus.pending' => 1,
            'sales.ordersByStatus.cancelled' => 1,
            'sales.ordersByStatus.expired' => 2,
            'sales.ordersByStatus.unknown' => 1,
            'sales.ordersByStatus.paid' => 1,
            'sales.confirmedOrders' => 1,
            'sales.total' => 21000,
        ] as $path => $expected) {
            $this->assertIndicator(
                $dashboard,
                $path,
                $expected
            );
        }
    }

    public function test_pending_orders_do_not_generate_sales(): void
    {
        $eventId = $this->createEvent();

        $this->createOrder($eventId);

        $dashboard = $this->dashboard();

        $this->assertIndicator(
            $dashboard,
            'sales.confirmedOrders',
            0
        );

        $this->assertIndicator(
            $dashboard,
            'sales.total',
            0
        );
    }

    public function test_paid_order_without_reference_is_not_confirmed(): void
    {
        $eventId = $this->createEvent();

        $this->createPaidOrder(
            $eventId,
            $this->sellerId,
            [],
            false
        );

        $dashboard = $this->dashboard();

        foreach ([
            'sales.ordersByStatus.paid' => 1,
            'sales.inconsistentPaidOrders' => 1,
            'sales.confirmedOrders' => 0,
            'sales.total' => 0,
        ] as $path => $expected) {
            $this->assertIndicator(
                $dashboard,
                $path,
                $expected
            );
        }
    }

    public function test_payment_reference_belonging_to_another_order_is_excluded(): void
    {
        $eventId = $this->createEvent();

        $reference = 'payment-' . $this->newId();

        $this->createPaidOrder(
            $eventId,
            $this->sellerId,
            ['paymentReference' => $reference],
            false
        );

        $this->createPaymentReference(
            $this->newId(),
            $reference
        );

        $dashboard = $this->dashboard();

        $this->assertIndicator(
            $dashboard,
            'sales.inconsistentPaidOrders',
            1
        );

        $this->assertIndicator(
            $dashboard,
            'sales.total',
            0
        );
    }

    public function test_inconsistent_financial_amount_is_excluded(): void
    {
        $eventId = $this->createEvent();

        $this->createPaidOrder(
            $eventId,
            $this->sellerId,
            ['total' => 999999]
        );

        $dashboard = $this->dashboard();

        $this->assertIndicator(
            $dashboard,
            'sales.inconsistentPaidOrders',
            1
        );

        $this->assertIndicator(
            $dashboard,
            'sales.total',
            0
        );
    }

    public function test_duplicate_payment_reference_is_not_counted_twice(): void
    {
        $eventId = $this->createEvent();

        $reference = 'payment-' . $this->newId();

        $this->createPaidOrder(
            $eventId,
            $this->sellerId,
            ['paymentReference' => $reference]
        );

        $this->createPaidOrder(
            $eventId,
            $this->sellerId,
            ['paymentReference' => $reference],
            false
        );

        $dashboard = $this->dashboard();

        foreach ([
            'sales.ordersByStatus.paid' => 2,
            'sales.confirmedOrders' => 1,
            'sales.inconsistentPaidOrders' => 1,
            'sales.total' => 21000,
        ] as $path => $expected) {
            $this->assertIndicator(
                $dashboard,
                $path,
                $expected
            );
        }
    }

    public function test_different_sellers_receive_different_totals(): void
    {
        $firstEvent = $this->createEvent();

        $secondEvent = $this->createEvent(
            $this->otherSellerId
        );

        $this->createPaidOrder($firstEvent);

        $this->createPaidOrder(
            $secondEvent,
            $this->otherSellerId,
            [
                'quantity' => 5,
                'subtotal' => 50000,
                'fees' => 2500,
                'total' => 52500,
            ]
        );

        $firstDashboard = $this->dashboard();

        $this->authenticate(
            $this->otherSellerId
        );

        $secondDashboard = $this->dashboard();

        $this->assertIndicator(
            $firstDashboard,
            'sales.total',
            21000
        );

        $this->assertIndicator(
            $secondDashboard,
            'sales.total',
            52500
        );

        $this->assertSame(
            $this->sellerId,
            $firstDashboard['sellerId']
        );

        $this->assertSame(
            $this->otherSellerId,
            $secondDashboard['sellerId']
        );
    }

    public function test_deleted_event_orders_are_no_longer_included(): void
    {
        $eventId = $this->createEvent();

        $this->createPaidOrder($eventId);

        $before = $this->dashboard();

        $this->assertIndicator(
            $before,
            'sales.total',
            21000
        );

        $this->firestore
            ->collection('events')
            ->document($eventId)
            ->delete();

        $after = $this->dashboard();

        $this->assertIndicator(
            $after,
            'events.total',
            0
        );

        $this->assertIndicator(
            $after,
            'sales.totalOrders',
            0
        );

        $this->assertIndicator(
            $after,
            'sales.total',
            0
        );
    }

    public function test_changed_event_owner_prevents_old_owner_access(): void
    {
        $eventId = $this->createEvent();

        $this->createPaidOrder($eventId);

        $before = $this->dashboard();

        $this->assertIndicator(
            $before,
            'sales.total',
            21000
        );

        $this->firestore
            ->collection('events')
            ->document($eventId)
            ->update([
                [
                    'path' => 'sellerId',
                    'value' => $this->otherSellerId,
                ],
            ]);

        $after = $this->dashboard();

        $this->assertIndicator(
            $after,
            'events.total',
            0
        );

        $this->assertIndicator(
            $after,
            'sales.totalOrders',
            0
        );

        $this->assertIndicator(
            $after,
            'sales.total',
            0
        );
    }

    public function test_support_incidents_are_not_exposed(): void
    {
        $eventId = $this->createEvent();

        $orderId = $this->createPaidOrder(
            $eventId
        );

        $this->createIncident($orderId);

        $this->createIncident();

        $response = $this->getJson(
            '/api/seller/dashboard'
        )->assertStatus(200)
            ->assertJsonMissingPath(
                'dashboard.incidents'
            );

        $this->assertStringNotContainsString(
            'PRIVATE_SELLER_SUPPORT_DESCRIPTION',
            $response->getContent()
        );
    }

    public function test_private_buyer_and_payment_data_are_not_exposed(): void
    {
        $eventId = $this->createEvent();

        $this->createPaidOrder(
            $eventId,
            $this->sellerId,
            [
                'buyer' => [
                    'name' => 'Private Seller Customer',
                    'email' => 'private-seller@example.com',
                ],
                'paymentReference' =>
                    'private-payment-' . $this->newId(),
            ]
        );

        $response = $this->getJson(
            '/api/seller/dashboard'
        )->assertStatus(200);

        foreach ([
            'Private Seller Customer',
            'private-seller@example.com',
            'private-payment-',
            $this->customerId,
        ] as $privateValue) {
            $this->assertStringNotContainsString(
                $privateValue,
                $response->getContent()
            );
        }
    }

    public function test_foreign_seller_information_is_not_exposed(): void
    {
        $foreignEvent = $this->createEvent(
            $this->otherSellerId,
            [
                'name' => 'PRIVATE_FOREIGN_EVENT_NAME',
            ]
        );

        $this->createPaidOrder(
            $foreignEvent,
            $this->otherSellerId
        );

        $response = $this->getJson(
            '/api/seller/dashboard'
        )->assertStatus(200);

        foreach ([
            $this->otherSellerId,
            $foreignEvent,
            'PRIVATE_FOREIGN_EVENT_NAME',
        ] as $privateValue) {
            $this->assertStringNotContainsString(
                $privateValue,
                $response->getContent()
            );
        }
    }

    public function test_dashboard_response_disables_cache(): void
    {
        $response = $this->getJson(
            '/api/seller/dashboard'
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

    public function test_dashboard_does_not_modify_documents(): void
    {
        $eventId = $this->createEvent();

        $orderId = $this->createPaidOrder(
            $eventId
        );

        $eventReference = $this->firestore
            ->collection('events')
            ->document($eventId);

        $orderReference = $this->firestore
            ->collection('orders')
            ->document($orderId);

        $beforeEvent = $eventReference
            ->snapshot()
            ->data();

        $beforeOrder = $orderReference
            ->snapshot()
            ->data();

        $paymentReference = $this->firestore
            ->collection('paymentReferences')
            ->document(
                hash(
                    'sha256',
                    $beforeOrder['paymentReference']
                )
            );

        $beforePayment = $paymentReference
            ->snapshot()
            ->data();

        $this->dashboard();

        $this->assertEquals(
            $beforeEvent,
            $eventReference->snapshot()->data()
        );

        $this->assertEquals(
            $beforeOrder,
            $orderReference->snapshot()->data()
        );

        $this->assertEquals(
            $beforePayment,
            $paymentReference->snapshot()->data()
        );
    }

    public function test_report_limit_returns_service_unavailable(): void
    {
        $reports = Mockery::mock(
            DashboardReportService::class
        );

        $reports->shouldReceive('sellerSummary')
            ->with(
                $this->firestore,
                $this->sellerId
            )
            ->once()
            ->andThrow(
                new OverflowException(
                    'Limite de consulta.'
                )
            );

        $this->app->instance(
            DashboardReportService::class,
            $reports
        );

        $this->getJson('/api/seller/dashboard')
            ->assertStatus(503)
            ->assertJsonMissingPath('dashboard');
    }

    public function test_internal_errors_are_not_exposed(): void
    {
        $reports = Mockery::mock(
            DashboardReportService::class
        );

        $reports->shouldReceive('sellerSummary')
            ->once()
            ->andThrow(
                new RuntimeException(
                    'PRIVATE_SELLER_INTERNAL_ERROR'
                )
            );

        $this->app->instance(
            DashboardReportService::class,
            $reports
        );

        $response = $this->getJson(
            '/api/seller/dashboard'
        )->assertStatus(500)
            ->assertJsonMissingPath('dashboard');

        $this->assertStringNotContainsString(
            'PRIVATE_SELLER_INTERNAL_ERROR',
            $response->getContent()
        );
    }
}