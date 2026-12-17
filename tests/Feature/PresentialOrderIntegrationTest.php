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


    private function prepareCommercialPresentialInventory(): array
    {
        config(['seat_maps.presential_enabled' => true]);

        $revision = 1;
        $categoryId = 'commercial-vip';
        $typeId = 'map_' . hash('sha256', $categoryId);
        $elementId = 'vip-section';
        $seatKey = $elementId . ':A:1';
        $seatId = 'seat_' . hash('sha256', $seatKey);

        $now = new \DateTimeImmutable();

        $manifest = $this->event
            ->collection('accessInventory')
            ->document('current');

        $map = $this->event
            ->collection('seatMaps')
            ->document('published');

        $ticket = $this->event
            ->collection('ticketTypes')
            ->document($typeId);

        $seat = $this->event
            ->collection('seats')
            ->document($seatId);

        foreach ([$manifest, $map, $ticket, $seat] as $document) {
            $this->documents[] = $document;
        }

        $manifest->set([
            'schemaVersion' => 1,
            'eventId' => $this->eventId,
            'sellerId' => $this->sellerId,
            'mode' => 'mixed',
            'status' => 'published',
            'mapRevision' => $revision,
            'salesEnabled' => true,
            'seatsGenerated' => true,
            'capacity' => [
                'total' => 11,
                'general' => 10,
                'numbered' => 1,
            ],
            'ticketTypes' => [
                [
                    'ticketTypeId' => $typeId,
                    'categoryId' => $categoryId,
                    'name' => 'Commercial VIP',
                    'capacity' => 11,
                    'general' => 10,
                    'numbered' => 1,
                    'price' => 10000,
                    'elementIds' => [$elementId],
                ],
            ],
        ]);

        $map->set([
            'schemaVersion' => 1,
            'eventId' => $this->eventId,
            'sellerId' => $this->sellerId,
            'status' => 'published',
            'revision' => $revision,
        ]);

        $ticket->set([
            'schemaVersion' => 1,
            'source' => 'seat_map',
            'eventId' => $this->eventId,
            'sellerId' => $this->sellerId,
            'accessCategoryId' => $categoryId,
            'mapRevision' => $revision,
            'name' => 'Commercial VIP',
            'status' => 'active',
            'currency' => 'MXN',
            'price' => 10000,
            'capacity' => 11,
            'generalCapacity' => 10,
            'numberedCapacity' => 1,
            'reserved' => 0,
            'sold' => 0,
            'generalReserved' => 0,
            'numberedReserved' => 0,
            'generalSold' => 0,
            'numberedSold' => 0,
            'saleStartAt' => new \Google\Cloud\Core\Timestamp(
                $now->modify('-1 day')
            ),
            'saleEndAt' => new \Google\Cloud\Core\Timestamp(
                $now->modify('+30 minutes')
            ),
        ]);

        $seat->set([
            'schemaVersion' => 1,
            'id' => $seatId,
            'eventId' => $this->eventId,
            'sellerId' => $this->sellerId,
            'mapRevision' => $revision,
            'seatKey' => $seatKey,
            'elementId' => $elementId,
            'sectionName' => 'VIP',
            'categoryId' => $categoryId,
            'ticketTypeId' => $typeId,
            'row' => 'A',
            'number' => 1,
            'label' => 'A1',
            'status' => 'available',
            'reservationId' => null,
            'orderId' => null,
            'reservedUntil' => null,
        ]);

        $this->event->update([
            [
                'path' => 'visibility',
                'value' => 'public',
            ],
            [
                'path' => 'isPrivate',
                'value' => false,
            ],
            [
                'path' => 'date',
                'value' => new \Google\Cloud\Core\Timestamp(
                    $now->modify('+1 day')
                ),
            ],
            [
                'path' => 'presentialSales',
                'value' => [
                    'enabled' => true,
                    'cash' => true,
                    'externalTerminal' => true,
                ],
            ],
        ]);

        return [
            'typeId' => $typeId,
            'seatId' => $seatId,
            'seat' => $seat,
            'ticket' => $ticket,
            'manifest' => $manifest,
            'input' => [
                'buyerMode' => 'registered',
                'buyerId' => $this->buyerId,
                'mapRevision' => $revision,
                'items' => [
                    [
                        'ticketTypeId' => $typeId,
                        'quantity' => 3,
                        'seatIds' => [$seatId],
                    ],
                ],
            ],
        ];
    }

    public function test_commercial_presential_mixed_order(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $result = $this->createOrder($fixture['input']);

        $this->assertSame(201, $result['code'], json_encode($result));

        $order = $result['order'];

        $this->assertSame('seat_map', $order['source']);
        $this->assertSame('presencial', $order['channel']);
        $this->assertSame('pending', $order['status']);
        $this->assertSame(3, $order['quantity']);
        $this->assertSame(2, $order['generalQuantity']);
        $this->assertSame(1, $order['numberedQuantity']);
        $this->assertSame(30000, $order['subtotal']);
        $this->assertSame(1500, $order['fees']);
        $this->assertSame(31500, $order['total']);

        $inventory = $fixture['ticket']->snapshot()->data();

        $this->assertSame(3, $inventory['reserved']);
        $this->assertSame(2, $inventory['generalReserved']);
        $this->assertSame(1, $inventory['numberedReserved']);
        $this->assertSame(0, $inventory['sold']);

        $seat = $fixture['seat']->snapshot()->data();

        $this->assertSame('reserved', $seat['status']);
        $this->assertSame(
            $order['reservationId'],
            $seat['reservationId']
        );
    }

    public function test_commercial_presential_idempotency(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $first = $this->createOrder($fixture['input']);
        $second = $this->createOrder($fixture['input']);

        $this->assertSame(201, $first['code'], json_encode($first));
        $this->assertSame(200, $second['code'], json_encode($second));
        $this->assertTrue($second['idempotent']);

        $this->assertSame(
            $first['order']['id'],
            $second['order']['id']
        );

        $this->assertSame(
            3,
            $fixture['ticket']->snapshot()->data()['reserved']
        );
    }

    public function test_commercial_presential_rejects_changed_selection(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $first = $this->createOrder($fixture['input']);

        $this->assertSame(201, $first['code'], json_encode($first));

        $input = $fixture['input'];
        $input['items'][0]['quantity'] = 4;

        $second = $this->createOrder($input);

        $this->assertSame(409, $second['code']);

        $this->assertSame(
            3,
            $fixture['ticket']->snapshot()->data()['reserved']
        );
    }

    public function test_commercial_presential_prevents_double_reservation(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $first = $this->createOrder($fixture['input']);

        $this->assertSame(201, $first['code'], json_encode($first));

        $second = $this->createOrder(
            $fixture['input'],
            'commercial-second-order'
        );

        $this->assertSame(409, $second['code']);

        $this->assertSame(
            3,
            $fixture['ticket']->snapshot()->data()['reserved']
        );
    }

    public function test_commercial_presential_rejects_foreign_seller(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $result = $this->createOrder(
            $fixture['input'],
            'commercial-foreign-seller',
            $this->otherSellerId
        );

        $this->assertSame(404, $result['code']);

        $this->assertSame(
            0,
            $fixture['ticket']->snapshot()->data()['reserved']
        );
    }

    public function test_commercial_presential_rejects_stale_revision(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $input = $fixture['input'];
        $input['mapRevision'] = 2;

        $result = $this->createOrder($input);

        $this->assertSame(409, $result['code']);
    }

    public function test_commercial_presential_rejects_price_override(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $input = $fixture['input'];
        $input['items'][0]['unitPrice'] = 1;

        $result = $this->createOrder($input);

        $this->assertSame(422, $result['code']);
    }

    public function test_commercial_presential_rejects_excess_quantity(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $input = $fixture['input'];
        $input['items'][0]['quantity'] = 11;

        $result = $this->createOrder($input);

        $this->assertSame(422, $result['code']);
    }

    public function test_commercial_presential_requires_feature_flag(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        config(['seat_maps.presential_enabled' => false]);

        $result = $this->createOrder($fixture['input']);

        $this->assertSame(503, $result['code']);

        $this->assertSame(
            0,
            $fixture['ticket']->snapshot()->data()['reserved']
        );
    }

    public function test_commercial_presential_requires_enabled_inventory(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $fixture['manifest']->update([
            [
                'path' => 'salesEnabled',
                'value' => false,
            ],
        ]);

        $result = $this->createOrder($fixture['input']);

        $this->assertSame(409, $result['code']);
    }

    public function test_commercial_presential_supports_general_quantity(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $input = $fixture['input'];
        $input['items'][0]['seatIds'] = [];

        $result = $this->createOrder($input);

        $this->assertSame(201, $result['code'], json_encode($result));
        $this->assertSame(3, $result['order']['generalQuantity']);
        $this->assertSame(0, $result['order']['numberedQuantity']);

        $this->assertSame(
            'available',
            $fixture['seat']->snapshot()->data()['status']
        );
    }

    public function test_commercial_presential_supports_numbered_only(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $input = $fixture['input'];
        $input['items'][0]['quantity'] = 1;

        $result = $this->createOrder($input);

        $this->assertSame(201, $result['code'], json_encode($result));
        $this->assertSame(0, $result['order']['generalQuantity']);
        $this->assertSame(1, $result['order']['numberedQuantity']);
    }

    public function test_commercial_presential_legacy_flow_cannot_reuse_order(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $first = $this->createOrder($fixture['input']);

        $this->assertSame(201, $first['code'], json_encode($first));

        $second = $this->createOrder([
            'buyerId' => $this->buyerId,
            'items' => [
                [
                    'ticketTypeId' => $fixture['typeId'],
                    'quantity' => 3,
                ],
            ],
        ]);

        $this->assertSame(409, $second['code']);
    }

    public function test_commercial_presential_rejects_unpublished_event(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $this->event->update([
            [
                'path' => 'status',
                'value' => 'unpublished',
            ],
        ]);

        $result = $this->createOrder($fixture['input']);

        $this->assertSame(409, $result['code']);
    }

    public function test_commercial_presential_rejects_disabled_seller_permission(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $this->firestore
            ->collection('users')
            ->document($this->sellerId)
            ->update([
                [
                    'path' => 'presentialPaymentsAllowed',
                    'value' => false,
                ],
            ]);

        $result = $this->createOrder($fixture['input']);

        $this->assertSame(403, $result['code']);
    }


    private function commercialPresentialIssuer(
        array $order,
        string $method = 'cash',
        ?string $externalReference = null
    ): \App\Services\MultiTicketIssuanceService {
        $orderId = $order['id'];

        $reference = $method === 'cash'
            ? 'presential-cash-' . hash('sha256', $orderId)
            : 'presential-terminal-' . hash(
                'sha256',
                $this->sellerId . ':' .
                    strtoupper(trim($externalReference ?? ''))
            );

        $this->documents[] = $this->firestore
            ->collection('payments')
            ->document($orderId);

        $this->documents[] = $this->firestore
            ->collection('paymentReferences')
            ->document(hash('sha256', $reference));

        foreach (['presential-payment:', 'presential-issued:'] as $prefix) {
            $this->documents[] = $this->firestore
                ->collection('audit_logs')
                ->document(hash('sha256', $prefix . $orderId));
        }

        $generator = app(
            \App\Services\TicketIdGenerator::class
        );

        foreach (
            $generator->generateForOrder(
                $orderId,
                $order['quantity']
            ) as $ticketId
        ) {
            $this->documents[] = $this->firestore
                ->collection('tickets')
                ->document($ticketId);
        }

        $notifications = \Mockery::mock(
            \App\Services\PurchaseNotificationService::class
        );

        $notifications
            ->shouldReceive('createConfirmedPurchase')
            ->zeroOrMoreTimes();

        $outbox = \Mockery::mock(
            \App\Services\PurchaseEmailOutboxService::class
        );

        $outbox
            ->shouldReceive('createPending')
            ->zeroOrMoreTimes();

        return new \App\Services\MultiTicketIssuanceService(
            $this->firestore,
            app(\App\Services\MultiTicketIssuanceValidator::class),
            $generator,
            app(\App\Services\TicketInventorySettlement::class),
            app(\App\Services\TicketQrToken::class),
            $notifications,
            $outbox
        );
    }

    private function confirmCommercialPresentialCash(
        array $order,
        \App\Services\MultiTicketIssuanceService $issuer,
        ?int $amount = null
    ): array {
        return app(
            \App\Services\PresentialPaymentService::class
        )->confirm(
            $this->sellerId,
            $this->eventId,
            $order['id'],
            [
                'paymentMethod' => 'cash',
                'amountReceived' => $amount ?? $order['total'],
                'currency' => 'MXN',
            ],
            $issuer
        );
    }

    public function test_commercial_presential_cash_issues_mixed_tickets(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $created = $this->createOrder($fixture['input']);

        $this->assertSame(201, $created['code']);

        $order = $created['order'];

        $issuer = $this->commercialPresentialIssuer($order);

        $paid = $this->confirmCommercialPresentialCash(
            $order,
            $issuer
        );

        $this->assertSame('paid', $paid['status']);
        $this->assertFalse($paid['alreadyIssued']);
        $this->assertCount(3, $paid['ticketIds']);

        $inventory = $fixture['ticket']->snapshot()->data();

        $this->assertSame(0, $inventory['reserved']);
        $this->assertSame(3, $inventory['sold']);
        $this->assertSame(2, $inventory['generalSold']);
        $this->assertSame(1, $inventory['numberedSold']);

        $seat = $fixture['seat']->snapshot()->data();

        $this->assertSame('sold', $seat['status']);
        $this->assertSame($order['id'], $seat['orderId']);

        $numbered = 0;
        $general = 0;

        foreach ($paid['ticketIds'] as $ticketId) {
            $ticket = $this->firestore
                ->collection('tickets')
                ->document($ticketId)
                ->snapshot()
                ->data();

            $this->assertSame('seat_map', $ticket['source']);
            $this->assertSame('valid', $ticket['status']);
            $this->assertSame($this->buyerId, $ticket['userId']);
            $this->assertNotEmpty($ticket['qrTokenHash']);

            if ($ticket['accessKind'] === 'numbered') {
                $numbered++;

                $this->assertSame(
                    $fixture['seatId'],
                    $ticket['seat']['seatId']
                );

                $this->assertSame('A', $ticket['seat']['row']);
                $this->assertSame(1, $ticket['seat']['number']);
            } else {
                $general++;
                $this->assertSame('general', $ticket['accessKind']);
                $this->assertNull($ticket['seat']);
            }
        }

        $this->assertSame(1, $numbered);
        $this->assertSame(2, $general);

        $payment = $this->firestore
            ->collection('payments')
            ->document($order['id'])
            ->snapshot()
            ->data();

        $this->assertSame('cash', $payment['method']);
        $this->assertSame($order['total'], $payment['amount']);
        $this->assertTrue($payment['simulation']);

        $reservation = $this->event
            ->collection('reservations')
            ->document($order['reservationId'])
            ->snapshot()
            ->data();

        $this->assertSame(
            'confirmed',
            $reservation['status']
        );
    }

    public function test_commercial_presential_payment_is_idempotent(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $created = $this->createOrder($fixture['input']);

        $this->assertSame(201, $created['code']);

        $order = $created['order'];

        $issuer = $this->commercialPresentialIssuer($order);

        $first = $this->confirmCommercialPresentialCash(
            $order,
            $issuer
        );

        $second = $this->confirmCommercialPresentialCash(
            $order,
            $issuer
        );

        $this->assertFalse($first['alreadyIssued']);
        $this->assertTrue($second['alreadyIssued']);

        $this->assertSame(
            $first['ticketIds'],
            $second['ticketIds']
        );

        $this->assertSame(
            3,
            $fixture['ticket']->snapshot()->data()['sold']
        );
    }

    public function test_commercial_presential_terminal_issues_tickets(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $created = $this->createOrder($fixture['input']);

        $this->assertSame(201, $created['code']);

        $order = $created['order'];

        $reference = 'BP-' . bin2hex(random_bytes(12));

        $issuer = $this->commercialPresentialIssuer(
            $order,
            'external_terminal',
            $reference
        );

        $result = app(
            \App\Services\PresentialPaymentService::class
        )->confirm(
            $this->sellerId,
            $this->eventId,
            $order['id'],
            [
                'paymentMethod' => 'external_terminal',
                'externalReference' => $reference,
                'amountReceived' => $order['total'],
                'currency' => 'MXN',
            ],
            $issuer
        );

        $this->assertSame('paid', $result['status']);
        $this->assertCount(3, $result['ticketIds']);

        $this->assertSame(
            'sold',
            $fixture['seat']->snapshot()->data()['status']
        );

        $payment = $this->firestore
            ->collection('payments')
            ->document($order['id'])
            ->snapshot()
            ->data();

        $this->assertSame(
            'external_terminal',
            $payment['method']
        );

        $this->assertSame(0, $payment['change']);
    }

    public function test_commercial_presential_rejects_insufficient_payment(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $created = $this->createOrder($fixture['input']);

        $this->assertSame(201, $created['code']);

        $order = $created['order'];

        $issuer = $this->commercialPresentialIssuer($order);

        try {
            $this->confirmCommercialPresentialCash(
                $order,
                $issuer,
                $order['total'] - 1
            );

            $this->fail('Insufficient payment was accepted.');
        } catch (\DomainException $exception) {
            $this->assertSame(422, $exception->getCode());
        }

        $this->assertSame(
            'reserved',
            $fixture['seat']->snapshot()->data()['status']
        );

        $this->assertSame(
            0,
            $fixture['ticket']->snapshot()->data()['sold']
        );

        $this->assertFalse(
            $this->firestore
                ->collection('payments')
                ->document($order['id'])
                ->snapshot()
                ->exists()
        );
    }

    public function test_commercial_presential_requires_authorized_payment(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $created = $this->createOrder($fixture['input']);

        $this->assertSame(201, $created['code']);

        $order = $created['order'];

        $issuer = $this->commercialPresentialIssuer($order);

        try {
            $issuer->issueForVerifiedPayment(
                $order['id'],
                'unauthorized-commercial-payment'
            );

            $this->fail('Unauthorized payment was accepted.');
        } catch (\DomainException $exception) {
            $this->assertSame(403, $exception->getCode());
        }

        $this->assertSame(
            'reserved',
            $fixture['seat']->snapshot()->data()['status']
        );
    }

    public function test_commercial_presential_disabled_flag_blocks_payment(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $created = $this->createOrder($fixture['input']);

        $this->assertSame(201, $created['code']);

        $order = $created['order'];

        $issuer = $this->commercialPresentialIssuer($order);

        config(['seat_maps.presential_enabled' => false]);

        try {
            $this->confirmCommercialPresentialCash(
                $order,
                $issuer
            );

            $this->fail('Disabled payment was accepted.');
        } catch (\DomainException $exception) {
            $this->assertSame(403, $exception->getCode());
        }

        $this->assertSame(
            'reserved',
            $fixture['seat']->snapshot()->data()['status']
        );
    }

    public function test_commercial_presential_preserves_accepted_commission(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        config(['bluepass.service_fee_percent' => '5']);

        $created = $this->createOrder($fixture['input']);

        $this->assertSame(201, $created['code']);

        $order = $created['order'];

        $this->assertSame(31500, $order['total']);

        config(['bluepass.service_fee_percent' => '10']);

        $issuer = $this->commercialPresentialIssuer($order);

        $paid = $this->confirmCommercialPresentialCash(
            $order,
            $issuer
        );

        $this->assertSame('paid', $paid['status']);

        $saved = $this->firestore
            ->collection('orders')
            ->document($order['id'])
            ->snapshot()
            ->data();

        $this->assertSame(1500, $saved['fees']);
        $this->assertSame(31500, $saved['total']);
    }

    public function test_commercial_presential_blocks_online_double_reservation(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $created = $this->createOrder($fixture['input']);

        $this->assertSame(201, $created['code']);

        $result = app(
            \App\Services\SeatMapReservationService::class
        )->create(
            $this->firestore,
            $this->buyerId,
            $this->eventId,
            'cross-channel-online-001',
            [
                'mapRevision' => 1,
                'items' => [
                    [
                        'ticketTypeId' => $fixture['typeId'],
                        'quantity' => 1,
                        'seatIds' => [$fixture['seatId']],
                    ],
                ],
            ]
        );

        $this->documents[] = $this->event
            ->collection('reservations')
            ->document(
                hash(
                    'sha256',
                    'seat-map:' . $this->buyerId .
                        ':cross-channel-online-001'
                )
            );

        $this->assertSame(409, $result['code']);

        $this->assertSame(
            3,
            $fixture['ticket']->snapshot()->data()['reserved']
        );
    }

    public function test_commercial_presential_blocks_online_reserved_seat(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $key = 'cross-channel-online-002';

        $this->documents[] = $this->event
            ->collection('reservations')
            ->document(
                hash(
                    'sha256',
                    'seat-map:' . $this->buyerId . ':' . $key
                )
            );

        $online = app(
            \App\Services\SeatMapReservationService::class
        )->create(
            $this->firestore,
            $this->buyerId,
            $this->eventId,
            $key,
            [
                'mapRevision' => 1,
                'items' => [
                    [
                        'ticketTypeId' => $fixture['typeId'],
                        'quantity' => 1,
                        'seatIds' => [$fixture['seatId']],
                    ],
                ],
            ]
        );

        $this->assertSame(201, $online['code']);

        $presential = $this->createOrder(
            $fixture['input']
        );

        $this->assertSame(409, $presential['code']);

        $this->assertSame(
            1,
            $fixture['ticket']->snapshot()->data()['reserved']
        );
    }

    public function test_commercial_presential_expiration_releases_inventory(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $created = $this->createOrder($fixture['input']);

        $this->assertSame(201, $created['code']);

        $order = $created['order'];

        $expired = new \Google\Cloud\Core\Timestamp(
            new \DateTimeImmutable('-2 minutes')
        );

        $reservation = $this->event
            ->collection('reservations')
            ->document($order['reservationId']);

        $orderRef = $this->firestore
            ->collection('orders')
            ->document($order['id']);

        $reservation->update([
            [
                'path' => 'expiresAt',
                'value' => $expired,
            ],
        ]);

        $orderRef->update([
            [
                'path' => 'expiresAt',
                'value' => $expired,
            ],
        ]);

        $fixture['seat']->update([
            [
                'path' => 'reservedUntil',
                'value' => $expired,
            ],
        ]);

        app(
            \App\Services\FirestoreTransactionService::class
        )->run(
            $this->firestore,
            function (
                \Google\Cloud\Firestore\Transaction $tx
            ) use (
                $reservation,
                $order,
                $orderRef
            ): void {
                $savedReservation = $tx
                    ->snapshot($reservation)
                    ->data();

                $savedOrder = $tx
                    ->snapshot($orderRef)
                    ->data();

                app(
                    \App\Services\SeatMapReleaseOrderValidator::class
                )->validate(
                    $savedReservation,
                    $savedOrder
                );

                $service = app(
                    \App\Services\SeatMapReservationReleaseService::class
                );

                $prepared = $service->prepare(
                    $tx,
                    $this->event,
                    $order['reservationId'],
                    $savedReservation
                );

                $service->apply(
                    $tx,
                    $prepared,
                    new \DateTimeImmutable()
                );

                $tx->update($reservation, [
                    [
                        'path' => 'status',
                        'value' => 'expired',
                    ],
                ]);

                $tx->update($orderRef, [
                    [
                        'path' => 'status',
                        'value' => 'cancelled',
                    ],
                ]);
            }
        );

        $this->assertSame(
            'available',
            $fixture['seat']->snapshot()->data()['status']
        );

        $inventory = $fixture['ticket']->snapshot()->data();

        $this->assertSame(0, $inventory['reserved']);
        $this->assertSame(0, $inventory['generalReserved']);
        $this->assertSame(0, $inventory['numberedReserved']);

        $this->assertSame(
            'cancelled',
            $orderRef->snapshot()->data()['status']
        );
    }


    // BLUEPASS_ISSUED_ACCESS_DOCUMENT_TESTS

    public function test_commercial_issued_tickets_match_saved_order(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $created = $this->createOrder($fixture['input']);

        $this->assertSame(201, $created['code']);

        $order = $created['order'];

        $issuer = $this->commercialPresentialIssuer($order);

        $paid = $this->confirmCommercialPresentialCash(
            $order,
            $issuer
        );

        $this->assertSame('paid', $paid['status']);
        $this->assertCount(3, $paid['ticketIds']);

        $savedOrder = $this->firestore
            ->collection('orders')
            ->document($order['id'])
            ->snapshot()
            ->data();

        $presenter = app(
            \App\Services\CommercialAccessPresenter::class
        );

        $numbered = 0;
        $general = 0;
        $positions = [];

        foreach ($paid['ticketIds'] as $ticketId) {

            $ticket = $this->firestore
                ->collection('tickets')
                ->document($ticketId)
                ->snapshot()
                ->data();

            $presenter->validateTicketOrder(
                $ticket,
                $savedOrder
            );

            $access = $presenter->ticket($ticket);

            $positions[] = $ticket['position'];

            $this->assertSame(
                'seat_map',
                $access['source']
            );

            $this->assertSame(
                $savedOrder['mapRevision'],
                $access['mapRevision']
            );

            $this->assertArrayNotHasKey(
                'qrTokenEncrypted',
                $access
            );

            if ($access['accessKind'] === 'numbered') {

                $numbered++;

                $this->assertSame(
                    1,
                    $ticket['position']
                );

                $this->assertSame(
                    $fixture['seatId'],
                    $access['seat']['seatId']
                );

                $this->assertSame(
                    'VIP',
                    $access['seat']['sectionName']
                );

                $this->assertSame(
                    'A',
                    $access['seat']['row']
                );

                $this->assertSame(
                    1,
                    $access['seat']['number']
                );

            } else {

                $general++;

                $this->assertContains(
                    $ticket['position'],
                    [2, 3]
                );

                $this->assertNull($access['seat']);
            }
        }

        sort($positions);

        $this->assertSame([1, 2, 3], $positions);
        $this->assertSame(1, $numbered);
        $this->assertSame(2, $general);

        $access = $presenter->order($savedOrder);

        $this->assertSame(2, $access['generalQuantity']);
        $this->assertSame(1, $access['numberedQuantity']);
    }

    public function test_commercial_issued_general_only_documents(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $input = $fixture['input'];

        $input['items'][0]['seatIds'] = [];

        $created = $this->createOrder($input);

        $this->assertSame(201, $created['code']);

        $order = $created['order'];

        $paid = $this->confirmCommercialPresentialCash(
            $order,
            $this->commercialPresentialIssuer($order)
        );

        $this->assertCount(3, $paid['ticketIds']);

        $savedOrder = $this->firestore
            ->collection('orders')
            ->document($order['id'])
            ->snapshot()
            ->data();

        $presenter = app(
            \App\Services\CommercialAccessPresenter::class
        );

        foreach ($paid['ticketIds'] as $ticketId) {

            $ticket = $this->firestore
                ->collection('tickets')
                ->document($ticketId)
                ->snapshot()
                ->data();

            $presenter->validateTicketOrder(
                $ticket,
                $savedOrder
            );

            $access = $presenter->ticket($ticket);

            $this->assertSame(
                'general',
                $access['accessKind']
            );

            $this->assertNull($access['seat']);
        }
    }

    public function test_commercial_issued_numbered_only_documents(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $input = $fixture['input'];

        $input['items'][0]['quantity'] = 1;

        $created = $this->createOrder($input);

        $this->assertSame(201, $created['code']);

        $order = $created['order'];

        $paid = $this->confirmCommercialPresentialCash(
            $order,
            $this->commercialPresentialIssuer($order)
        );

        $this->assertCount(1, $paid['ticketIds']);

        $savedOrder = $this->firestore
            ->collection('orders')
            ->document($order['id'])
            ->snapshot()
            ->data();

        $ticket = $this->firestore
            ->collection('tickets')
            ->document($paid['ticketIds'][0])
            ->snapshot()
            ->data();

        $presenter = app(
            \App\Services\CommercialAccessPresenter::class
        );

        $presenter->validateTicketOrder(
            $ticket,
            $savedOrder
        );

        $access = $presenter->ticket($ticket);

        $this->assertSame(
            'numbered',
            $access['accessKind']
        );

        $this->assertSame(
            $fixture['seatId'],
            $access['seat']['seatId']
        );

        $this->assertSame(1, $ticket['position']);
    }


    // BLUEPASS_COMMERCIAL_PRINT_INVENTORY_TESTS

    public function test_commercial_print_and_inventory_after_payment(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $created = $this->createOrder($fixture['input']);

        $this->assertSame(201, $created['code']);

        $order = $created['order'];

        $reportService = app(
            \App\Services\InventoryReportService::class
        );

        $reservedReport = $reportService->generate(
            $this->firestore,
            $this->sellerId,
            1,
            20,
            ['eventId' => $this->eventId]
        );

        $reserved = $reservedReport['summary']['commercial'];

        $this->assertSame(10, $reserved['generalCapacity']);
        $this->assertSame(1, $reserved['numberedCapacity']);
        $this->assertSame(2, $reserved['generalReserved']);
        $this->assertSame(1, $reserved['numberedReserved']);
        $this->assertSame(8, $reserved['generalAvailable']);
        $this->assertSame(0, $reserved['numberedAvailable']);

        $paid = $this->confirmCommercialPresentialCash(
            $order,
            $this->commercialPresentialIssuer($order)
        );

        $this->assertSame('paid', $paid['status']);

        $soldReport = $reportService->generate(
            $this->firestore,
            $this->sellerId,
            1,
            20,
            ['eventId' => $this->eventId]
        );

        $sold = $soldReport['summary']['commercial'];

        $this->assertSame(2, $sold['generalSold']);
        $this->assertSame(1, $sold['numberedSold']);
        $this->assertSame(0, $sold['generalReserved']);
        $this->assertSame(0, $sold['numberedReserved']);
        $this->assertSame(8, $sold['generalAvailable']);
        $this->assertSame(0, $sold['numberedAvailable']);

        $controller = new
            \App\Http\Controllers\Api\TicketPrintController();

        $qr = app(
            \App\Services\TicketQrImageService::class
        );

        foreach ($paid['ticketIds'] as $ticketId) {

            $ticket = $this->firestore
                ->collection('tickets')
                ->document($ticketId)
                ->snapshot()
                ->data();

            $request = \Illuminate\Http\Request::create(
                '/api/tickets/' . $ticketId . '/print',
                'GET'
            );

            $request->attributes->set(
                'firebase_uid',
                $this->buyerId
            );

            $request->attributes->set(
                'firebase_role',
                'customer'
            );

            $response = $controller->show(
                $request,
                $ticketId,
                $this->firestore,
                $qr
            );

            $this->assertSame(200, $response->getStatusCode());

            $html = $response->getContent();

            $this->assertStringContainsString(
                'data:image/svg+xml;base64,',
                $html
            );

            $this->assertStringNotContainsString(
                $ticket['qrTokenEncrypted'],
                $html
            );

            $this->assertStringContainsString(
                'no-store',
                $response->headers->get('Cache-Control', '')
            );

            if ($ticket['accessKind'] === 'numbered') {
                $this->assertStringContainsString(
                    'ASIENTO ASIGNADO',
                    $html
                );

                $this->assertStringContainsString('VIP', $html);

            } else {
                $this->assertStringContainsString(
                    'Sin asiento asignado',
                    $html
                );
            }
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


    // BLUEPASS_COMMERCIAL_CONCURRENCY_HELPERS

    private function commercialRace(
        array $first,
        array $second
    ): array {
        $barrier = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'bluepass-seat-race-'
            . bin2hex(random_bytes(8));

        $this->assertTrue(mkdir($barrier, 0700));

        $processes = [];

        try {
            foreach ([$first, $second] as $index => $request) {
                $request['eventId'] = $this->eventId;
                $request['sellerId'] = $this->sellerId;

                if ($request['channel'] === 'online') {
                    $reservationId = hash(
                        'sha256',
                        'seat-map:' .
                        $request['buyerId'] . ':' .
                        $request['key']
                    );
                } else {
                    $orderId = hash(
                        'sha256',
                        'presencial:' .
                        $this->sellerId . ':' .
                        $request['key']
                    );

                    $reservationId = hash(
                        'sha256',
                        'reservation:' . $orderId
                    );

                    $this->documents[] = $this->firestore
                        ->collection('orders')
                        ->document($orderId);

                    $this->documents[] = $this->firestore
                        ->collection('audit_logs')
                        ->document(hash(
                            'sha256',
                            'presential-created:' . $orderId
                        ));
                }

                $this->documents[] = $this->event
                    ->collection('reservations')
                    ->document($reservationId);

                $process = new \Symfony\Component\Process\Process(
                    [
                        PHP_BINARY,
                        base_path(
                            'tests/Support/CommercialSeatConcurrencyWorker.php'
                        ),
                        base64_encode(json_encode(
                            $request,
                            JSON_THROW_ON_ERROR
                        )),
                        $barrier,
                        (string) ($index + 1),
                    ],
                    base_path(),
                    [
                        'APP_ENV' => 'testing',
                        'FIRESTORE_EMULATOR_HOST' => '127.0.0.1:8080',
                        'GOOGLE_CLOUD_PROJECT' => 'demo-bluepass-hu04',
                        'BLUEPASS_FIRESTORE_TRANSPORT' => 'rest',
                        'BLUEPASS_FIRESTORE_SELF_SIGNED_JWT' => 'false',
                        'BLUEPASS_PURCHASE_EMAILS_ENABLED' => 'false',
                        'BLUEPASS_PURCHASE_EMAIL_AUTOMATION_ENABLED' => 'false',
                        'MAIL_MAILER' => 'array',
                    ]
                );

                $process->setTimeout(120);

                $processes[] = $process;
            }

            foreach ($processes as $process) {
                $process->start();
            }

            $deadline = microtime(true) + 30;

            while (true) {
                clearstatcache();

                if (
                    is_file($barrier . DIRECTORY_SEPARATOR . 'ready-1') &&
                    is_file($barrier . DIRECTORY_SEPARATOR . 'ready-2')
                ) {
                    break;
                }

                foreach ($processes as $process) {
                    $this->assertTrue(
                        $process->isRunning(),
                        $process->getErrorOutput() .
                        $process->getOutput()
                    );
                }

                if (microtime(true) >= $deadline) {
                    $this->fail(
                        'Concurrency workers were not synchronized.'
                    );
                }

                usleep(10000);
            }

            $this->assertNotFalse(
                file_put_contents(
                    $barrier . DIRECTORY_SEPARATOR . 'start',
                    'start'
                )
            );

            $results = [];

            foreach ($processes as $process) {
                $process->wait();

                $this->assertTrue(
                    $process->isSuccessful(),
                    $process->getErrorOutput() .
                    $process->getOutput()
                );

                $result = json_decode(
                    trim($process->getOutput()),
                    true,
                    512,
                    JSON_THROW_ON_ERROR
                );

                $this->assertIsArray($result);
                $this->assertArrayHasKey('code', $result);

                $results[] = $result;
            }

            return $results;

        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }

            foreach (['ready-1', 'ready-2', 'start'] as $file) {
                $filename = $barrier . DIRECTORY_SEPARATOR . $file;

                if (is_file($filename)) {
                    unlink($filename);
                }
            }

            if (is_dir($barrier)) {
                rmdir($barrier);
            }
        }
    }

    private function commercialRaceRequest(
        array $fixture,
        string $channel,
        string $buyerId,
        string $key,
        int $quantity = 1,
        bool $numbered = true
    ): array {
        return [
            'channel' => $channel,
            'buyerId' => $buyerId,
            'key' => $key,
            'items' => [
                [
                    'ticketTypeId' => $fixture['typeId'],
                    'quantity' => $quantity,
                    'seatIds' => $numbered
                        ? [$fixture['seatId']]
                        : [],
                ],
            ],
        ];
    }



    // BLUEPASS_COMMERCIAL_CONCURRENCY_TESTS

    private function commercialRaceDocuments(
        array $results,
        array $fixture,
        int $general,
        int $numbered,
        array $expectedCodes
    ): void {
        $codes = array_column($results, 'code');

        sort($codes);
        sort($expectedCodes);

        $this->assertSame(
            $expectedCodes,
            $codes,
            json_encode(
                $results,
                JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR
            )
        );

        $created = array_values(array_filter(
            $results,
            static fn (array $result): bool =>
                $result['code'] === 201
        ));

        $this->assertCount(1, $created);

        $winner = $created[0];

        $reservationId = $winner['channel'] === 'online'
            ? $winner['reservation']['id']
            : $winner['order']['reservationId'];

        $reservations = [];

        foreach (
            $this->event
                ->collection('reservations')
                ->documents() as $snapshot
        ) {
            if ($snapshot->exists()) {
                $reservations[$snapshot->id()] =
                    $snapshot->data();
            }
        }

        $this->assertCount(1, $reservations);

        $this->assertArrayHasKey(
            $reservationId,
            $reservations
        );

        $reservation = $reservations[$reservationId];

        $this->assertSame(
            'active',
            $reservation['status']
        );

        $this->assertSame(
            $winner['workerBuyerId'],
            $reservation['userId']
        );

        $this->assertSame(
            $general + $numbered,
            $reservation['quantity']
        );

        $this->assertSame(
            $general,
            $reservation['generalQuantity']
        );

        $this->assertSame(
            $numbered,
            $reservation['numberedQuantity']
        );

        $inventory = $fixture['ticket']
            ->snapshot()->data();

        $this->assertSame(11, $inventory['capacity']);
        $this->assertSame(0, $inventory['sold']);

        $this->assertSame(
            $general + $numbered,
            $inventory['reserved']
        );

        $this->assertSame(
            $general,
            $inventory['generalReserved']
        );

        $this->assertSame(
            $numbered,
            $inventory['numberedReserved']
        );

        $this->assertSame(0, $inventory['generalSold']);
        $this->assertSame(0, $inventory['numberedSold']);

        $this->assertLessThanOrEqual(
            $inventory['generalCapacity'],
            $inventory['generalReserved']
        );

        $this->assertLessThanOrEqual(
            $inventory['numberedCapacity'],
            $inventory['numberedReserved']
        );

        $seat = $fixture['seat']->snapshot()->data();

        if ($numbered === 1) {
            $this->assertSame(
                'reserved',
                $seat['status']
            );

            $this->assertSame(
                $reservationId,
                $seat['reservationId']
            );
        } else {
            $this->assertSame(
                'available',
                $seat['status']
            );

            $this->assertNull($seat['reservationId']);
        }

        $this->assertNull($seat['orderId']);

        $orders = [];

        foreach (
            $this->firestore
                ->collection('orders')
                ->where('eventId', '=', $this->eventId)
                ->documents() as $snapshot
        ) {
            if ($snapshot->exists()) {
                $orders[$snapshot->id()] = $snapshot->data();
            }
        }

        $audits = [];

        foreach (
            $this->firestore
                ->collection('audit_logs')
                ->where('eventId', '=', $this->eventId)
                ->documents() as $snapshot
        ) {
            if ($snapshot->exists()) {
                $audits[$snapshot->id()] = $snapshot->data();
            }
        }

        if ($winner['channel'] === 'presencial') {
            $orderId = $winner['order']['id'];

            $this->assertCount(1, $orders);
            $this->assertArrayHasKey($orderId, $orders);

            $order = $orders[$orderId];

            $this->assertSame('pending', $order['status']);
            $this->assertSame('seat_map', $order['source']);
            $this->assertSame('presencial', $order['channel']);

            $this->assertSame(
                $reservationId,
                $order['reservationId']
            );

            $this->assertSame(
                $orderId,
                $reservation['orderId']
            );

            $this->assertSame(
                $general + $numbered,
                $order['quantity']
            );

            $this->assertSame(
                $general,
                $order['generalQuantity']
            );

            $this->assertSame(
                $numbered,
                $order['numberedQuantity']
            );

            $this->assertSame(
                ($general + $numbered) * 10000,
                $order['subtotal']
            );

            $this->assertSame(
                $order['subtotal'] + $order['fees'],
                $order['total']
            );

            $this->assertCount(1, $audits);

            $auditId = hash(
                'sha256',
                'presential-created:' . $orderId
            );

            $this->assertArrayHasKey(
                $auditId,
                $audits
            );

            $this->assertSame(
                $orderId,
                $audits[$auditId]['resourceId']
            );

            $ticketIds = app(
                \App\Services\TicketIdGenerator::class
            )->generateForOrder(
                $orderId,
                $order['quantity']
            );

            foreach ($ticketIds as $ticketId) {
                $this->assertFalse(
                    $this->firestore
                        ->collection('tickets')
                        ->document($ticketId)
                        ->snapshot()
                        ->exists()
                );
            }

        } else {
            $this->assertCount(0, $orders);
            $this->assertCount(0, $audits);
            $this->assertNull($reservation['orderId']);
        }

        foreach ($results as $result) {
            if ($result['code'] !== 200) {
                continue;
            }

            $this->assertTrue($result['idempotent']);

            $replayedId = $result['channel'] === 'online'
                ? $result['reservation']['id']
                : $result['order']['reservationId'];

            $this->assertSame(
                $reservationId,
                $replayedId
            );

            if ($winner['channel'] === 'presencial') {
                $this->assertSame(
                    $winner['order']['id'],
                    $result['order']['id']
                );
            }
        }
    }

    public function test_commercial_race_online_against_presential(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $otherBuyer = $this->buyerId . '-race-other';

        $this->createUser($otherBuyer, 'customer');

        $results = $this->commercialRace(
            $this->commercialRaceRequest(
                $fixture,
                'online',
                $this->buyerId,
                'race-online-first'
            ),
            $this->commercialRaceRequest(
                $fixture,
                'presencial',
                $otherBuyer,
                'race-presential-second'
            )
        );

        $this->commercialRaceDocuments(
            $results,
            $fixture,
            0,
            1,
            [201, 409]
        );
    }

    public function test_commercial_race_two_presential_orders(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $otherBuyer = $this->buyerId . '-race-other';

        $this->createUser($otherBuyer, 'customer');

        $results = $this->commercialRace(
            $this->commercialRaceRequest(
                $fixture,
                'presencial',
                $this->buyerId,
                'race-presential-first'
            ),
            $this->commercialRaceRequest(
                $fixture,
                'presencial',
                $otherBuyer,
                'race-presential-second'
            )
        );

        $this->commercialRaceDocuments(
            $results,
            $fixture,
            0,
            1,
            [201, 409]
        );
    }

    public function test_commercial_race_two_online_reservations(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $otherBuyer = $this->buyerId . '-race-other';

        $this->createUser($otherBuyer, 'customer');

        $results = $this->commercialRace(
            $this->commercialRaceRequest(
                $fixture,
                'online',
                $this->buyerId,
                'race-online-first'
            ),
            $this->commercialRaceRequest(
                $fixture,
                'online',
                $otherBuyer,
                'race-online-second'
            )
        );

        $this->commercialRaceDocuments(
            $results,
            $fixture,
            0,
            1,
            [201, 409]
        );
    }

    public function test_commercial_race_general_capacity(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $otherBuyer = $this->buyerId . '-race-other';

        $this->createUser($otherBuyer, 'customer');

        $results = $this->commercialRace(
            $this->commercialRaceRequest(
                $fixture,
                'online',
                $this->buyerId,
                'race-general-online',
                6,
                false
            ),
            $this->commercialRaceRequest(
                $fixture,
                'presencial',
                $otherBuyer,
                'race-general-presential',
                6,
                false
            )
        );

        $this->commercialRaceDocuments(
            $results,
            $fixture,
            6,
            0,
            [201, 409]
        );
    }

    public function test_commercial_race_presential_idempotency(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $request = $this->commercialRaceRequest(
            $fixture,
            'presencial',
            $this->buyerId,
            'race-presential-same-key',
            3,
            true
        );

        $results = $this->commercialRace(
            $request,
            $request
        );

        $this->commercialRaceDocuments(
            $results,
            $fixture,
            2,
            1,
            [200, 201]
        );
    }

    public function test_commercial_race_online_idempotency(): void
    {
        $fixture = $this->prepareCommercialPresentialInventory();

        $request = $this->commercialRaceRequest(
            $fixture,
            'online',
            $this->buyerId,
            'race-online-same-key',
            3,
            true
        );

        $results = $this->commercialRace(
            $request,
            $request
        );

        $this->commercialRaceDocuments(
            $results,
            $fixture,
            2,
            1,
            [200, 201]
        );
    }

}