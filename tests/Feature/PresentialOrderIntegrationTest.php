<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\PresentialOrderController;
use App\Services\PresentialOrderService;
use App\Services\SalesReportService;
use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\DocumentReference;
use Illuminate\Http\Request;
use Tests\TestCase;

class PresentialOrderIntegrationTest extends TestCase
{
    private FirestoreClient $firestore;
    private PresentialOrderService $service;

    private string $sellerId;
    private string $otherSellerId;
    private string $buyerId;
    private string $eventId;

    private DocumentReference $event;
    private array $documents = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Ejecutar exclusivamente en Firestore Emulator.
        if (
            getenv('FIRESTORE_EMULATOR_HOST') !== '127.0.0.1:8080' ||
            getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-bluepass-hu04'
        ) {
            $this->fail('Debes configurar Firestore Emulator.');
        }

        $this->firestore = new FirestoreClient([
            'projectId' => 'demo-bluepass-hu04',
            'transport' => 'rest',
        ]);

        $this->service = app(PresentialOrderService::class);

        config(['bluepass.service_fee_percent' => '5']);

        $prefix = 'presencial-test-' . bin2hex(random_bytes(8));

        $this->sellerId = $prefix . '-seller';
        $this->otherSellerId = $prefix . '-other';
        $this->buyerId = $prefix . '-buyer';
        $this->eventId = $prefix . '-event';

        $this->createUser($this->sellerId, 'seller');
        $this->createUser($this->otherSellerId, 'seller');
        $this->createUser($this->buyerId, 'customer');

        $this->event = $this->firestore
            ->collection('events')
            ->document($this->eventId);

        $this->documents[] = $this->event;

        $now = new DateTimeImmutable();

        $this->event->set([
            'name' => 'Evento presencial de prueba',
            'sellerId' => $this->sellerId,
            'status' => 'published',
            'visibility' => 'public',
            'date' => new Timestamp($now->modify('+1 day')),
            'endAt' => new Timestamp($now->modify('+1 day +3 hours')),
            'createdAt' => new Timestamp($now),
            'updatedAt' => new Timestamp($now),
        ]);

        $this->createTicketType('general', 25000);
        $this->createTicketType('vip', 50000);
    }

    private function createUser(string $id, string $role): void
    {
        $document = $this->firestore
            ->collection('users')
            ->document($id);

        $this->documents[] = $document;

        $document->set([
            'authSubject' => $id,
            'name' => 'Usuario de prueba',
            'email' => $id . '@example.com',
            'role' => $role,
            'status' => 'active',
        ]);
    }

    private function createTicketType(
        string $id,
        int $price
    ): void {
        $document = $this->event
            ->collection('ticketTypes')
            ->document($id);

        $this->documents[] = $document;

        $now = new DateTimeImmutable();

        $document->set([
            'name' => $id,
            'status' => 'active',
            'price' => $price,
            'capacity' => 10,
            'sold' => 0,
            'reserved' => 0,
            'saleStartAt' => new Timestamp(
                $now->modify('-1 day')
            ),
            'saleEndAt' => new Timestamp(
                $now->modify('+12 hours')
            ),
        ]);
    }

    private function ticketType(string $id): DocumentReference
    {
        return $this->event
            ->collection('ticketTypes')
            ->document($id);
    }

    private function inventory(string $id = 'general'): array
    {
        return $this->ticketType($id)
            ->snapshot()
            ->data();
    }

    private function selection(int $quantity = 2): array
    {
        return [
            'buyerId' => $this->buyerId,
            'items' => [
                [
                    'ticketTypeId' => 'general',
                    'quantity' => $quantity,
                ],
            ],
        ];
    }

    private function createOrder(
        ?array $input = null,
        string $key = 'presencial-prueba-001',
        ?string $sellerId = null
    ): array {
        $sellerId ??= $this->sellerId;

        $orderId = hash(
            'sha256',
            'presencial:' . $sellerId . ':' . $key
        );

        $reservationId = hash(
            'sha256',
            'reservation:' . $orderId
        );

        $this->documents[] = $this->firestore
            ->collection('orders')
            ->document($orderId);

        $this->documents[] = $this->event
            ->collection('reservations')
            ->document($reservationId);

        $this->documents[] = $this->firestore
            ->collection('audit_logs')
            ->document(
                hash('sha256', 'presential-created:' . $orderId)
            );

        return $this->service->create(
            $this->firestore,
            $sellerId,
            $this->eventId,
            $key,
            $input ?? $this->selection()
        );
    }

    public function test_seller_can_create_presential_order(): void
    {
        $result = $this->createOrder();

        $this->assertSame(201, $result['code']);
        $this->assertFalse($result['idempotent']);

        $order = $result['order'];

        $this->assertSame('presencial', $order['channel']);
        $this->assertSame('pending', $order['status']);
        $this->assertSame($this->sellerId, $order['sellerId']);
        $this->assertSame(2, $order['quantity']);
        $this->assertSame('MXN', $order['currency']);

        $saved = $this->firestore
            ->collection('orders')
            ->document($order['id'])
            ->snapshot()
            ->data();

        $this->assertSame($this->buyerId, $saved['userId']);
        $this->assertSame($this->sellerId, $saved['createdBy']);
    }

    public function test_server_calculates_prices_and_fees(): void
    {
        $result = $this->createOrder();

        $this->assertSame(201, $result['code']);
        $this->assertSame(50000, $result['order']['subtotal']);
        $this->assertSame(2500, $result['order']['fees']);
        $this->assertSame(52500, $result['order']['total']);
    }

    public function test_order_supports_multiple_ticket_types(): void
    {
        $result = $this->createOrder([
            'buyerId' => $this->buyerId,
            'items' => [
                [
                    'ticketTypeId' => 'general',
                    'quantity' => 2,
                ],
                [
                    'ticketTypeId' => 'vip',
                    'quantity' => 1,
                ],
            ],
        ]);

        $this->assertSame(201, $result['code']);
        $this->assertSame(3, $result['order']['quantity']);
        $this->assertSame(100000, $result['order']['subtotal']);
        $this->assertSame(5000, $result['order']['fees']);
        $this->assertSame(105000, $result['order']['total']);

        $this->assertSame(2, $this->inventory()['reserved']);
        $this->assertSame(1, $this->inventory('vip')['reserved']);
    }

    public function test_seller_cannot_sell_foreign_event(): void
    {
        $result = $this->createOrder(
            sellerId: $this->otherSellerId
        );

        $this->assertSame(404, $result['code']);
        $this->assertSame(0, $this->inventory()['reserved']);
    }

    public function test_customer_cannot_create_presential_order(): void
    {
        $result = $this->createOrder(
            sellerId: $this->buyerId
        );

        $this->assertSame(403, $result['code']);
        $this->assertSame(0, $this->inventory()['reserved']);
    }

    public function test_suspended_seller_cannot_sell(): void
    {
        $this->firestore
            ->collection('users')
            ->document($this->sellerId)
            ->update([
                [
                    'path' => 'status',
                    'value' => 'suspended',
                ],
            ]);

        $result = $this->createOrder();

        $this->assertSame(403, $result['code']);
        $this->assertSame(0, $this->inventory()['reserved']);
    }

    public function test_invalid_buyer_is_rejected(): void
    {
        $input = $this->selection();

        $input['buyerId'] = $this->otherSellerId;

        $result = $this->createOrder($input);

        $this->assertSame(409, $result['code']);
        $this->assertSame(0, $this->inventory()['reserved']);
    }

    public function test_missing_buyer_is_rejected(): void
    {
        $input = $this->selection();

        $input['buyerId'] = 'missing-' . bin2hex(random_bytes(8));

        $result = $this->createOrder($input);

        $this->assertSame(409, $result['code']);
    }

    public function test_suspended_buyer_is_rejected(): void
    {
        $this->firestore
            ->collection('users')
            ->document($this->buyerId)
            ->update([
                [
                    'path' => 'status',
                    'value' => 'suspended',
                ],
            ]);

        $result = $this->createOrder();

        $this->assertSame(409, $result['code']);
    }

    public function test_unpublished_event_is_rejected(): void
    {
        $this->event->update([
            [
                'path' => 'status',
                'value' => 'draft',
            ],
        ]);

        $result = $this->createOrder();

        $this->assertSame(409, $result['code']);
        $this->assertSame(0, $this->inventory()['reserved']);
    }

    public function test_started_event_is_rejected(): void
    {
        $this->event->update([
            [
                'path' => 'date',
                'value' => new Timestamp(
                    new DateTimeImmutable('-1 hour')
                ),
            ],
        ]);

        $result = $this->createOrder();

        $this->assertSame(409, $result['code']);
    }

    public function test_inactive_ticket_type_is_rejected(): void
    {
        $this->ticketType('general')->update([
            [
                'path' => 'status',
                'value' => 'inactive',
            ],
        ]);

        $result = $this->createOrder();

        $this->assertSame(409, $result['code']);
    }

    public function test_missing_ticket_type_is_rejected(): void
    {
        $input = $this->selection();

        $input['items'][0]['ticketTypeId'] = 'missing';

        $result = $this->createOrder($input);

        $this->assertSame(404, $result['code']);
    }

    public function test_closed_sale_period_is_rejected(): void
    {
        $this->ticketType('general')->update([
            [
                'path' => 'saleEndAt',
                'value' => new Timestamp(
                    new DateTimeImmutable('-1 hour')
                ),
            ],
        ]);

        $result = $this->createOrder();

        $this->assertSame(409, $result['code']);
    }

    public function test_invalid_quantities_are_rejected(): void
    {
        foreach ([0, -1, 11, 1.5, '2', true] as $quantity) {
            $input = $this->selection();

            $input['items'][0]['quantity'] = $quantity;

            $result = $this->createOrder($input);

            $this->assertSame(422, $result['code']);
        }

        $this->assertSame(0, $this->inventory()['reserved']);
    }

    public function test_total_quantity_cannot_exceed_ten(): void
    {
        $input = [
            'buyerId' => $this->buyerId,
            'items' => [
                [
                    'ticketTypeId' => 'general',
                    'quantity' => 6,
                ],
                [
                    'ticketTypeId' => 'vip',
                    'quantity' => 5,
                ],
            ],
        ];

        $result = $this->createOrder($input);

        $this->assertSame(422, $result['code']);
    }

    public function test_duplicate_ticket_types_are_rejected(): void
    {
        $input = $this->selection();

        $input['items'][] = $input['items'][0];

        $result = $this->createOrder($input);

        $this->assertSame(422, $result['code']);
    }

    public function test_client_cannot_override_price(): void
    {
        $input = $this->selection();

        $input['items'][0]['unitPrice'] = 1;

        $result = $this->createOrder($input);

        $this->assertSame(422, $result['code']);
        $this->assertSame(0, $this->inventory()['reserved']);
    }

    public function test_client_cannot_confirm_payment(): void
    {
        foreach ([
            'status' => 'paid',
            'paidAt' => 'now',
            'paymentReference' => 'fake-payment',
            'channel' => 'online',
            'total' => 1,
        ] as $field => $value) {
            $input = $this->selection();
            $input[$field] = $value;

            $result = $this->createOrder($input);

            $this->assertSame(422, $result['code']);
        }
    }

    public function test_insufficient_inventory_is_rejected(): void
    {
        $this->ticketType('general')->update([
            [
                'path' => 'sold',
                'value' => 7,
            ],
            [
                'path' => 'reserved',
                'value' => 2,
            ],
        ]);

        $result = $this->createOrder();

        $this->assertSame(409, $result['code']);
        $this->assertSame(1, $result['available']);

        $this->assertSame(7, $this->inventory()['sold']);
        $this->assertSame(2, $this->inventory()['reserved']);
    }

    public function test_invalid_inventory_is_rejected(): void
    {
        $this->ticketType('general')->update([
            [
                'path' => 'sold',
                'value' => 11,
            ],
        ]);

        $result = $this->createOrder();

        $this->assertSame(409, $result['code']);
    }

    public function test_idempotency_prevents_duplicate_orders(): void
    {
        $first = $this->createOrder();
        $second = $this->createOrder();

        $this->assertSame(201, $first['code']);
        $this->assertSame(200, $second['code']);
        $this->assertTrue($second['idempotent']);

        $this->assertSame(
            $first['order']['id'],
            $second['order']['id']
        );

        $this->assertSame(2, $this->inventory()['reserved']);

        $this->assertSame(
            1,
            $this->event
                ->collection('reservations')
                ->documents()
                ->size()
        );
    }

    public function test_same_key_rejects_different_selection(): void
    {
        $first = $this->createOrder();

        $second = $this->createOrder(
            $this->selection(3)
        );

        $this->assertSame(201, $first['code']);
        $this->assertSame(409, $second['code']);
        $this->assertSame(2, $this->inventory()['reserved']);
    }

    public function test_invalid_idempotency_key_is_rejected(): void
    {
        $result = $this->createOrder(
            key: 'bad'
        );

        $this->assertSame(422, $result['code']);
    }

    public function test_order_reserves_but_does_not_sell_inventory(): void
    {
        $result = $this->createOrder();

        $this->assertSame(201, $result['code']);
        $this->assertSame(0, $this->inventory()['sold']);
        $this->assertSame(2, $this->inventory()['reserved']);

        $reservation = $this->event
            ->collection('reservations')
            ->document($result['order']['reservationId'])
            ->snapshot()
            ->data();

        $this->assertSame('active', $reservation['status']);

        $this->assertSame(
            $result['order']['id'],
            $reservation['orderId']
        );

        $this->assertSame('presencial', $reservation['channel']);
    }

    public function test_pending_order_does_not_issue_tickets(): void
    {
        $result = $this->createOrder();

        $this->assertSame(201, $result['code']);

        $tickets = $this->firestore
            ->collection('tickets')
            ->where('orderId', '=', $result['order']['id'])
            ->documents();

        $this->assertSame(0, $tickets->size());

        $order = $this->firestore
            ->collection('orders')
            ->document($result['order']['id'])
            ->snapshot()
            ->data();

        $this->assertArrayNotHasKey('paidAt', $order);
        $this->assertArrayNotHasKey('paymentReference', $order);
        $this->assertArrayNotHasKey('issuedTicketIds', $order);
    }

    public function test_failed_selection_does_not_reserve_other_types(): void
    {
        $input = [
            'buyerId' => $this->buyerId,
            'items' => [
                [
                    'ticketTypeId' => 'general',
                    'quantity' => 2,
                ],
                [
                    'ticketTypeId' => 'missing',
                    'quantity' => 1,
                ],
            ],
        ];

        $result = $this->createOrder($input);

        $this->assertSame(404, $result['code']);
        $this->assertSame(0, $this->inventory()['reserved']);
    }

    public function test_presential_order_creates_one_audit(): void
    {
        $first = $this->createOrder();
        $second = $this->createOrder();

        $this->assertSame(201, $first['code']);
        $this->assertSame(200, $second['code']);

        $audits = $this->firestore
            ->collection('audit_logs')
            ->where(
                'resourceId',
                '=',
                $first['order']['id']
            )
            ->documents();

        $this->assertSame(1, $audits->size());

        foreach ($audits as $audit) {
            $data = $audit->data();

            $this->assertSame('created', $data['action']);
            $this->assertSame('orders', $data['resourceType']);
            $this->assertSame($this->sellerId, $data['actorId']);
            $this->assertSame('seller', $data['actorRole']);
            $this->assertSame('presencial', $data['channel']);

            $this->assertArrayNotHasKey('email', $data);
            $this->assertArrayNotHasKey('buyer', $data);
        }
    }

    public function test_report_preserves_presential_channel(): void
    {
        $result = $this->createOrder();

        $this->assertSame(201, $result['code']);

        $report = app(SalesReportService::class)->orders(
            $this->firestore,
            $this->sellerId,
            null,
            1,
            20,
            ['eventId' => $this->eventId]
        );

        $this->assertSame(1, $report['count']);

        $this->assertSame(
            'presencial',
            $report['records'][0]['channel']
        );

        $this->assertSame(
            'pending',
            $report['records'][0]['orderStatus']
        );

        $this->assertSame(
            0,
            $report['summary']['totalAmount']
        );
    }

    public function test_controller_requires_identity(): void
    {
        $request = Request::create(
            '/api/seller/events/' . $this->eventId . '/presential-orders',
            'POST'
        );

        $response = (new PresentialOrderController())->store(
            $request,
            $this->eventId,
            $this->firestore,
            $this->service
        );

        $this->assertSame(401, $response->getStatusCode());
    }

    public function test_controller_rejects_unauthorized_roles(): void
    {
        foreach (['customer', 'admin', 'staff'] as $role) {
            $request = Request::create(
                '/api/seller/events/' . $this->eventId . '/presential-orders',
                'POST'
            );

            $request->attributes->set(
                'firebase_uid',
                $this->buyerId
            );

            $request->attributes->set(
                'firebase_role',
                $role
            );

            $response = (new PresentialOrderController())->store(
                $request,
                $this->eventId,
                $this->firestore,
                $this->service
            );

            $this->assertSame(403, $response->getStatusCode());
        }
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->firestore)) {
                $deleted = [];

                foreach (array_reverse($this->documents) as $document) {
                    $path = $document->path();

                    if (isset($deleted[$path])) {
                        continue;
                    }

                    $document->delete();

                    $deleted[$path] = true;
                }
            }
        } finally {
            parent::tearDown();
        }
    }
}