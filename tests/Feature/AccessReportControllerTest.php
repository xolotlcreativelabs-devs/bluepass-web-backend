<?php

namespace Tests\Feature;

use App\Services\AccessReportService;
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

class AccessReportControllerTest extends TestCase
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

        $this->prefix = 'access-report-test-' .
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
            ->with('access-report-test-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(Auth::class, $auth);

        $this->withToken(
            'access-report-test-token'
        );
    }

    private function endpoints(): array
    {
        return [
            '/api/admin/reports/access',
            '/api/seller/reports/access',
        ];
    }

    private function eventDocument(string $eventId)
    {
        return $this->firestore
            ->collection('events')
            ->document($eventId);
    }

    private function orderDocument(string $orderId)
    {
        return $this->firestore
            ->collection('orders')
            ->document($orderId);
    }

    private function ticketDocument(string $ticketId)
    {
        return $this->firestore
            ->collection('tickets')
            ->document($ticketId);
    }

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
                'date' => $this->timestamp('-1 hour'),
                'endAt' => $this->timestamp('+3 hours'),
                'createdAt' => $this->timestamp('-10 days'),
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
                'createdAt' => $this->timestamp('-10 days'),
                'updatedAt' => $this->timestamp(),
            ], $changes),
            $typeId
        );
    }

    /**
     * Preparar un pedido pagado y sus boletos individuales.
     *
     * Los boletos no guardan sellerId de manera obligatoria.
     */
    private function createPurchase(
        string $eventId,
        array $ticketDefinitions,
        ?string $sellerId = null,
        array $orderChanges = []
    ): array {
        $sellerId ??= $this->sellerId;

        $orderId = $this->newId();

        $ticketIds = [];

        $quantities = [];

        foreach ($ticketDefinitions as $definition) {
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

        $quantity = count($ticketDefinitions);

        $paidAt = $this->timestamp('-2 hours');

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
            'paymentReference' => 'payment-' . $orderId,
            'createdAt' => $this->timestamp('-3 hours'),
            'paidAt' => $paidAt,
            'updatedAt' => $paidAt,
        ];

        // Compatibilidad con pedidos de una sola categoria.
        if (count($items) === 1) {
            $order['ticketTypeId'] =
                $items[0]['ticketTypeId'];
        }

        $this->createDocument(
            'orders',
            array_merge($order, $orderChanges),
            $orderId
        );

        $paymentReference = $order['paymentReference'];

        $this->createDocument(
            'paymentReferences',
            [
                'orderId' => $orderId,
                'paymentReference' => $paymentReference,
                'createdAt' => $paidAt,
            ],
            hash('sha256', $paymentReference)
        );

        foreach ($ticketDefinitions as $index => $definition) {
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
                    ? $this->timestamp('-30 minutes')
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

    private function createSinglePurchase(
        string $eventId,
        string $typeId,
        array $ticketChanges = [],
        array $orderChanges = [],
        ?string $sellerId = null
    ): array {
        return $this->createPurchase(
            $eventId,
            [
                array_merge([
                    'ticketTypeId' => $typeId,
                ], $ticketChanges),
            ],
            $sellerId,
            $orderChanges
        );
    }

    private function report(
        string $endpoint = '/api/seller/reports/access'
    ): array {
        return $this->getJson($endpoint)
            ->assertStatus(200)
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

    private function assertAccessRate(
        array $report,
        float $expected,
        string $path = 'summary.accessRate'
    ): void {
        $actual = data_get($report, $path);

        $this->assertTrue(
            is_int($actual) || is_float($actual)
        );

        $this->assertEqualsWithDelta(
            $expected,
            (float) $actual,
            0.001
        );
    }

    private function assertInconsistentTicket(): void
    {
        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.totalTickets' => 1,
            'summary.inconsistentTickets' => 1,
            'summary.usedTickets' => 0,
            'summary.validTickets' => 0,
            'summary.eligibleTickets' => 0,
            'summary.accessRate' => null,
            'summary.isConsistent' => false,
        ]);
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

    public function test_seller_cannot_access_admin_report(): void
    {
        $this->getJson(
            '/api/admin/reports/access'
        )->assertStatus(403);
    }

    public function test_admin_cannot_access_seller_report(): void
    {
        $this->authenticate($this->adminId);

        $this->getJson(
            '/api/seller/reports/access'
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
            '/api/seller/reports/access'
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
            '/api/admin/reports/access'
        )->assertStatus(403);
    }

    public function test_disabled_firebase_user_cannot_access(): void
    {
        $this->authenticate(
            $this->sellerId,
            disabled: true
        );

        $this->getJson(
            '/api/seller/reports/access'
        )->assertStatus(403);
    }

    public function test_unverified_user_cannot_access(): void
    {
        $this->authenticate(
            $this->sellerId,
            emailVerified: false
        );

        $this->getJson(
            '/api/seller/reports/access'
        )->assertStatus(403);
    }

    public function test_admin_can_access_report(): void
    {
        $this->authenticate($this->adminId);

        $this->getJson(
            '/api/admin/reports/access'
        )->assertStatus(200)
            ->assertJsonPath('report.scope', 'admin')
            ->assertJsonPath('report.type', 'access');
    }

    public function test_seller_can_access_report(): void
    {
        $this->getJson(
            '/api/seller/reports/access'
        )->assertStatus(200)
            ->assertJsonPath('report.scope', 'seller')
            ->assertJsonPath('report.type', 'access');
    }

    public function test_report_has_expected_contract(): void
    {
        $event = $this->createEvent();

        $this->createTicketType($event);

        $this->getJson(
            '/api/seller/reports/access'
        )->assertStatus(200)
            ->assertJsonStructure([
                'message',
                'report' => [
                    'generatedAt',
                    'scope',
                    'type',
                    'summary' => [
                        'totalEvents',
                        'totalTickets',
                        'validTickets',
                        'usedTickets',
                        'cancelledTickets',
                        'unknownTickets',
                        'inconsistentTickets',
                        'eligibleTickets',
                        'accessRate',
                        'isConsistent',
                    ],
                    'records' => [
                        '*' => [
                            'eventId',
                            'eventName',
                            'sellerId',
                            'totalTickets',
                            'validTickets',
                            'usedTickets',
                            'cancelledTickets',
                            'unknownTickets',
                            'inconsistentTickets',
                            'eligibleTickets',
                            'accessRate',
                            'isConsistent',
                            'ticketTypes' => [
                                '*' => [
                                    'ticketTypeId',
                                    'ticketTypeName',
                                    'totalTickets',
                                    'validTickets',
                                    'usedTickets',
                                    'cancelledTickets',
                                    'unknownTickets',
                                    'inconsistentTickets',
                                    'eligibleTickets',
                                    'accessRate',
                                    'isConsistent',
                                ],
                            ],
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
                    'accessPolicy' => [
                        'source',
                        'requiresPaidOrder',
                        'requiresValidUsageTimestamp',
                        'countsUniqueTicketDocuments',
                        'modifiesInventory',
                        'validatesQr',
                        'scannerVerified',
                        'providerReconciled',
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

        $type = $this->createTicketType($foreign);

        $this->createSinglePurchase(
            $foreign,
            $type,
            ['status' => 'used'],
            [],
            $this->otherSellerId
        );

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.totalEvents' => 0,
            'summary.totalTickets' => 0,
            'summary.usedTickets' => 0,
            'summary.validTickets' => 0,
            'summary.eligibleTickets' => 0,
            'summary.accessRate' => null,
            'summary.isConsistent' => true,
            'count' => 0,
        ]);

        $this->assertSame([], $report['records']);
    }

    public function test_event_without_tickets_is_counted(): void
    {
        $this->createEvent();

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.totalEvents' => 1,
            'summary.totalTickets' => 0,
            'summary.accessRate' => null,
            'count' => 1,
        ]);

        $this->assertSame(
            [],
            $report['records'][0]['ticketTypes']
        );
    }

    public function test_ticket_type_without_tickets_has_zero_counts(): void
    {
        $event = $this->createEvent();

        $this->createTicketType($event);

        $report = $this->report();

        $this->assertIndicators($report, [
            'records.0.ticketTypes.0.totalTickets' => 0,
            'records.0.ticketTypes.0.usedTickets' => 0,
            'records.0.ticketTypes.0.validTickets' => 0,
            'records.0.ticketTypes.0.accessRate' => null,
        ]);
    }

    public function test_valid_tickets_are_counted_without_seller_field(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $purchase = $this->createSinglePurchase(
            $event,
            $type
        );

        $ticket = $this->ticketDocument(
            $purchase['ticketIds'][0]
        )->snapshot()->data();

        $this->assertArrayNotHasKey(
            'sellerId',
            $ticket
        );

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.totalTickets' => 1,
            'summary.validTickets' => 1,
            'summary.usedTickets' => 0,
            'summary.eligibleTickets' => 1,
            'summary.isConsistent' => true,
        ]);

        $this->assertAccessRate($report, 0.0);
    }

    public function test_used_tickets_are_counted(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createSinglePurchase(
            $event,
            $type,
            ['status' => 'used']
        );

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.totalTickets' => 1,
            'summary.usedTickets' => 1,
            'summary.validTickets' => 0,
            'summary.isConsistent' => true,
        ]);

        $this->assertAccessRate($report, 100.0);
    }

    public function test_access_rate_is_calculated_correctly(): void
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

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.totalTickets' => 3,
            'summary.usedTickets' => 2,
            'summary.validTickets' => 1,
            'summary.eligibleTickets' => 3,
        ]);

        $this->assertAccessRate($report, 66.67);
    }

    public function test_cancelled_tickets_are_excluded_from_rate(): void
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
                'status' => 'valid',
            ],
            [
                'ticketTypeId' => $type,
                'status' => 'cancelled',
            ],
        ]);

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.totalTickets' => 3,
            'summary.cancelledTickets' => 1,
            'summary.eligibleTickets' => 2,
        ]);

        $this->assertAccessRate($report, 50.0);
    }

    public function test_unknown_ticket_status_is_detected(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createSinglePurchase(
            $event,
            $type,
            ['status' => 'invalid-status']
        );

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.unknownTickets' => 1,
            'summary.usedTickets' => 0,
            'summary.eligibleTickets' => 0,
            'summary.isConsistent' => false,
            'summary.accessRate' => null,
        ]);
    }

    public function test_used_ticket_without_timestamp_is_inconsistent(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createSinglePurchase(
            $event,
            $type,
            [
                'status' => 'used',
                'usedAt' => null,
            ]
        );

        $this->assertInconsistentTicket();
    }

    public function test_future_usage_timestamp_is_inconsistent(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createSinglePurchase(
            $event,
            $type,
            [
                'status' => 'used',
                'usedAt' => $this->timestamp('+1 day'),
            ]
        );

        $this->assertInconsistentTicket();
    }

    public function test_usage_before_issuance_is_inconsistent(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createSinglePurchase(
            $event,
            $type,
            [
                'status' => 'used',
                'usedAt' => $this->timestamp('-5 hours'),
            ]
        );

        $this->assertInconsistentTicket();
    }

    public function test_invalid_usage_timestamp_is_inconsistent(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createSinglePurchase(
            $event,
            $type,
            [
                'status' => 'used',
                'usedAt' => 'invalid-date',
            ]
        );

        $this->assertInconsistentTicket();
    }

    public function test_valid_ticket_with_usage_timestamp_is_inconsistent(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createSinglePurchase(
            $event,
            $type,
            [
                'status' => 'valid',
                'usedAt' => $this->timestamp('-1 minute'),
            ]
        );

        $this->assertInconsistentTicket();
    }

    public function test_cancelled_ticket_with_usage_timestamp_is_inconsistent(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createSinglePurchase(
            $event,
            $type,
            [
                'status' => 'cancelled',
                'usedAt' => $this->timestamp('-1 minute'),
            ]
        );

        $this->assertInconsistentTicket();
    }

    public function test_missing_issuance_timestamp_is_inconsistent(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createSinglePurchase(
            $event,
            $type,
            ['issuedAt' => null]
        );

        $this->assertInconsistentTicket();
    }

    public function test_future_issuance_timestamp_is_inconsistent(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createSinglePurchase(
            $event,
            $type,
            ['issuedAt' => $this->timestamp('+1 day')]
        );

        $this->assertInconsistentTicket();
    }

    public function test_missing_payment_timestamp_is_inconsistent(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createSinglePurchase(
            $event,
            $type,
            [],
            ['paidAt' => null]
        );

        $this->assertInconsistentTicket();
    }

    public function test_payment_after_issuance_is_inconsistent(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createSinglePurchase(
            $event,
            $type,
            [],
            ['paidAt' => $this->timestamp('-1 minute')]
        );

        $this->assertInconsistentTicket();
    }

    public function test_ticket_without_existing_order_is_inconsistent(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createSinglePurchase(
            $event,
            $type,
            ['orderId' => $this->newId()]
        );

        $this->assertInconsistentTicket();
    }

    public function test_pending_order_cannot_generate_access(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createSinglePurchase(
            $event,
            $type,
            ['status' => 'used'],
            ['status' => 'pending']
        );

        $this->assertInconsistentTicket();
    }

    public function test_cancelled_order_cannot_generate_access(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createSinglePurchase(
            $event,
            $type,
            ['status' => 'used'],
            ['status' => 'cancelled']
        );

        $this->assertInconsistentTicket();
    }

    public function test_order_from_another_event_is_inconsistent(): void
    {
        $event = $this->createEvent();

        $foreign = $this->createEvent(
            $this->otherSellerId
        );

        $type = $this->createTicketType($event);

        $this->createSinglePurchase(
            $event,
            $type,
            [],
            ['eventId' => $foreign]
        );

        $this->assertInconsistentTicket();
    }

    public function test_order_from_another_seller_is_inconsistent(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createSinglePurchase(
            $event,
            $type,
            [],
            ['sellerId' => $this->otherSellerId]
        );

        $this->assertInconsistentTicket();
    }

    public function test_ticket_with_conflicting_seller_is_inconsistent(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createSinglePurchase(
            $event,
            $type,
            ['sellerId' => $this->otherSellerId]
        );

        $this->assertInconsistentTicket();
    }

    public function test_ticket_buyer_must_match_order_buyer(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createSinglePurchase(
            $event,
            $type,
            ['userId' => $this->newId()]
        );

        $this->assertInconsistentTicket();
    }

    public function test_ticket_position_must_be_valid(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createSinglePurchase(
            $event,
            $type,
            ['position' => 0]
        );

        $this->assertInconsistentTicket();
    }

    public function test_ticket_position_cannot_exceed_order_quantity(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createSinglePurchase(
            $event,
            $type,
            ['position' => 2]
        );

        $this->assertInconsistentTicket();
    }

    public function test_ticket_must_be_registered_in_order(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createSinglePurchase(
            $event,
            $type,
            [],
            [
                'issuedTicketIds' => [
                    $this->newId(),
                ],
            ]
        );

        $this->assertInconsistentTicket();
    }

    public function test_issued_ticket_count_must_match_quantity(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createSinglePurchase(
            $event,
            $type,
            [],
            ['quantity' => 2]
        );

        $this->assertInconsistentTicket();
    }

    public function test_duplicate_issued_ticket_ids_are_rejected(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $purchase = $this->createPurchase($event, [
            ['ticketTypeId' => $type],
            ['ticketTypeId' => $type],
        ]);

        $ticketId = $purchase['ticketIds'][0];

        $this->orderDocument($purchase['orderId'])
            ->update([
                [
                    'path' => 'issuedTicketIds',
                    'value' => [$ticketId, $ticketId],
                ],
            ]);

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.totalTickets' => 2,
            'summary.inconsistentTickets' => 2,
            'summary.validTickets' => 0,
            'summary.usedTickets' => 0,
            'summary.isConsistent' => false,
        ]);
    }

    public function test_extra_ticket_document_is_not_counted_as_access(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $purchase = $this->createSinglePurchase(
            $event,
            $type,
            ['status' => 'used']
        );

        $ticket = $this->ticketDocument(
            $purchase['ticketIds'][0]
        )->snapshot()->data();

        // Crear una copia con otro identificador.
        $this->createDocument(
            'tickets',
            $ticket
        );

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.totalTickets' => 2,
            'summary.usedTickets' => 1,
            'summary.inconsistentTickets' => 1,
        ]);
    }

    public function test_missing_ticket_type_is_inconsistent(): void
    {
        $event = $this->createEvent();

        $type = $this->newId();

        $this->createSinglePurchase(
            $event,
            $type
        );

        $this->assertInconsistentTicket();
    }

    public function test_ticket_type_must_be_included_in_order(): void
    {
        $event = $this->createEvent();

        $first = $this->createTicketType($event);

        $second = $this->createTicketType($event);

        $purchase = $this->createSinglePurchase(
            $event,
            $first
        );

        $this->ticketDocument(
            $purchase['ticketIds'][0]
        )->update([
            [
                'path' => 'ticketTypeId',
                'value' => $second,
            ],
        ]);

        $this->assertInconsistentTicket();
    }

    public function test_traditional_order_without_items_is_supported(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $purchase = $this->createSinglePurchase(
            $event,
            $type
        );

        $orderReference = $this->orderDocument(
            $purchase['orderId']
        );

        $order = $orderReference
            ->snapshot()
            ->data();

        unset($order['items']);

        $orderReference->set($order);

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.totalTickets' => 1,
            'summary.validTickets' => 1,
            'summary.inconsistentTickets' => 0,
        ]);
    }

    public function test_multiple_ticket_categories_are_counted_separately(): void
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
                'status' => 'valid',
            ],
            [
                'ticketTypeId' => $vip,
                'status' => 'used',
            ],
        ]);

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.totalTickets' => 3,
            'summary.usedTickets' => 2,
            'summary.validTickets' => 1,
            'records.0.ticketTypes.0.ticketTypeId' => 'general',
            'records.0.ticketTypes.0.usedTickets' => 1,
            'records.0.ticketTypes.0.validTickets' => 1,
            'records.0.ticketTypes.1.ticketTypeId' => 'vip',
            'records.0.ticketTypes.1.usedTickets' => 1,
        ]);

        $this->assertAccessRate(
            $report,
            50.0,
            'records.0.ticketTypes.0.accessRate'
        );

        $this->assertAccessRate(
            $report,
            100.0,
            'records.0.ticketTypes.1.accessRate'
        );
    }

    public function test_seller_only_counts_owned_events(): void
    {
        $owned = $this->createEvent();

        $foreign = $this->createEvent(
            $this->otherSellerId
        );

        $ownType = $this->createTicketType($owned);

        $foreignType = $this->createTicketType($foreign);

        $this->createSinglePurchase(
            $owned,
            $ownType
        );

        $this->createSinglePurchase(
            $foreign,
            $foreignType,
            ['status' => 'used'],
            [],
            $this->otherSellerId
        );

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.totalEvents' => 1,
            'summary.totalTickets' => 1,
            'summary.validTickets' => 1,
            'summary.usedTickets' => 0,
            'records.0.eventId' => $owned,
        ]);
    }

    public function test_admin_counts_access_from_multiple_sellers(): void
    {
        $this->authenticate($this->adminId);

        $endpoint = '/api/admin/reports/access';

        $before = $this->report($endpoint);

        $first = $this->createEvent();

        $second = $this->createEvent(
            $this->otherSellerId
        );

        $firstType = $this->createTicketType($first);

        $secondType = $this->createTicketType($second);

        $this->createSinglePurchase(
            $first,
            $firstType,
            ['status' => 'used']
        );

        $this->createSinglePurchase(
            $second,
            $secondType,
            ['status' => 'valid'],
            [],
            $this->otherSellerId
        );

        $after = $this->report($endpoint);

        foreach ([
            'totalEvents' => 2,
            'totalTickets' => 2,
            'usedTickets' => 1,
            'validTickets' => 1,
        ] as $field => $expected) {
            $this->assertSame(
                $expected,
                $after['summary'][$field] -
                $before['summary'][$field]
            );
        }
    }

    public function test_changed_owner_prevents_previous_seller_access(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createSinglePurchase(
            $event,
            $type,
            ['status' => 'used']
        );

        $before = $this->report();

        $this->assertIndicators($before, [
            'summary.usedTickets' => 1,
        ]);

        $this->eventDocument($event)
            ->update([
                [
                    'path' => 'sellerId',
                    'value' => $this->otherSellerId,
                ],
            ]);

        $after = $this->report();

        $this->assertIndicators($after, [
            'summary.totalEvents' => 0,
            'summary.totalTickets' => 0,
            'summary.usedTickets' => 0,
        ]);
    }

    public function test_deleted_event_tickets_are_excluded(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $this->createSinglePurchase(
            $event,
            $type,
            ['status' => 'used']
        );

        $this->eventDocument($event)->delete();

        $report = $this->report();

        $this->assertIndicators($report, [
            'summary.totalEvents' => 0,
            'summary.totalTickets' => 0,
            'summary.usedTickets' => 0,
        ]);
    }

    public function test_pagination_preserves_general_totals(): void
    {
        $ids = [];

        foreach (['a', 'b', 'c'] as $suffix) {
            $event = $this->createEvent(
                $this->sellerId,
                [],
                $this->prefix . '-event-' . $suffix
            );

            $ids[] = $event;

            $type = $this->createTicketType($event);

            $this->createSinglePurchase(
                $event,
                $type,
                ['status' => 'used']
            );
        }

        $first = $this->report(
            '/api/seller/reports/access?page=1&limit=2'
        );

        $second = $this->report(
            '/api/seller/reports/access?page=2&limit=2'
        );

        $this->assertSame(
            array_slice($ids, 0, 2),
            array_column(
                $first['records'],
                'eventId'
            )
        );

        $this->assertSame(
            array_slice($ids, 2),
            array_column(
                $second['records'],
                'eventId'
            )
        );

        $this->assertIndicators($first, [
            'summary.usedTickets' => 3,
            'pagination.matched' => 3,
            'pagination.hasMore' => true,
            'pagination.nextPage' => 2,
        ]);

        $this->assertIndicators($second, [
            'summary.usedTickets' => 3,
            'pagination.hasMore' => false,
            'pagination.nextPage' => null,
        ]);
    }

    public function test_page_beyond_results_returns_empty_records(): void
    {
        $this->createEvent();

        $report = $this->report(
            '/api/seller/reports/access?page=10&limit=2'
        );

        $this->assertSame([], $report['records']);

        $this->assertIndicators($report, [
            'summary.totalEvents' => 1,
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
                '/api/seller/reports/access?' . $query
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
                '/api/seller/reports/access?' . $query
            )->assertStatus(422);
        }
    }

    public function test_request_body_with_fields_is_rejected(): void
    {
        $this->json(
            'GET',
            '/api/seller/reports/access',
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
                '/api/seller/reports/access',
                [],
                [],
                [],
                [
                    'CONTENT_TYPE' => 'application/json',
                    'HTTP_ACCEPT' => 'application/json',
                    'HTTP_AUTHORIZATION' =>
                        'Bearer access-report-test-token',
                ],
                $content
            )->assertStatus(200);
        }
    }

    public function test_malformed_json_body_is_rejected(): void
    {
        $this->call(
            'GET',
            '/api/seller/reports/access',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_AUTHORIZATION' =>
                    'Bearer access-report-test-token',
            ],
            '{"invalid":'
        )->assertStatus(422);
    }

    public function test_private_ticket_information_is_not_exposed(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event);

        $purchase = $this->createSinglePurchase(
            $event,
            $type,
            [
                'status' => 'used',
                'privateData' => 'PRIVATE_TICKET_DATA',
            ],
            [
                'buyer' => [
                    'name' => 'PRIVATE_BUYER_NAME',
                    'email' => 'private@example.com',
                ],
            ]
        );

        $response = $this->getJson(
            '/api/seller/reports/access'
        )->assertStatus(200);

        foreach ([
            $this->customerId,
            $purchase['orderId'],
            $purchase['ticketIds'][0],
            'PRIVATE_QR_HASH',
            'PRIVATE_QR_ENCRYPTED',
            'PRIVATE_TICKET_DATA',
            'PRIVATE_BUYER_NAME',
            'private@example.com',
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

        $type = $this->createTicketType(
            $foreign,
            ['name' => 'PRIVATE_FOREIGN_TYPE']
        );

        $this->createSinglePurchase(
            $foreign,
            $type,
            ['status' => 'used'],
            [],
            $this->otherSellerId
        );

        $response = $this->getJson(
            '/api/seller/reports/access'
        )->assertStatus(200);

        foreach ([
            $foreign,
            $this->otherSellerId,
            'PRIVATE_FOREIGN_EVENT',
            'PRIVATE_FOREIGN_TYPE',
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
            '/api/seller/reports/access'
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

    public function test_report_does_not_modify_ticket_order_or_inventory(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event, [
            'capacity' => 100,
            'sold' => 1,
            'reserved' => 0,
        ]);

        $purchase = $this->createSinglePurchase(
            $event,
            $type,
            ['status' => 'used']
        );

        $references = [
            $this->eventDocument($event),
            $this->eventDocument($event)
                ->collection('ticketTypes')
                ->document($type),
            $this->orderDocument(
                $purchase['orderId']
            ),
            $this->ticketDocument(
                $purchase['ticketIds'][0]
            ),
        ];

        $before = [];

        foreach ($references as $reference) {
            $before[] = $reference
                ->snapshot()
                ->data();
        }

        $this->report();

        foreach ($references as $index => $reference) {
            $this->assertEquals(
                $before[$index],
                $reference->snapshot()->data()
            );
        }
    }

    public function test_ticket_usage_does_not_change_inventory_totals(): void
    {
        $event = $this->createEvent();

        $type = $this->createTicketType($event, [
            'capacity' => 100,
            'sold' => 2,
            'reserved' => 0,
        ]);

        $purchase = $this->createPurchase($event, [
            ['ticketTypeId' => $type],
            ['ticketTypeId' => $type],
        ]);

        $inventoryEndpoint =
            '/api/seller/reports/inventory';

        $beforeInventory = $this->report(
            $inventoryEndpoint
        );

        $beforeAccess = $this->report();

        $this->assertIndicators($beforeAccess, [
            'summary.validTickets' => 2,
            'summary.usedTickets' => 0,
        ]);

        // Simular un uso registrado sin ejecutar un escaner.
        $this->ticketDocument(
            $purchase['ticketIds'][0]
        )->update([
            [
                'path' => 'status',
                'value' => 'used',
            ],
            [
                'path' => 'usedAt',
                'value' => $this->timestamp(),
            ],
        ]);

        $afterAccess = $this->report();

        $afterInventory = $this->report(
            $inventoryEndpoint
        );

        $this->assertIndicators($afterAccess, [
            'summary.validTickets' => 1,
            'summary.usedTickets' => 1,
        ]);

        $this->assertSame(
            $beforeInventory['summary'],
            $afterInventory['summary']
        );

        $this->assertIndicators($afterInventory, [
            'summary.capacity' => 100,
            'summary.sold' => 2,
            'summary.reserved' => 0,
            'summary.available' => 98,
        ]);
    }

    public function test_access_policy_does_not_claim_scanner_validation(): void
    {
        $report = $this->report();

        $this->assertIndicators($report, [
            'accessPolicy.source' => 'tickets',
            'accessPolicy.requiresPaidOrder' => true,
            'accessPolicy.requiresValidUsageTimestamp' => true,
            'accessPolicy.countsUniqueTicketDocuments' => true,
            'accessPolicy.modifiesInventory' => false,
            'accessPolicy.validatesQr' => false,
            'accessPolicy.scannerVerified' => false,
            'accessPolicy.providerReconciled' => false,
            'accessPolicy.atomicSnapshot' => false,
        ]);
    }

    public function test_report_limit_returns_service_unavailable(): void
    {
        $service = Mockery::mock(
            AccessReportService::class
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
            AccessReportService::class,
            $service
        );

        $this->getJson(
            '/api/seller/reports/access'
        )->assertStatus(503)
            ->assertJsonMissingPath('report');
    }

    public function test_internal_errors_are_not_exposed(): void
    {
        $service = Mockery::mock(
            AccessReportService::class
        );

        $service->shouldReceive('generate')
            ->once()
            ->andThrow(
                new RuntimeException(
                    'PRIVATE_ACCESS_INTERNAL_ERROR'
                )
            );

        $this->app->instance(
            AccessReportService::class,
            $service
        );

        $response = $this->getJson(
            '/api/seller/reports/access'
        )->assertStatus(500)
            ->assertJsonMissingPath('report');

        $this->assertStringNotContainsString(
            'PRIVATE_ACCESS_INTERNAL_ERROR',
            $response->getContent()
        );
    }
}