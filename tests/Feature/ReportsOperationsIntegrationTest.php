<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\TicketReservationController;
use App\Http\Controllers\Api\TicketReservationReleaseController;
use App\Services\MultiTicketIssuanceService;
use App\Services\MultiTicketIssuanceValidator;
use App\Services\OrderAmountCalculator;
use App\Services\OrderReservationValidator;
use App\Services\OrderSelectionValidator;
use App\Services\PurchaseEmailOutboxService;
use App\Services\PurchaseNotificationService;
use App\Services\TicketIdGenerator;
use App\Services\TicketInventorySettlement;
use App\Services\TicketQrToken;
use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\Request;
use Kreait\Firebase\Auth\UserRecord;
use Kreait\Firebase\Contract\Auth;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\UnencryptedToken;
use Mockery;
use Tests\TestCase;

class ReportsOperationsIntegrationTest extends TestCase
{
    private FirestoreClient $firestore;

    private string $prefix;

    private string $eventId;

    private string $sellerId;

    private string $otherSellerId;

    private string $customerId;

    private string $adminId;

    private array $documents = [];

    private array $orders = [];

    private array $paymentReferences = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Impedir conexiones a Firebase real.
        if (
            getenv('FIRESTORE_EMULATOR_HOST') !== '127.0.0.1:8080' ||
            getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-bluepass-hu04'
        ) {
            $this->fail(
                'Estas pruebas requieren Firestore Emulator.'
            );
        }

        config()->set(
            'bluepass.service_fee_percent',
            '0'
        );

        $this->firestore = new FirestoreClient([
            'projectId' => 'demo-bluepass-hu04',
            'transport' => 'rest',
        ]);

        $this->app->instance(
            FirestoreClient::class,
            $this->firestore
        );

        $this->prefix = 'reports-operations-' .
            bin2hex(random_bytes(8));

        $this->sellerId = $this->createUser('seller');

        $this->otherSellerId = $this->createUser('seller');

        $this->customerId = $this->createUser('customer');

        $this->adminId = $this->createUser('admin');

        $this->eventId = $this->createEvent();

        $this->createTicketType(
            'general',
            60,
            10000
        );

        $this->createTicketType(
            'vip',
            40,
            25000
        );

        $this->authenticate($this->sellerId);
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
     * Registrar los documentos creados para su limpieza.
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
        string $role
    ): string {
        $id = $this->newId();

        return $this->createDocument(
            'users',
            [
                'name' => 'Usuario de prueba',
                'email' => $id . '@example.com',
                'authSubject' => $id,
                'role' => $role,
                'status' => 'active',
                'createdAt' => $this->timestamp(),
                'updatedAt' => $this->timestamp(),
            ],
            $id
        );
    }

    /**
     * Simular la autenticacion sin utilizar Firebase Auth real.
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
            ->with('reports-operations-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(Auth::class, $auth);

        $this->withToken(
            'reports-operations-token'
        );
    }

    private function createEvent(): string
    {
        return $this->createDocument(
            'events',
            [
                'name' => 'Evento de integracion de reportes',
                'sellerId' => $this->sellerId,
                'status' => 'published',
                'timezone' => 'America/Mexico_City',
                'date' => $this->timestamp('+10 days'),
                'endAt' => $this->timestamp('+11 days'),
                'createdAt' => $this->timestamp(),
                'updatedAt' => $this->timestamp(),
            ]
        );
    }

    private function eventDocument()
    {
        return $this->firestore
            ->collection('events')
            ->document($this->eventId);
    }

    private function reservationDocument(
        string $reservationId
    ) {
        return $this->eventDocument()
            ->collection('reservations')
            ->document($reservationId);
    }

    private function orderDocument(
        string $orderId
    ) {
        return $this->firestore
            ->collection('orders')
            ->document($orderId);
    }

    private function ticketDocument(
        string $ticketId
    ) {
        return $this->firestore
            ->collection('tickets')
            ->document($ticketId);
    }

    private function createTicketType(
        string $typeId,
        int $capacity,
        int $price
    ): void {
        $this->createDocument(
            $this->eventDocument()
                ->collection('ticketTypes'),
            [
                'name' => ucfirst($typeId),
                'category' => $typeId,
                'status' => 'active',
                'currency' => 'MXN',
                'price' => $price,
                'capacity' => $capacity,
                'sold' => 0,
                'reserved' => 0,
                'saleStartAt' => $this->timestamp('-1 hour'),
                'saleEndAt' => $this->timestamp('+5 days'),
                'createdAt' => $this->timestamp(),
                'updatedAt' => $this->timestamp(),
            ],
            $typeId
        );
    }

    /**
     * Preparar una seleccion de varias categorias.
     */
    private function items(
        int $general = 3,
        int $vip = 2
    ): array {
        $items = [];

        if ($general > 0) {
            $items[] = [
                'ticketTypeId' => 'general',
                'quantity' => $general,
            ];
        }

        if ($vip > 0) {
            $items[] = [
                'ticketTypeId' => 'vip',
                'quantity' => $vip,
            ];
        }

        return $items;
    }

    /**
     * Preparar solicitudes para los controladores de compra.
     */
    private function customerRequest(
        string $uri,
        string $method,
        array $data = [],
        array $server = []
    ): Request {
        $request = Request::create(
            $uri,
            $method,
            $data,
            [],
            [],
            $server
        );

        $request->attributes->set(
            'firebase_uid',
            $this->customerId
        );

        $request->attributes->set(
            'firebase_role',
            'customer'
        );

        // Evitar el envio de correos reales.
        $request->attributes->set(
            'firebase_profile',
            [
                'name' => 'Comprador de prueba',
                'email' => '',
            ]
        );

        return $request;
    }

    /**
     * Crear una reserva mediante el controlador existente.
     */
    private function reserve(array $items): string
    {
        $request = $this->customerRequest(
            '/api/events/' . $this->eventId .
                '/reservations',
            'POST',
            [
                'items' => $items,
            ]
        );

        $response = (new TicketReservationController())
            ->store(
                $request,
                $this->eventId,
                $this->firestore
            );

        $this->assertSame(
            201,
            $response->getStatusCode(),
            $response->getContent()
        );

        $reservationId = $response
            ->getData(true)['reservation']['id'];

        $this->documents[] =
            $this->reservationDocument($reservationId);

        return $reservationId;
    }

    /**
     * Crear un pedido utilizando la reserva existente.
     */
    private function createOrder(
        string $reservationId,
        array $items,
        string $idempotencyKey
    ): string {
        $request = $this->customerRequest(
            '/api/events/' . $this->eventId . '/orders',
            'POST',
            [
                'reservationId' => $reservationId,
                'items' => $items,
            ],
            [
                'HTTP_IDEMPOTENCY_KEY' => $idempotencyKey,
            ]
        );

        $response = (new OrderController())->store(
            $request,
            $this->eventId,
            $this->firestore,
            new OrderSelectionValidator(),
            new OrderReservationValidator(),
            new OrderAmountCalculator()
        );

        $this->assertSame(
            201,
            $response->getStatusCode(),
            $response->getContent()
        );

        $orderId = $response
            ->getData(true)['order']['id'];

        $this->orders[$orderId] = array_sum(
            array_column($items, 'quantity')
        );

        return $orderId;
    }

    /**
     * Preparar la emision real con notificaciones simuladas.
     */
    private function issuanceService(): MultiTicketIssuanceService
    {
        $notifications = $this->createMock(
            PurchaseNotificationService::class
        );

        $outbox = $this->createMock(
            PurchaseEmailOutboxService::class
        );

        return new MultiTicketIssuanceService(
            $this->firestore,
            new MultiTicketIssuanceValidator(),
            app(TicketIdGenerator::class),
            app(TicketInventorySettlement::class),
            app(TicketQrToken::class),
            $notifications,
            $outbox
        );
    }

    /**
     * Simular una confirmacion de pago previamente verificado.
     */
    private function confirmPurchase(
        string $orderId,
        string $paymentReference
    ): array {
        $this->paymentReferences[$paymentReference] = true;

        return $this->issuanceService()
            ->issueForVerifiedPayment(
                $orderId,
                $paymentReference
            );
    }

    /**
     * Cancelar o liberar una reserva con el controlador real.
     */
    private function releaseReservation(
        string $reservationId
    ): array {
        $request = $this->customerRequest(
            '/api/events/' . $this->eventId .
                '/reservations/' . $reservationId,
            'DELETE'
        );

        $response = (new TicketReservationReleaseController())
            ->destroy(
                $request,
                $this->eventId,
                $reservationId,
                $this->firestore
            );

        $this->assertSame(
            200,
            $response->getStatusCode(),
            $response->getContent()
        );

        return $response->getData(true);
    }

    /**
     * Simular el vencimiento sin esperar diez minutos.
     */
    private function simulateExpiration(
        string $reservationId
    ): void {
        $this->reservationDocument(
            $reservationId
        )->update([
            [
                'path' => 'expiresAt',
                'value' => $this->timestamp('-1 hour'),
            ],
        ]);
    }

    /**
     * Simular un uso registrado mientras se integra el escaner.
     */
    private function simulateTicketUsage(
        string $ticketId
    ): void {
        $ticket = $this->ticketDocument($ticketId);

        $this->assertSame(
            'valid',
            $ticket->snapshot()->data()['status']
        );

        $ticket->update([
            [
                'path' => 'status',
                'value' => 'used',
            ],
            [
                'path' => 'usedAt',
                'value' => $this->timestamp(),
            ],
            [
                'path' => 'updatedAt',
                'value' => $this->timestamp(),
            ],
        ]);
    }

    /**
     * Consultar los endpoints mediante sus rutas reales.
     */
    private function report(
        string $type,
        string $role = 'seller',
        array $params = []
    ): array {
        $path = $type === 'dashboard'
            ? '/api/' . $role . '/dashboard'
            : '/api/' . $role . '/reports/' . $type;

        $params = array_merge([
            'eventId' => $this->eventId,
        ], $params);

        $response = $this->getJson(
            $path . '?' . http_build_query($params)
        )->assertStatus(200);

        return $response->json(
            $type === 'dashboard'
                ? 'dashboard'
                : 'report'
        );
    }

    private function assertIndicators(
        array $data,
        array $expected
    ): void {
        foreach ($expected as $path => $value) {
            $this->assertSame(
                $value,
                data_get($data, $path),
                'Indicador incorrecto: ' . $path
            );
        }
    }

    /**
     * Comprobar las cantidades de inventario esperadas.
     */
    private function assertInventory(
        int $sold,
        int $reserved,
        int $activeReserved,
        int $expiredReserved,
        string $role = 'seller'
    ): array {
        $report = $this->report(
            'inventory',
            $role
        );

        $this->assertIndicators($report, [
            'summary.totalEvents' => 1,
            'summary.totalTicketTypes' => 2,
            'summary.capacity' => 100,
            'summary.sold' => $sold,
            'summary.reserved' => $reserved,
            'summary.available' => 100 - $sold - $reserved,
            'summary.activeReserved' => $activeReserved,
            'summary.expiredReserved' => $expiredReserved,
            'summary.identifiedReserved' => $reserved,
            'summary.reservationDifference' => 0,
            'summary.isConsistent' => true,
        ]);

        return $report;
    }

    private function assertSales(
        int $totalOrders,
        int $confirmedOrders,
        int $ticketQuantity,
        int $amount,
        string $role = 'seller'
    ): void {
        $orders = $this->report(
            'orders',
            $role
        );

        $payments = $this->report(
            'payments',
            $role
        );

        $dashboard = $this->report(
            'dashboard',
            $role
        );

        $this->assertIndicators($orders, [
            'summary.total' => $totalOrders,
            'summary.confirmedOrders' => $confirmedOrders,
            'summary.confirmedTicketQuantity' => $ticketQuantity,
            'summary.totalAmount' => $amount,
        ]);

        $this->assertIndicators($payments, [
            'summary.confirmedOrders' => $confirmedOrders,
            'summary.confirmedTicketQuantity' => $ticketQuantity,
            'summary.subtotal' => $amount,
            'summary.fees' => 0,
            'summary.totalAmount' => $amount,
            'summary.currency' => 'MXN',
            'summary.byStatus.inconsistent' => 0,
        ]);

        $this->assertIndicators($dashboard, [
            'events.total' => 1,
            'sales.totalOrders' => $totalOrders,
            'sales.confirmedOrders' => $confirmedOrders,
            'sales.confirmedTicketQuantity' => $ticketQuantity,
            'sales.total' => $amount,
            'sales.fees' => 0,
            'sales.inconsistentPaidOrders' => 0,
        ]);

        $this->assertSame(
            $orders['summary']['byStatus'],
            $dashboard['sales']['ordersByStatus']
        );

        $this->assertSame(
            $payments['summary']['byStatus'],
            $dashboard['sales']['paymentsByStatus']
        );
    }

    private function assertAccess(
        int $valid,
        int $used,
        string $role = 'seller'
    ): array {
        $report = $this->report(
            'access',
            $role
        );

        $this->assertIndicators($report, [
            'summary.totalEvents' => 1,
            'summary.totalTickets' => $valid + $used,
            'summary.validTickets' => $valid,
            'summary.usedTickets' => $used,
            'summary.usedTicketsInPeriod' => $used,
            'summary.eligibleTickets' => $valid + $used,
            'summary.inconsistentTickets' => 0,
            'summary.unknownTickets' => 0,
            'summary.isConsistent' => true,
        ]);

        return $report;
    }

    /**
     * Verificar el inventario antes de realizar operaciones.
     */
    public function test_initial_reports_match_empty_inventory(): void
    {
        $this->assertInventory(0, 0, 0, 0);

        $this->assertSales(0, 0, 0, 0);

        $this->assertAccess(0, 0);
    }

    /**
     * Una reserva debe reducir disponibilidad, pero no ventas.
     */
    public function test_reservation_updates_inventory_without_sales(): void
    {
        $reservationId = $this->reserve(
            $this->items()
        );

        $reservation = $this->reservationDocument(
            $reservationId
        )->snapshot()->data();

        $this->assertSame(
            'active',
            $reservation['status']
        );

        $this->assertSame(
            5,
            $reservation['quantity']
        );

        $inventory = $this->assertInventory(
            0,
            5,
            5,
            0
        );

        $types = array_column(
            $inventory['records'],
            null,
            'ticketTypeId'
        );

        $this->assertSame(
            3,
            $types['general']['reserved']
        );

        $this->assertSame(
            57,
            $types['general']['available']
        );

        $this->assertSame(
            2,
            $types['vip']['reserved']
        );

        $this->assertSame(
            38,
            $types['vip']['available']
        );

        $this->assertSales(0, 0, 0, 0);

        $this->assertAccess(0, 0);
    }

    /**
     * Los pedidos pendientes no generan ingresos ni boletos.
     */
    public function test_pending_order_matches_reports(): void
    {
        $items = $this->items();

        $reservationId = $this->reserve($items);

        $orderId = $this->createOrder(
            $reservationId,
            $items,
            $this->newId()
        );

        $order = $this->orderDocument($orderId)
            ->snapshot()
            ->data();

        $this->assertSame(
            'pending',
            $order['status']
        );

        $this->assertSame(
            80000,
            $order['total']
        );

        $this->assertInventory(0, 5, 5, 0);

        $this->assertSales(1, 0, 0, 0);

        $this->assertAccess(0, 0);

        $report = $this->report('orders');

        $this->assertIndicators($report, [
            'summary.byStatus.pending' => 1,
            'records.0.orderId' => $orderId,
            'records.0.orderStatus' => 'pending',
        ]);
    }

    /**
     * Comprobar la conversion de reservas en boletos vendidos.
     */
    public function test_confirmed_purchase_updates_all_reports(): void
    {
        $items = $this->items();

        $reservationId = $this->reserve($items);

        $orderId = $this->createOrder(
            $reservationId,
            $items,
            $this->newId()
        );

        $result = $this->confirmPurchase(
            $orderId,
            'payment-' . $this->newId()
        );

        $this->assertSame(
            'paid',
            $result['status']
        );

        $this->assertFalse(
            $result['alreadyIssued']
        );

        $this->assertCount(
            5,
            $result['ticketIds']
        );

        $this->assertSame(
            'confirmed',
            $this->reservationDocument($reservationId)
                ->snapshot()
                ->data()['status']
        );

        $this->assertInventory(5, 0, 0, 0);

        $this->assertSales(1, 1, 5, 80000);

        $access = $this->assertAccess(5, 0);

        $types = array_column(
            $access['records'][0]['ticketTypes'],
            null,
            'ticketTypeId'
        );

        $this->assertSame(
            3,
            $types['general']['validTickets']
        );

        $this->assertSame(
            2,
            $types['vip']['validTickets']
        );
    }

    /**
     * Una confirmacion repetida no debe duplicar indicadores.
     */
    public function test_repeated_confirmation_preserves_totals(): void
    {
        $items = $this->items();

        $reservationId = $this->reserve($items);

        $orderId = $this->createOrder(
            $reservationId,
            $items,
            $this->newId()
        );

        $reference = 'payment-' . $this->newId();

        $first = $this->confirmPurchase(
            $orderId,
            $reference
        );

        $this->assertInventory(5, 0, 0, 0);

        $this->assertSales(1, 1, 5, 80000);

        $second = $this->confirmPurchase(
            $orderId,
            $reference
        );

        $this->assertFalse(
            $first['alreadyIssued']
        );

        $this->assertTrue(
            $second['alreadyIssued']
        );

        $this->assertSame(
            $first['ticketIds'],
            $second['ticketIds']
        );

        $this->assertInventory(5, 0, 0, 0);

        $this->assertSales(1, 1, 5, 80000);

        $this->assertAccess(5, 0);
    }

    /**
     * Cancelar una reserva debe recuperar la disponibilidad.
     */
    public function test_releasing_reservation_restores_inventory(): void
    {
        $reservationId = $this->reserve(
            $this->items()
        );

        $this->assertInventory(0, 5, 5, 0);

        $result = $this->releaseReservation(
            $reservationId
        );

        $this->assertTrue($result['released']);

        $this->assertSame(
            'cancelled',
            $result['status']
        );

        $this->assertInventory(0, 0, 0, 0);

        $this->assertSales(0, 0, 0, 0);

        $this->assertAccess(0, 0);

        // Repetir la cancelacion no debe devolver boletos extra.
        $repeated = $this->releaseReservation(
            $reservationId
        );

        $this->assertFalse(
            $repeated['released']
        );

        $this->assertInventory(0, 0, 0, 0);
    }

    /**
     * Diferenciar reservas vencidas de reservas ya liberadas.
     */
    public function test_expired_reservation_is_reported_until_released(): void
    {
        $reservationId = $this->reserve(
            $this->items()
        );

        $this->assertInventory(0, 5, 5, 0);

        $this->simulateExpiration(
            $reservationId
        );

        $report = $this->assertInventory(
            0,
            5,
            0,
            5
        );

        $this->assertIndicators($report, [
            'summary.available' => 95,
            'summary.availableAfterExpirationRelease' => 100,
        ]);

        $result = $this->releaseReservation(
            $reservationId
        );

        $this->assertTrue(
            $result['released']
        );

        $this->assertSame(
            'expired',
            $result['status']
        );

        $this->assertInventory(0, 0, 0, 0);

        $this->assertSales(0, 0, 0, 0);
    }

    /**
     * Un pedido asociado debe cancelarse junto con su reserva.
     */
    public function test_releasing_pending_order_updates_sales_status(): void
    {
        $items = $this->items();

        $reservationId = $this->reserve($items);

        $orderId = $this->createOrder(
            $reservationId,
            $items,
            $this->newId()
        );

        $this->assertSales(1, 0, 0, 0);

        $this->assertInventory(0, 5, 5, 0);

        $this->releaseReservation(
            $reservationId
        );

        $this->assertSame(
            'cancelled',
            $this->orderDocument($orderId)
                ->snapshot()
                ->data()['status']
        );

        $this->assertInventory(0, 0, 0, 0);

        $this->assertSales(1, 0, 0, 0);

        $this->assertAccess(0, 0);

        $report = $this->report('orders');

        $this->assertIndicators($report, [
            'summary.byStatus.cancelled' => 1,
            'summary.byStatus.pending' => 0,
        ]);
    }

    /**
     * El uso de un boleto no debe descontar inventario otra vez.
     */
    public function test_ticket_usage_changes_access_but_not_inventory(): void
    {
        $items = $this->items();

        $reservationId = $this->reserve($items);

        $orderId = $this->createOrder(
            $reservationId,
            $items,
            $this->newId()
        );

        $purchase = $this->confirmPurchase(
            $orderId,
            'payment-' . $this->newId()
        );

        $before = $this->assertInventory(
            5,
            0,
            0,
            0
        );

        $this->assertAccess(5, 0);

        $this->simulateTicketUsage(
            $purchase['ticketIds'][0]
        );

        $this->simulateTicketUsage(
            $purchase['ticketIds'][1]
        );

        $after = $this->assertInventory(
            5,
            0,
            0,
            0
        );

        $this->assertSame(
            $before['summary'],
            $after['summary']
        );

        $this->assertSales(1, 1, 5, 80000);

        $access = $this->assertAccess(3, 2);

        $this->assertEqualsWithDelta(
            40.0,
            (float) $access['summary']['accessRate'],
            0.001
        );
    }

    /**
     * Comparar los diez endpoints despues de una compra.
     */
    public function test_admin_and_seller_reports_match_recorded_operations(): void
    {
        $items = $this->items();

        $reservationId = $this->reserve($items);

        $orderId = $this->createOrder(
            $reservationId,
            $items,
            $this->newId()
        );

        $purchase = $this->confirmPurchase(
            $orderId,
            'payment-' . $this->newId()
        );

        $this->simulateTicketUsage(
            $purchase['ticketIds'][0]
        );

        $seller = [];

        foreach ([
            'dashboard',
            'orders',
            'payments',
            'inventory',
            'access',
        ] as $type) {
            $seller[$type] = $this->report(
                $type,
                'seller'
            );
        }

        $this->authenticate($this->adminId);

        $admin = [];

        foreach ([
            'dashboard',
            'orders',
            'payments',
            'inventory',
            'access',
        ] as $type) {
            $admin[$type] = $this->report(
                $type,
                'admin'
            );
        }

        foreach ([
            'orders',
            'payments',
            'inventory',
            'access',
        ] as $type) {
            $this->assertSame(
                $seller[$type]['summary'],
                $admin[$type]['summary']
            );
        }

        $this->assertSame(
            $seller['dashboard']['events'],
            $admin['dashboard']['events']
        );

        $this->assertSame(
            $seller['dashboard']['sales'],
            $admin['dashboard']['sales']
        );

        $this->assertArrayHasKey(
            'incidents',
            $admin['dashboard']
        );

        $this->assertArrayNotHasKey(
            'incidents',
            $seller['dashboard']
        );

        $this->assertInventory(
            5,
            0,
            0,
            0,
            'admin'
        );

        $this->assertSales(
            1,
            1,
            5,
            80000,
            'admin'
        );

        $this->assertAccess(
            4,
            1,
            'admin'
        );
    }

    /**
     * Otro vendedor no debe consultar operaciones ajenas.
     */
    public function test_foreign_seller_cannot_access_recorded_operations(): void
    {
        $items = $this->items();

        $reservationId = $this->reserve($items);

        $orderId = $this->createOrder(
            $reservationId,
            $items,
            $this->newId()
        );

        $this->confirmPurchase(
            $orderId,
            'payment-' . $this->newId()
        );

        $this->authenticate(
            $this->otherSellerId
        );

        foreach ([
            '/api/seller/dashboard',
            '/api/seller/reports/orders',
            '/api/seller/reports/payments',
            '/api/seller/reports/inventory',
            '/api/seller/reports/access',
        ] as $endpoint) {
            $this->getJson(
                $endpoint . '?' .
                http_build_query([
                    'eventId' => $this->eventId,
                ])
            )->assertStatus(404)
                ->assertJsonMissingPath('report')
                ->assertJsonMissingPath('dashboard');
        }
    }

    /**
     * Verificar el ciclo completo de operaciones sucesivas.
     */
    public function test_complete_purchase_and_reservation_lifecycle(): void
    {
        $this->assertInventory(0, 0, 0, 0);

        $items = $this->items();

        $reservationId = $this->reserve($items);

        $this->assertInventory(0, 5, 5, 0);

        $orderId = $this->createOrder(
            $reservationId,
            $items,
            $this->newId()
        );

        $this->assertSales(1, 0, 0, 0);

        $purchase = $this->confirmPurchase(
            $orderId,
            'payment-' . $this->newId()
        );

        $this->assertInventory(5, 0, 0, 0);

        $this->assertSales(1, 1, 5, 80000);

        $this->assertAccess(5, 0);

        $this->simulateTicketUsage(
            $purchase['ticketIds'][0]
        );

        $this->simulateTicketUsage(
            $purchase['ticketIds'][1]
        );

        $this->assertAccess(3, 2);

        $secondReservation = $this->reserve(
            $this->items(2, 1)
        );

        $this->assertInventory(5, 3, 3, 0);

        $this->assertSales(1, 1, 5, 80000);

        $this->releaseReservation(
            $secondReservation
        );

        $this->assertInventory(5, 0, 0, 0);

        $this->assertAccess(3, 2);

        $this->assertSales(1, 1, 5, 80000);
    }

    /**
     * Eliminar exclusivamente los documentos de cada prueba.
     */

    /**
     * Conservar el canal registrado por el controlador de pedidos.
     */
    public function test_reports_preserve_registered_order_channel(): void
    {
        $items = $this->items();

        $reservationId = $this->reserve($items);

        $orderId = $this->createOrder(
            $reservationId,
            $items,
            $this->newId()
        );

        $order = $this->orderDocument($orderId)
            ->snapshot()
            ->data();

        $this->assertSame('online', $order['channel']);

        $this->confirmPurchase(
            $orderId,
            'payment-' . $this->newId()
        );

        foreach ([
            'seller' => $this->sellerId,
            'admin' => $this->adminId,
        ] as $role => $uid) {
            $this->authenticate($uid);

            foreach (['orders', 'payments'] as $type) {
                $report = $this->report($type, $role);

                $this->assertIndicators($report, [
                    'records.0.orderId' => $orderId,
                    'records.0.channel' => 'online',
                    'summary.totalAmount' => 80000,
                ]);
            }
        }
    }

    /**
     * Comprobar la liberacion automatica de reservas vencidas.
     */
    public function test_expiration_command_updates_reports(): void
    {
        $items = $this->items();

        $reservationId = $this->reserve($items);

        $orderId = $this->createOrder(
            $reservationId,
            $items,
            $this->newId()
        );

        $this->assertInventory(0, 5, 5, 0);

        $this->assertSales(1, 0, 0, 0);

        $this->simulateExpiration($reservationId);

        $expiredAt = $this->timestamp('-1 hour');

        $this->orderDocument($orderId)->update([
            [
                'path' => 'expiresAt',
                'value' => $expiredAt,
            ],
        ]);

        $this->assertInventory(0, 5, 0, 5);

        // Ejecutar exclusivamente en el emulador.
        $this->artisan('reservations:expire')
            ->assertExitCode(0);

        $this->assertSame(
            'expired',
            $this->reservationDocument($reservationId)
                ->snapshot()
                ->data()['status']
        );

        $this->assertSame(
            'expired',
            $this->orderDocument($orderId)
                ->snapshot()
                ->data()['status']
        );

        $this->assertInventory(0, 0, 0, 0);

        $this->assertSales(1, 0, 0, 0);

        $this->assertAccess(0, 0);

        $report = $this->report('orders');

        $this->assertIndicators($report, [
            'summary.byStatus.expired' => 1,
            'summary.byStatus.pending' => 0,
            'records.0.orderStatus' => 'expired',
        ]);

        // Una segunda ejecucion no debe liberar inventario extra.
        $this->artisan('reservations:expire')
            ->assertExitCode(0);

        $this->assertInventory(0, 0, 0, 0);

        $this->assertSales(1, 0, 0, 0);
    }

    /**
     * Una solicitud repetida no debe duplicar pedidos.
     */
    public function test_order_idempotency_preserves_report_totals(): void
    {
        $items = $this->items();

        $reservationId = $this->reserve($items);

        $key = $this->newId();

        $orderId = $this->createOrder(
            $reservationId,
            $items,
            $key
        );

        $request = $this->customerRequest(
            '/api/events/' . $this->eventId . '/orders',
            'POST',
            [
                'reservationId' => $reservationId,
                'items' => $items,
            ],
            [
                'HTTP_IDEMPOTENCY_KEY' => $key,
            ]
        );

        $response = (new OrderController())->store(
            $request,
            $this->eventId,
            $this->firestore,
            new OrderSelectionValidator(),
            new OrderReservationValidator(),
            new OrderAmountCalculator()
        );

        $this->assertSame(
            200,
            $response->getStatusCode(),
            $response->getContent()
        );

        $data = $response->getData(true);

        $this->assertTrue($data['idempotent']);

        $this->assertSame(
            $orderId,
            $data['order']['id']
        );

        $this->assertInventory(0, 5, 5, 0);

        $this->assertSales(1, 0, 0, 0);

        $this->assertAccess(0, 0);

        $this->confirmPurchase(
            $orderId,
            'payment-' . $this->newId()
        );

        $this->assertInventory(5, 0, 0, 0);

        $this->assertSales(1, 1, 5, 80000);

        $this->assertAccess(5, 0);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->firestore)) {
                foreach (
                    $this->orders as $orderId => $quantity
                ) {
                    $ticketIds = app(TicketIdGenerator::class)
                        ->generateForOrder(
                            $orderId,
                            $quantity
                        );

                    foreach ($ticketIds as $ticketId) {
                        $this->ticketDocument(
                            $ticketId
                        )->delete();
                    }

                    $this->orderDocument(
                        $orderId
                    )->delete();
                }

                foreach (
                    array_keys($this->paymentReferences)
                    as $reference
                ) {
                    $this->firestore
                        ->collection('paymentReferences')
                        ->document(
                            hash('sha256', $reference)
                        )
                        ->delete();
                }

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
}