<?php

namespace Tests\Feature;

use App\Services\TicketIdGenerator;
use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Kreait\Firebase\Auth\UserRecord;
use Kreait\Firebase\Contract\Auth;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\UnencryptedToken;
use Mockery;
use Tests\TestCase;

class PanelSalesQueryIntegrationTest extends TestCase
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

        if (
            !app()->environment('testing') ||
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

        $this->prefix = 'hu21-' .
            bin2hex(random_bytes(8));

        $this->sellerId = $this->user('seller');
        $this->otherSellerId = $this->user('seller');
        $this->adminId = $this->user('admin');
        $this->customerId = $this->user('customer');
        $this->staffId = $this->user('staff');

        $this->authenticate($this->sellerId);
    }

    private function id(): string
    {
        return $this->prefix . '-' .
            bin2hex(random_bytes(6));
    }

    private function save(
        string $collection,
        array $data,
        ?string $id = null
    ): string {
        $id ??= $this->id();

        $document = $this->firestore
            ->collection($collection)
            ->document($id);

        $document->create($data);

        $this->documents[] = $document;

        return $id;
    }

    private function timestamp(
        string $date = '-1 minute'
    ): Timestamp {
        return new Timestamp(
            new DateTimeImmutable($date)
        );
    }

    private function user(
        string $role,
        string $status = 'active'
    ): string {
        $id = $this->id();

        return $this->save('users', [
            'name' => 'Usuario HU21',
            'email' => $id . '@example.test',
            'authSubject' => $id,
            'role' => $role,
            'status' => $status,
        ], $id);
    }

    private function authenticate(string $uid): void
    {
        $token = Mockery::mock(
            UnencryptedToken::class
        );

        $token->shouldReceive('claims')
            ->andReturn(
                new DataSet(['sub' => $uid,
                'auth_time' => time() - 60,
            ], '')
            );

        $user = UserRecord::fromResponseData([
            'localId' => $uid,
            'email' => $uid . '@example.test',
            'emailVerified' => true,
            'disabled' => false,
            'createdAt' => '2026-12-11T12:00:00Z',
        ]);

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->with('hu21-test-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(
            Auth::class,
            $auth
        );

        $this->withToken('hu21-test-token');
    }

    private function event(
        ?string $seller = null
    ): string {
        return $this->save('events', [
            'name' => 'Evento HU21',
            'sellerId' => $seller ?? $this->sellerId,
            'status' => 'published',
            'timezone' => 'America/Mexico_City',
            'date' => $this->timestamp('+5 days'),
            'endAt' => $this->timestamp('+6 days'),
        ]);
    }

    private function purchase(
        ?string $seller = null,
        ?string $eventId = null,
        bool $referenceExists = true,
        array $changes = [],
        bool $issueTickets = true
    ): array {
        $seller ??= $this->sellerId;
        $eventId ??= $this->event($seller);

        $orderId = $this->id();

        $reference = 'payment-' . $orderId;

        $ticketIds = app(TicketIdGenerator::class)
            ->generateForOrder($orderId, 2);

        $data = array_replace([
            'eventId' => $eventId,
            'sellerId' => $seller,
            'userId' => $this->customerId,
            'status' => 'paid',
            'channel' => 'web',
            'currency' => 'MXN',
            'quantity' => 2,
            'subtotal' => 20000,
            'fees' => 1000,
            'total' => 21000,

            'items' => [
                [
                    'ticketTypeId' => 'general',
                    'quantity' => 2,
                    'unitPrice' => 10000,
                    'subtotal' => 20000,
                ],
            ],

            'buyer' => [
                'name' => 'PRIVATE_BUYER_HU21',
                'email' => 'private@example.test',
            ],

            'paymentReference' => $reference,
            'paidAt' => $this->timestamp(),
            'createdAt' => $this->timestamp('-5 minutes'),
            'issuedTicketIds' => $issueTickets
                ? $ticketIds
                : [],

            'claimCodeEncrypted' => 'PRIVATE_CLAIM_HU21',
            'idempotencyKey' => 'PRIVATE_KEY_HU21',
        ], $changes);

        $this->save(
            'orders',
            $data,
            $orderId
        );

        if ($referenceExists) {
            $this->save(
                'paymentReferences',
                [
                    'orderId' => $orderId,
                    'paymentReference' =>
                        $data['paymentReference'],
                    'createdAt' => $this->timestamp(),
                ],
                hash(
                    'sha256',
                    $data['paymentReference']
                )
            );
        }

        if ($issueTickets) {
            foreach ($ticketIds as $position => $ticketId) {
                $this->save('tickets', [
                    'orderId' => $orderId,
                    'eventId' => $eventId,
                    'userId' => $data['userId'],
                    'ticketTypeId' => 'general',
                    'position' => $position + 1,
                    'status' => 'valid',
                    'issuedAt' => $this->timestamp(),
                    'usedAt' => null,
                    'qrTokenHash' => 'PRIVATE_QR_HASH_HU21',
                    'qrTokenEncrypted' =>
                        'PRIVATE_QR_ENCRYPTED_HU21',
                ], $ticketId);
            }
        }

        return [
            'eventId' => $eventId,
            'orderId' => $orderId,
            'ticketIds' => $ticketIds,
            'reference' => $data['paymentReference'],
        ];
    }

    private function urls(
        string $role,
        array $purchase
    ): array {
        $base = "/api/{$role}/reports";

        $event = $purchase['eventId'];
        $order = $purchase['orderId'];
        $ticket = $purchase['ticketIds'][0];

        return [
            "{$base}/tickets?eventId={$event}",
            "{$base}/tickets/{$ticket}",
            "{$base}/orders/{$order}",
            "{$base}/orders/{$order}/receipt",
        ];
    }

    public function test_seller_can_view_own_tickets(): void
    {
        $purchase = $this->purchase();

        $eventId = $purchase['eventId'];

        $this->getJson(
            "/api/seller/reports/tickets?eventId={$eventId}"
        )
            ->assertOk()
            ->assertJsonPath('report.count', 2)
            ->assertJsonPath(
                'report.records.0.payment.status',
                'confirmed'
            )
            ->assertJsonPath(
                'report.records.0.order.orderStatus',
                'paid'
            );
    }

    public function test_admin_can_view_multiple_sellers(): void
    {
        $first = $this->purchase();
        $second = $this->purchase(
            $this->otherSellerId
        );

        $this->authenticate($this->adminId);

        foreach ([$first, $second] as $purchase) {
            foreach (
                $this->urls('admin', $purchase) as $url
            ) {
                $this->getJson($url)->assertOk();
            }
        }
    }

    public function test_seller_can_view_ticket_detail(): void
    {
        $purchase = $this->purchase();

        $ticketId = $purchase['ticketIds'][0];

        $this->getJson(
            "/api/seller/reports/tickets/{$ticketId}"
        )
            ->assertOk()
            ->assertJsonPath('ticket.id', $ticketId)
            ->assertJsonPath('ticket.status', 'valid')
            ->assertJsonPath(
                'ticket.order.orderId',
                $purchase['orderId']
            )
            ->assertJsonPath(
                'ticket.payment.amount',
                21000
            );
    }

    public function test_seller_cannot_access_foreign_sales(): void
    {
        $purchase = $this->purchase(
            $this->otherSellerId
        );

        foreach (
            $this->urls('seller', $purchase) as $url
        ) {
            $this->getJson($url)->assertNotFound();
        }
    }

    public function test_both_seller_and_event_must_match(): void
    {
        $eventId = $this->event();

        $purchase = $this->purchase(
            $this->otherSellerId,
            $eventId
        );

        $this->getJson(
            "/api/seller/reports/tickets?eventId={$eventId}"
        )
            ->assertOk()
            ->assertJsonPath('report.count', 0);

        $ticketId = $purchase['ticketIds'][0];

        $this->getJson(
            "/api/seller/reports/tickets/{$ticketId}"
        )->assertNotFound();
    }

    public function test_changed_event_owner_denies_access(): void
    {
        $purchase = $this->purchase();

        $this->firestore
            ->collection('events')
            ->document($purchase['eventId'])
            ->update([
                [
                    'path' => 'sellerId',
                    'value' => $this->otherSellerId,
                ],
            ]);

        foreach (
            $this->urls('seller', $purchase) as $url
        ) {
            $this->getJson($url)->assertNotFound();
        }
    }

    public function test_customer_and_staff_cannot_access_panels(): void
    {
        $purchase = $this->purchase();

        foreach (
            [$this->customerId, $this->staffId] as $uid
        ) {
            $this->authenticate($uid);

            foreach (['admin', 'seller'] as $role) {
                foreach (
                    $this->urls($role, $purchase) as $url
                ) {
                    $this->getJson($url)
                        ->assertForbidden();
                }
            }
        }
    }

    public function test_guest_cannot_access_panels(): void
    {
        $purchase = $this->purchase();

        $this->withHeaders([
            'Authorization' => '',
        ]);

        foreach (['admin', 'seller'] as $role) {
            foreach (
                $this->urls($role, $purchase) as $url
            ) {
                $this->getJson($url)
                    ->assertUnauthorized();
            }
        }
    }

    public function test_seller_cannot_use_admin_routes(): void
    {
        $purchase = $this->purchase();

        foreach (
            $this->urls('admin', $purchase) as $url
        ) {
            $this->getJson($url)
                ->assertForbidden();
        }
    }

    public function test_admin_cannot_use_seller_routes(): void
    {
        $purchase = $this->purchase();

        $this->authenticate($this->adminId);

        foreach (
            $this->urls('seller', $purchase) as $url
        ) {
            $this->getJson($url)
                ->assertForbidden();
        }
    }

    public function test_inactive_seller_cannot_access(): void
    {
        $seller = $this->user(
            'seller',
            'inactive'
        );

        $purchase = $this->purchase($seller);

        $this->authenticate($seller);

        foreach (
            $this->urls('seller', $purchase) as $url
        ) {
            $this->getJson($url)
                ->assertForbidden();
        }
    }

    public function test_ticket_status_filter(): void
    {
        $purchase = $this->purchase();

        $this->firestore
            ->collection('tickets')
            ->document($purchase['ticketIds'][0])
            ->update([
                [
                    'path' => 'status',
                    'value' => 'used',
                ],
                [
                    'path' => 'usedAt',
                    'value' => $this->timestamp(),
                ],
            ]);

        $event = $purchase['eventId'];

        foreach (['valid', 'used'] as $status) {
            $this->getJson(
                "/api/seller/reports/tickets?eventId={$event}&status={$status}"
            )
                ->assertOk()
                ->assertJsonPath('report.count', 1)
                ->assertJsonPath(
                    'report.records.0.status',
                    $status
                );
        }
    }

    public function test_ticket_pagination(): void
    {
        $purchase = $this->purchase();

        $event = $purchase['eventId'];

        $first = $this->getJson(
            "/api/seller/reports/tickets?eventId={$event}&page=1&limit=1"
        )
            ->assertOk()
            ->assertJsonPath('report.count', 1)
            ->assertJsonPath(
                'report.pagination.matched',
                2
            )
            ->assertJsonPath(
                'report.pagination.hasMore',
                true
            )
            ->json('report.records.0.id');

        $second = $this->getJson(
            "/api/seller/reports/tickets?eventId={$event}&page=2&limit=1"
        )
            ->assertOk()
            ->assertJsonPath('report.count', 1)
            ->assertJsonPath(
                'report.pagination.hasMore',
                false
            )
            ->json('report.records.0.id');

        $this->assertNotSame($first, $second);
    }

    public function test_invalid_filters_are_rejected(): void
    {
        foreach ([
            'sellerId=other',
            'status=invalid',
            'limit=51',
            'page=0',
            'from=2025-02-30',
            'eventId[]=test',
        ] as $query) {
            $this->getJson(
                '/api/seller/reports/tickets?' . $query
            )->assertStatus(422);
        }
    }

    public function test_order_detail_contains_issued_tickets(): void
    {
        $purchase = $this->purchase();

        $orderId = $purchase['orderId'];

        $this->getJson(
            "/api/seller/reports/orders/{$orderId}"
        )
            ->assertOk()
            ->assertJsonPath('order.orderId', $orderId)
            ->assertJsonPath('payment.status', 'confirmed')
            ->assertJsonCount(2, 'tickets');
    }

    public function test_authorized_receipt_does_not_require_buyer(): void
    {
        $purchase = $this->purchase();

        $orderId = $purchase['orderId'];

        $this->getJson(
            "/api/seller/reports/orders/{$orderId}/receipt"
        )
            ->assertOk()
            ->assertJsonPath('receipt.orderId', $orderId)
            ->assertJsonPath('receipt.total', 21000)
            ->assertJsonPath('receipt.status', 'paid')
            ->assertJsonPath(
                'receipt.payment.status',
                'confirmed'
            )
            ->assertJsonPath(
                'receipt.paymentVerification.providerReconciled',
                false
            )
            ->assertJsonMissingPath('receipt.buyer');
    }

    public function test_pending_order_has_no_receipt(): void
    {
        $purchase = $this->purchase(
            referenceExists: false,
            changes: [
                'status' => 'pending',
                'paidAt' => null,
                'paymentReference' => null,
                'expiresAt' => $this->timestamp('+15 minutes'),
            ],
            issueTickets: false
        );

        $orderId = $purchase['orderId'];

        $this->getJson(
            "/api/seller/reports/orders/{$orderId}"
        )
            ->assertOk()
            ->assertJsonPath('order.orderStatus', 'pending')
            ->assertJsonCount(0, 'tickets');

        $this->getJson(
            "/api/seller/reports/orders/{$orderId}/receipt"
        )->assertStatus(409);
    }

    public function test_missing_payment_reference_prevents_receipt(): void
    {
        $purchase = $this->purchase(
            referenceExists: false
        );

        $orderId = $purchase['orderId'];

        $this->getJson(
            "/api/seller/reports/orders/{$orderId}"
        )
            ->assertOk()
            ->assertJsonPath(
                'payment.status',
                'inconsistent'
            );

        $this->getJson(
            "/api/seller/reports/orders/{$orderId}/receipt"
        )->assertStatus(409);
    }

    public function test_inconsistent_amounts_prevent_receipt(): void
    {
        $purchase = $this->purchase(
            changes: [
                'total' => 1,
            ]
        );

        $orderId = $purchase['orderId'];

        $this->getJson(
            "/api/seller/reports/orders/{$orderId}/receipt"
        )->assertStatus(409);
    }

    public function test_inconsistent_ticket_is_not_exposed(): void
    {
        $purchase = $this->purchase();

        $ticketId = $purchase['ticketIds'][0];

        $this->firestore
            ->collection('tickets')
            ->document($ticketId)
            ->update([
                [
                    'path' => 'userId',
                    'value' => 'other-buyer',
                ],
            ]);

        $this->getJson(
            "/api/seller/reports/tickets/{$ticketId}"
        )->assertNotFound();

        $event = $purchase['eventId'];

        $this->getJson(
            "/api/seller/reports/tickets?eventId={$event}"
        )
            ->assertOk()
            ->assertJsonPath('report.count', 1);
    }

    public function test_private_fields_are_never_exposed(): void
    {
        $purchase = $this->purchase();

        foreach (
            $this->urls('seller', $purchase) as $url
        ) {
            $response = $this->getJson($url)
                ->assertOk();

            foreach ([
                'PRIVATE_QR_HASH_HU21',
                'PRIVATE_QR_ENCRYPTED_HU21',
                'PRIVATE_CLAIM_HU21',
                'PRIVATE_KEY_HU21',
                'PRIVATE_BUYER_HU21',
                'private@example.test',
                $purchase['reference'],
                $this->customerId,
            ] as $privateValue) {
                $this->assertStringNotContainsString(
                    $privateValue,
                    $response->getContent()
                );
            }

            $this->assertStringContainsString(
                'no-store',
                $response->headers->get(
                    'Cache-Control',
                    ''
                )
            );
        }
    }

    public function test_panel_queries_do_not_modify_documents(): void
    {
        $purchase = $this->purchase();

        $references = [
            $this->firestore
                ->collection('events')
                ->document($purchase['eventId']),

            $this->firestore
                ->collection('orders')
                ->document($purchase['orderId']),

            $this->firestore
                ->collection('tickets')
                ->document($purchase['ticketIds'][0]),

            $this->firestore
                ->collection('paymentReferences')
                ->document(
                    hash(
                        'sha256',
                        $purchase['reference']
                    )
                ),
        ];

        $before = [];

        foreach ($references as $reference) {
            $before[] = $reference->snapshot()->data();
        }

        foreach (
            $this->urls('seller', $purchase) as $url
        ) {
            $this->getJson($url)->assertOk();
        }

        foreach ($references as $index => $reference) {
            $this->assertEquals(
                $before[$index],
                $reference->snapshot()->data()
            );
        }
    }

    public function test_existing_reports_match_panel_order(): void
    {
        $purchase = $this->purchase();

        $event = $purchase['eventId'];
        $order = $purchase['orderId'];

        $report = $this->getJson(
            "/api/seller/reports/orders?eventId={$event}"
        )
            ->assertOk()
            ->json('report.records.0');

        $detail = $this->getJson(
            "/api/seller/reports/orders/{$order}"
        )
            ->assertOk()
            ->json('order');

        $this->assertSame(
            $report,
            $detail
        );
    }

    public function test_presential_cash_payment_is_reused(): void
    {
        $purchase = $this->purchase(
            referenceExists: false,
            changes: [
                'channel' => 'presencial',
            ]
        );

        $orderId = $purchase['orderId'];

        $reference = 'presential-cash-' .
            hash('sha256', $orderId);

        $orderDocument = $this->firestore
            ->collection('orders')
            ->document($orderId);

        $order = $orderDocument
            ->snapshot()
            ->data();

        $orderDocument->update([
            [
                'path' => 'paymentReference',
                'value' => $reference,
            ],
        ]);

        $this->save('paymentReferences', [
            'orderId' => $orderId,
            'paymentReference' => $reference,
            'createdAt' => $order['paidAt'],
        ], hash('sha256', $reference));

        $this->save('payments', [
            'orderId' => $orderId,
            'sellerId' => $this->sellerId,
            'eventId' => $purchase['eventId'],
            'confirmedBy' => $this->sellerId,
            'channel' => 'presencial',
            'status' => 'approved',
            'currency' => 'MXN',
            'provider' => 'manual',
            'verificationType' => 'operator_confirmation',
            'paymentReference' => $reference,
            'simulation' => true,
            'method' => 'cash',
            'externalReference' => null,
            'amount' => 21000,
            'amountReceived' => 22000,
            'change' => 1000,
            'confirmedAt' => $order['paidAt'],
        ], $orderId);

        $this->getJson(
            "/api/seller/reports/orders/{$orderId}/receipt"
        )
            ->assertOk()
            ->assertJsonPath(
                'receipt.payment.status',
                'confirmed'
            )
            ->assertJsonPath(
                'receipt.payment.details.method',
                'cash'
            )
            ->assertJsonPath(
                'receipt.payment.details.simulation',
                true
            )
            ->assertJsonPath(
                'receipt.payment.providerReconciled',
                false
            );
    }

    public function test_unfiltered_seller_only_sees_owned_events(): void
    {
        $first = $this->purchase();
        $second = $this->purchase();

        $foreign = $this->purchase(
            $this->otherSellerId
        );

        $records = $this->getJson(
            '/api/seller/reports/tickets'
        )
            ->assertOk()
            ->assertJsonPath('report.count', 4)
            ->json('report.records');

        $this->assertEqualsCanonicalizing(
            array_merge(
                $first['ticketIds'],
                $second['ticketIds']
            ),
            array_column($records, 'id')
        );

        foreach ($foreign['ticketIds'] as $id) {
            $this->assertNotContains(
                $id,
                array_column($records, 'id')
            );
        }
    }

    public function test_seller_without_events_returns_empty_report(): void
    {
        $this->purchase();

        $this->authenticate(
            $this->otherSellerId
        );

        $this->getJson(
            '/api/seller/reports/tickets'
        )
            ->assertOk()
            ->assertJsonPath('report.count', 0)
            ->assertJsonPath('report.records', []);
    }

    public function test_transferred_event_is_excluded_without_filter(): void
    {
        $purchase = $this->purchase();

        $this->firestore
            ->collection('events')
            ->document($purchase['eventId'])
            ->update([
                [
                    'path' => 'sellerId',
                    'value' => $this->otherSellerId,
                ],
            ]);

        $this->getJson(
            '/api/seller/reports/tickets'
        )
            ->assertOk()
            ->assertJsonPath('report.count', 0);

        $this->authenticate(
            $this->otherSellerId
        );

        // El pedido sigue perteneciendo al vendedor original.
        $this->getJson(
            '/api/seller/reports/tickets'
        )
            ->assertOk()
            ->assertJsonPath('report.count', 0);
    }

    public function test_traditional_order_tickets_without_items(): void
    {
        $purchase = $this->purchase();

        $orderId = $purchase['orderId'];

        $this->firestore
            ->collection('orders')
            ->document($orderId)
            ->update([
                [
                    'path' => 'ticketTypeId',
                    'value' => 'general',
                ],
                [
                    'path' => 'items',
                    'value' => \Google\Cloud\Firestore\FieldValue::deleteField(),
                ],
            ]);

        $this->getJson(
            "/api/seller/reports/orders/{$orderId}"
        )
            ->assertOk()
            ->assertJsonCount(2, 'tickets');

        // Conservar el contrato original de comprobantes.
        $this->getJson(
            "/api/seller/reports/orders/{$orderId}/receipt"
        )->assertStatus(409);
    }

    public function test_cancelled_ticket_remains_visible(): void
    {
        $purchase = $this->purchase();

        $ticketId = $purchase['ticketIds'][0];

        $this->firestore
            ->collection('tickets')
            ->document($ticketId)
            ->update([
                [
                    'path' => 'status',
                    'value' => 'cancelled',
                ],
            ]);

        $eventId = $purchase['eventId'];

        $this->getJson(
            "/api/seller/reports/tickets?eventId={$eventId}&status=cancelled"
        )
            ->assertOk()
            ->assertJsonPath('report.count', 1)
            ->assertJsonPath(
                'report.records.0.id',
                $ticketId
            )
            ->assertJsonPath(
                'report.records.0.status',
                'cancelled'
            );
    }

    public function test_missing_issued_ticket_returns_conflict(): void
    {
        $purchase = $this->purchase();

        $this->firestore
            ->collection('tickets')
            ->document($purchase['ticketIds'][0])
            ->delete();

        $orderId = $purchase['orderId'];

        $this->getJson(
            "/api/seller/reports/orders/{$orderId}"
        )->assertStatus(409);
    }

    public function test_future_ticket_issue_date_is_rejected(): void
    {
        $purchase = $this->purchase();

        $ticketId = $purchase['ticketIds'][0];

        $this->firestore
            ->collection('tickets')
            ->document($ticketId)
            ->update([
                [
                    'path' => 'issuedAt',
                    'value' => $this->timestamp('+1 day'),
                ],
            ]);

        $this->getJson(
            "/api/seller/reports/tickets/{$ticketId}"
        )->assertNotFound();
    }

    public function test_ticket_detail_rejects_additional_data(): void
    {
        $purchase = $this->purchase();

        $ticketId = $purchase['ticketIds'][0];

        $endpoint =
            "/api/seller/reports/tickets/{$ticketId}";

        $this->getJson(
            $endpoint . '?sellerId=other'
        )->assertStatus(422);

        $this->json(
            'GET',
            $endpoint,
            ['role' => 'admin']
        )->assertStatus(422);
    }

    protected function tearDown(): void
    {
        try {
            if (
                isset($this->firestore) &&
                getenv('FIRESTORE_EMULATOR_HOST')
                    === '127.0.0.1:8080' &&
                getenv('GOOGLE_CLOUD_PROJECT')
                    === 'demo-bluepass-hu04'
            ) {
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