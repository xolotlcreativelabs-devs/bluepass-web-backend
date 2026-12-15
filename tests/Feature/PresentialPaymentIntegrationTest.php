<?php

namespace Tests\Feature;

use App\Services\PresentialOrderService;
use App\Services\PresentialPaymentService;
use App\Services\SalesReportService;
use App\Services\TicketIdGenerator;
use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\DocumentReference;
use Google\Cloud\Firestore\FirestoreClient;
use Kreait\Firebase\Auth\UserRecord;
use Kreait\Firebase\Contract\Auth;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\UnencryptedToken;
use Mockery;
use Tests\TestCase;

class PresentialPaymentIntegrationTest extends TestCase
{
    private FirestoreClient $firestore;

    private DocumentReference $event;

    private string $prefix;
    private string $sellerId;
    private string $otherSellerId;
    private string $buyerId;
    private string $adminId;
    private string $staffId;
    private string $eventId;

    private array $documents = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Impedir operaciones contra Firebase real.
        if (
            !app()->environment('testing') ||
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

        config([
            'bluepass.service_fee_percent' => '5',
            'bluepass.purchase_emails_enabled' => false,
            'mail.default' => 'array',
        ]);

        $this->prefix = 'presential-payment-' .
            bin2hex(random_bytes(8));

        $this->sellerId = $this->prefix . '-seller';
        $this->otherSellerId = $this->prefix . '-other';
        $this->buyerId = $this->prefix . '-buyer';
        $this->adminId = $this->prefix . '-admin';
        $this->staffId = $this->prefix . '-staff';
        $this->eventId = $this->prefix . '-event';

        $this->createUser($this->sellerId, 'seller');
        $this->createUser($this->otherSellerId, 'seller');
        $this->createUser($this->buyerId, 'customer');
        $this->createUser($this->adminId, 'admin');
        $this->createUser($this->staffId, 'staff');

        $now = new DateTimeImmutable();

        $this->event = $this->firestore
            ->collection('events')
            ->document($this->eventId);

        $this->documents[] = $this->event;

        $this->event->set([
            'name' => 'Evento de cobro presencial',
            'sellerId' => $this->sellerId,
            'status' => 'published',
            'visibility' => 'public',
            'timezone' => 'America/Mexico_City',
            'date' => new Timestamp(
                $now->modify('+2 days')
            ),
            'endAt' => new Timestamp(
                $now->modify('+3 days')
            ),
            'createdAt' => new Timestamp($now),
            'updatedAt' => new Timestamp($now),
        ]);

        $this->createTicketType('general', 25000);
        $this->createTicketType('vip', 50000);
    }

    private function createUser(
        string $id,
        string $role
    ): void {
        $reference = $this->firestore
            ->collection('users')
            ->document($id);

        $this->documents[] = $reference;

        $reference->set([
            'authSubject' => $id,
            'role' => $role,
            'status' => 'active',
            'name' => 'Usuario de prueba',
            'email' => $id . '@example.com',
        ]);
    }

    private function createTicketType(
        string $id,
        int $price
    ): void {
        $reference = $this->event
            ->collection('ticketTypes')
            ->document($id);

        $this->documents[] = $reference;

        $now = new DateTimeImmutable();

        $reference->set([
            'name' => $id,
            'status' => 'active',
            'capacity' => 20,
            'sold' => 0,
            'reserved' => 0,
            'price' => $price,
            'currency' => 'MXN',
            'saleStartAt' => new Timestamp(
                $now->modify('-1 day')
            ),
            'saleEndAt' => new Timestamp(
                $now->modify('+1 day')
            ),
        ]);
    }

    private function authenticate(string $uid): void
    {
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
            ->with('presential-payment-test-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(Auth::class, $auth);

        $this->withToken(
            'presential-payment-test-token'
        );
    }

    private function settingsUrl(): string
    {
        return "/api/seller/events/{$this->eventId}" .
            '/presential-settings';
    }

    private function permissionUrl(): string
    {
        return "/api/admin/sellers/{$this->sellerId}" .
            '/presential-permission';
    }

    private function confirmUrl(string $orderId): string
    {
        return "/api/seller/events/{$this->eventId}" .
            "/presential-orders/$orderId/confirm-payment";
    }

    private function orderRef(
        string $orderId
    ): DocumentReference {
        return $this->firestore
            ->collection('orders')
            ->document($orderId);
    }

    private function paymentRef(
        string $orderId
    ): DocumentReference {
        return $this->firestore
            ->collection('payments')
            ->document($orderId);
    }

    private function inventory(
        string $type = 'general'
    ): array {
        return $this->event
            ->collection('ticketTypes')
            ->document($type)
            ->snapshot()
            ->data();
    }

    private function createOrder(
        string $key = 'presential-payment-key',
        ?array $buyerInput = null
    ): array {
        $orderId = hash(
            'sha256',
            'presencial:' . $this->sellerId . ':' . $key
        );

        $reservationId = hash(
            'sha256',
            'reservation:' . $orderId
        );

        $this->documents[] = $this->orderRef($orderId);

        $this->documents[] = $this->paymentRef($orderId);

        $this->documents[] = $this->event
            ->collection('reservations')
            ->document($reservationId);

        foreach ([
            'presential-created:',
            'presential-issued:',
            'presential-payment:',
            'presential-claimed:',
        ] as $action) {
            $this->documents[] = $this->firestore
                ->collection('audit_logs')
                ->document(
                    hash('sha256', $action . $orderId)
                );
        }

        $this->documents[] = $this->firestore
            ->collection('notifications')
            ->document(
                hash(
                    'sha256',
                    'purchase_confirmed:' . $orderId
                )
            );

        $this->documents[] = $this->firestore
            ->collection('purchaseEmailOutbox')
            ->document(
                hash(
                    'sha256',
                    'purchase_confirmation:' . $orderId
                )
            );

        $ticketIds = app(TicketIdGenerator::class)
            ->generateForOrder($orderId, 3);

        foreach ($ticketIds as $ticketId) {
            $this->documents[] = $this->firestore
                ->collection('tickets')
                ->document($ticketId);
        }

        $reference = 'presential-cash-' .
            hash('sha256', $orderId);

        $this->trackPaymentReference($reference);

        return app(PresentialOrderService::class)
            ->create(
                $this->firestore,
                $this->sellerId,
                $this->eventId,
                $key,
                [
                    ...($buyerInput ?? ['buyerId' => $this->buyerId]),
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
                ]
            );
    }

    private function pendingOrder(
        string $key = 'presential-payment-key'
    ): array {
        $result = $this->createOrder($key);

        $this->assertSame(201, $result['code']);

        return $result['order'];
    }

    private function trackPaymentReference(
        string $reference
    ): void {
        $this->documents[] = $this->firestore
            ->collection('paymentReferences')
            ->document(
                hash('sha256', $reference)
            );
    }

    private function cash(
        int $amount = 150000
    ): array {
        return [
            'paymentMethod' => 'cash',
            'amountReceived' => $amount,
            'currency' => 'MXN',
        ];
    }

    private function terminal(
        string $reference = 'TERMINAL-000001',
        int $amount = 105000
    ): array {
        $paymentReference = 'presential-terminal-' .
            hash(
                'sha256',
                $this->sellerId . ':' .
                    strtoupper(trim($reference))
            );

        $this->trackPaymentReference($paymentReference);

        return [
            'paymentMethod' => 'external_terminal',
            'amountReceived' => $amount,
            'currency' => 'MXN',
            'externalReference' => $reference,
        ];
    }

    private function enableTerminal(): void
    {
        app(PresentialPaymentService::class)
            ->settings(
                $this->firestore,
                $this->sellerId,
                $this->eventId,
                [
                    'enabled' => true,
                    'cash' => true,
                    'externalTerminal' => true,
                ]
            );
    }

    private function assertPending(array $order): void
    {
        $saved = $this->orderRef($order['id'])
            ->snapshot()
            ->data();

        $this->assertSame(
            'pending',
            $saved['status']
        );

        $this->assertFalse(
            $this->paymentRef($order['id'])
                ->snapshot()
                ->exists()
        );

        $this->assertSame(
            0,
            $this->firestore
                ->collection('tickets')
                ->where('orderId', '=', $order['id'])
                ->documents()
                ->size()
        );
    }

    public function test_guest_can_buy_without_account(): void
    {
        $result = $this->createOrder(
            'guest-purchase-key',
            [
                'buyerMode' => 'guest',
                'buyerName' => 'Comprador invitado',
                'buyerEmail' => 'INVITADO@example.com',
            ]
        );

        $this->assertSame(201, $result['code']);

        $order = $result['order'];
        $saved = $this->orderRef($order['id'])
            ->snapshot()->data();

        $this->assertSame('guest', $saved['buyerMode']);

        $this->assertSame(
            'invitado@example.com',
            $saved['guestEmailNormalized']
        );

        $this->assertFalse(
            $this->firestore->collection('users')
                ->document($saved['userId'])
                ->snapshot()->exists()
        );

        $this->authenticate($this->sellerId);

        $response = $this->postJson(
            $this->confirmUrl($order['id']),
            $this->cash()
        )->assertOk()
            ->assertJsonPath('status', 'paid')
            ->assertJsonCount(3, 'ticketIds');

        foreach ($response->json('ticketIds') as $ticketId) {
            $ticket = $this->firestore
                ->collection('tickets')
                ->document($ticketId)
                ->snapshot()->data();

            $this->assertSame('valid', $ticket['status']);
            $this->assertSame($saved['userId'], $ticket['userId']);
            $this->assertNotEmpty($ticket['qrTokenEncrypted']);
        }

        $this->assertSame(2, $this->inventory()['sold']);
        $this->assertSame(0, $this->inventory()['reserved']);

        $this->assertSame(
            0,
            $this->firestore->collection('notifications')
                ->where('orderId', '=', $order['id'])
                ->documents()->size()
        );
    }

    public function test_anonymous_can_buy_using_external_terminal(): void
    {
        $this->enableTerminal();

        $result = $this->createOrder(
            'anonymous-purchase-key',
            ['buyerMode' => 'anonymous']
        );

        $this->assertSame(201, $result['code']);

        $order = $result['order'];
        $saved = $this->orderRef($order['id'])
            ->snapshot()->data();

        $this->assertSame('anonymous', $saved['buyerMode']);
        $this->assertSame('', $saved['buyer']['email']);

        $this->authenticate($this->sellerId);

        $payment = $this->terminal('TERMINAL-ANON-001');

        $first = $this->postJson(
            $this->confirmUrl($order['id']),
            $payment
        )->assertOk()
            ->assertJsonPath('alreadyIssued', false)
            ->assertJsonCount(3, 'ticketIds');

        $second = $this->postJson(
            $this->confirmUrl($order['id']),
            $payment
        )->assertOk()
            ->assertJsonPath('alreadyIssued', true);

        $this->assertSame(
            $first->json('ticketIds'),
            $second->json('ticketIds')
        );

        $this->assertSame(2, $this->inventory()['sold']);
        $this->assertSame(0, $this->inventory()['reserved']);
        $this->assertSame(1, $this->inventory('vip')['sold']);
    }

    public function test_guest_email_cannot_change_on_repeated_order(): void
    {
        $first = $this->createOrder(
            'guest-repeat-key',
            [
                'buyerMode' => 'guest',
                'buyerEmail' => 'first@example.com',
            ]
        );

        $this->assertSame(201, $first['code']);

        $second = $this->createOrder(
            'guest-repeat-key',
            [
                'buyerMode' => 'guest',
                'buyerEmail' => 'FIRST@example.com',
            ]
        );

        $this->assertSame(200, $second['code']);

        $third = $this->createOrder(
            'guest-repeat-key',
            [
                'buyerMode' => 'guest',
                'buyerEmail' => 'other@example.com',
            ]
        );

        $this->assertSame(409, $third['code']);
        $this->assertSame(2, $this->inventory()['reserved']);
    }

    private function ticketsPdfUrl(string $orderId): string
    {
        return "/api/seller/events/{$this->eventId}" .
            "/presential-orders/$orderId/tickets/pdf";
    }

    public function test_anonymous_tickets_can_be_downloaded(): void
    {
        $result = $this->createOrder(
            'anonymous-pdf-key',
            ['buyerMode' => 'anonymous']
        );

        $this->assertSame(201, $result['code']);

        $order = $result['order'];

        $this->authenticate($this->sellerId);

        $this->postJson(
            $this->confirmUrl($order['id']),
            $this->cash()
        )->assertOk();

        $before = $this->orderRef($order['id'])
            ->snapshot()->data();

        $response = $this->get(
            $this->ticketsPdfUrl($order['id'])
        )->assertOk()
            ->assertHeader(
                'Content-Type',
                'application/pdf'
            );

        $this->assertStringStartsWith(
            '%PDF-',
            $response->getContent()
        );

        $this->assertGreaterThan(
            1000,
            strlen($response->getContent())
        );

        if (getenv('BLUEPASS_EXPORT_TEST_PDF') === '1') {
            $path = sys_get_temp_dir() .
                DIRECTORY_SEPARATOR .
                'BluePass_Boletos_Prueba.pdf';

            $this->assertNotFalse(
                file_put_contents(
                    $path,
                    $response->getContent()
                )
            );
        }

        $this->get(
            $this->ticketsPdfUrl($order['id'])
        )->assertOk();

        $after = $this->orderRef($order['id'])
            ->snapshot()->data();

        $this->assertSame(
            $before['issuedTicketIds'],
            $after['issuedTicketIds']
        );

        $this->assertSame(2, $this->inventory()['sold']);
        $this->assertSame(0, $this->inventory()['reserved']);
        $this->assertSame(1, $this->inventory('vip')['sold']);
    }

    public function test_unpaid_order_cannot_be_printed(): void
    {
        $order = $this->pendingOrder();

        $this->authenticate($this->sellerId);

        $this->get(
            $this->ticketsPdfUrl($order['id'])
        )->assertStatus(409);
    }

    public function test_foreign_seller_cannot_download_pdf(): void
    {
        $order = $this->pendingOrder();

        $this->authenticate($this->sellerId);

        $this->postJson(
            $this->confirmUrl($order['id']),
            $this->cash()
        )->assertOk();

        $this->authenticate($this->otherSellerId);

        $this->get(
            $this->ticketsPdfUrl($order['id'])
        )->assertStatus(404);
    }

    public function test_customer_cannot_use_seller_pdf_endpoint(): void
    {
        $order = $this->pendingOrder();

        $this->authenticate($this->buyerId);

        $this->get(
            $this->ticketsPdfUrl($order['id'])
        )->assertStatus(403);
    }

    public function test_pdf_requires_authentication(): void
    {
        $order = $this->pendingOrder();

        $this->get(
            $this->ticketsPdfUrl($order['id'])
        )->assertStatus(401);
    }

    public function test_guest_purchase_is_automatically_claimed(): void
    {
        $result = $this->createOrder(
            'guest-auto-claim-key',
            [
                'buyerMode' => 'guest',
                'buyerName' => 'Invitado',
                'buyerEmail' => strtoupper(
                    $this->buyerId . '@example.com'
                ),
            ]
        );

        $this->assertSame(201, $result['code']);

        $order = $result['order'];

        $this->authenticate($this->sellerId);

        $response = $this->postJson(
            $this->confirmUrl($order['id']),
            $this->cash()
        )->assertOk();

        $ticketIds = $response->json('ticketIds');

        $original = [];

        foreach ($ticketIds as $ticketId) {
            $original[$ticketId] = $this->firestore
                ->collection('tickets')
                ->document($ticketId)
                ->snapshot()->data();
        }

        // Simular un boleto que ya fue utilizado.
        $this->firestore->collection('tickets')
            ->document($ticketIds[0])
            ->update([
                [
                    'path' => 'status',
                    'value' => 'used',
                ],
                [
                    'path' => 'usedAt',
                    'value' => new Timestamp(
                        new DateTimeImmutable()
                    ),
                ],
            ]);

        $this->authenticate($this->buyerId);

        $this->getJson('/api/tickets')
            ->assertOk()
            ->assertJsonCount(3, 'tickets');

        $this->getJson('/api/orders')
            ->assertOk()
            ->assertJsonCount(1, 'orders');

        $saved = $this->orderRef($order['id'])
            ->snapshot()->data();

        $this->assertSame(
            $this->buyerId,
            $saved['userId']
        );

        $this->assertSame(
            $this->buyerId,
            $saved['buyer']['id']
        );

        $this->assertSame(
            'verified_email',
            $saved['claimMethod']
        );

        $this->assertNull($saved['guestClaimEmail']);

        $this->assertInstanceOf(
            Timestamp::class,
            $saved['claimedAt']
        );

        foreach ($ticketIds as $index => $ticketId) {
            $ticket = $this->firestore
                ->collection('tickets')
                ->document($ticketId)
                ->snapshot()->data();

            $this->assertSame(
                $this->buyerId,
                $ticket['userId']
            );

            $this->assertSame(
                $original[$ticketId]['qrTokenHash'],
                $ticket['qrTokenHash']
            );

            $this->assertSame(
                $original[$ticketId]['qrTokenEncrypted'],
                $ticket['qrTokenEncrypted']
            );

            $this->assertSame(
                $index === 0 ? 'used' : 'valid',
                $ticket['status']
            );
        }

        $this->getJson('/api/tickets')
            ->assertOk()
            ->assertJsonCount(3, 'tickets');

        $this->assertSame(2, $this->inventory()['sold']);
        $this->assertSame(0, $this->inventory()['reserved']);
        $this->assertSame(1, $this->inventory('vip')['sold']);

        $this->assertSame(
            1,
            $this->firestore
                ->collection('notifications')
                ->where('orderId', '=', $order['id'])
                ->documents()->size()
        );
    }

    public function test_guest_purchase_cannot_be_claimed_by_other_email(): void
    {
        $result = $this->createOrder(
            'guest-other-email-key',
            [
                'buyerMode' => 'guest',
                'buyerEmail' => 'different@example.com',
            ]
        );

        $this->assertSame(201, $result['code']);

        $order = $result['order'];

        $this->authenticate($this->sellerId);

        $this->postJson(
            $this->confirmUrl($order['id']),
            $this->cash()
        )->assertOk();

        $before = $this->orderRef($order['id'])
            ->snapshot()->data();

        $this->authenticate($this->buyerId);

        $this->getJson('/api/tickets')
            ->assertOk()
            ->assertJsonCount(0, 'tickets');

        $this->getJson('/api/orders')
            ->assertOk()
            ->assertJsonCount(0, 'orders');

        $after = $this->orderRef($order['id'])
            ->snapshot()->data();

        $this->assertSame(
            $before['userId'],
            $after['userId']
        );

        $this->assertNull($after['claimedAt']);
    }

    public function test_unpaid_guest_order_cannot_be_claimed(): void
    {
        $result = $this->createOrder(
            'guest-unpaid-claim-key',
            [
                'buyerMode' => 'guest',
                'buyerEmail' =>
                    $this->buyerId . '@example.com',
            ]
        );

        $this->assertSame(201, $result['code']);

        $this->authenticate($this->buyerId);

        $this->getJson('/api/orders')
            ->assertOk()
            ->assertJsonCount(0, 'orders');

        $this->getJson('/api/tickets')
            ->assertOk()
            ->assertJsonCount(0, 'tickets');

        $saved = $this->orderRef(
            $result['order']['id']
        )->snapshot()->data();

        $this->assertSame('pending', $saved['status']);
        $this->assertNull($saved['claimedAt']);
    }

    public function test_guest_receives_pdf_attachment(): void
    {
        \Illuminate\Support\Facades\Mail::fake();

        config([
            'bluepass.purchase_emails_enabled' => true,
            'mail.default' => 'array',
        ]);

        $result = $this->createOrder(
            'guest-email-pdf-key',
            [
                'buyerMode' => 'guest',
                'buyerName' => 'Invitado',
                'buyerEmail' => 'invitado@example.com',
            ]
        );

        $this->assertSame(201, $result['code']);

        $order = $result['order'];

        $this->authenticate($this->sellerId);

        $this->postJson(
            $this->confirmUrl($order['id']),
            $this->cash()
        )->assertOk();

        $emailId = hash(
            'sha256',
            'purchase_confirmation:' . $order['id']
        );

        $outbox = $this->firestore
            ->collection('purchaseEmailOutbox')
            ->document($emailId);

        $this->assertTrue(
            $outbox->snapshot()->exists()
        );

        $this->assertSame(
            'pending',
            $outbox->snapshot()->data()['status']
        );

        $processor = new
            \App\Services\PurchaseEmailProcessorService(
                $this->firestore
            );

        $first = $processor->process($emailId);

        $this->assertSame(
            'accepted',
            $first['status']
        );

        \Illuminate\Support\Facades\Mail::assertSent(
            \App\Mail\PurchaseConfirmationMail::class,
            function ($mail) use ($order): bool {
                $mail->build();

                $this->assertTrue($mail->guestPurchase);

                $this->assertCount(
                    1,
                    $mail->rawAttachments
                );

                $attachment = $mail->rawAttachments[0];

                $this->assertStringStartsWith(
                    '%PDF-',
                    $attachment['data']
                );

                $this->assertSame(
                    'BluePass-' . $order['id'] . '.pdf',
                    $attachment['name']
                );

                return $mail->hasTo('invitado@example.com');
            }
        );

        $second = $processor->process($emailId);

        $this->assertSame(
            'accepted',
            $second['status']
        );

        $this->assertTrue(
            $second['alreadyProcessed']
        );

        \Illuminate\Support\Facades\Mail::assertSent(
            \App\Mail\PurchaseConfirmationMail::class,
            1
        );
    }

    public function test_anonymous_purchase_has_no_email(): void
    {
        config([
            'bluepass.purchase_emails_enabled' => true,
            'mail.default' => 'array',
        ]);

        $result = $this->createOrder(
            'anonymous-no-email-key',
            ['buyerMode' => 'anonymous']
        );

        $this->assertSame(201, $result['code']);

        $order = $result['order'];

        $this->authenticate($this->sellerId);

        $this->postJson(
            $this->confirmUrl($order['id']),
            $this->cash()
        )->assertOk();

        $emailId = hash(
            'sha256',
            'purchase_confirmation:' . $order['id']
        );

        $this->assertFalse(
            $this->firestore
                ->collection('purchaseEmailOutbox')
                ->document($emailId)
                ->snapshot()->exists()
        );
    }

    public function test_guest_email_survives_account_claim(): void
    {
        \Illuminate\Support\Facades\Mail::fake();

        config([
            'bluepass.purchase_emails_enabled' => true,
            'mail.default' => 'array',
        ]);

        $result = $this->createOrder(
            'guest-claimed-email-key',
            [
                'buyerMode' => 'guest',
                'buyerEmail' =>
                    $this->buyerId . '@example.com',
            ]
        );

        $this->assertSame(201, $result['code']);

        $order = $result['order'];

        $this->authenticate($this->sellerId);

        $this->postJson(
            $this->confirmUrl($order['id']),
            $this->cash()
        )->assertOk();

        $this->authenticate($this->buyerId);

        $this->getJson('/api/tickets')
            ->assertOk()
            ->assertJsonCount(3, 'tickets');

        $emailId = hash(
            'sha256',
            'purchase_confirmation:' . $order['id']
        );

        $outbox = $this->firestore
            ->collection('purchaseEmailOutbox')
            ->document($emailId)
            ->snapshot()->data();

        $this->assertSame(
            $this->buyerId,
            $outbox['userId']
        );

        $processor = new
            \App\Services\PurchaseEmailProcessorService(
                $this->firestore
            );

        $response = $processor->process($emailId);

        $this->assertSame(
            'accepted',
            $response['status']
        );

        \Illuminate\Support\Facades\Mail::assertSent(
            \App\Mail\PurchaseConfirmationMail::class,
            1
        );
    }

    public function test_anonymous_purchase_can_be_claimed(): void
    {
        $result = $this->createOrder(
            'anonymous-claim-key',
            ['buyerMode' => 'anonymous']
        );

        $this->assertSame(201, $result['code']);

        $order = $result['order'];

        $this->authenticate($this->sellerId);

        $response = $this->postJson(
            $this->confirmUrl($order['id']),
            $this->cash()
        )->assertOk();

        $saved = $this->orderRef($order['id'])
            ->snapshot()->data();

        $codeService = new
            \App\Services\PresentialClaimCodeService();

        $code = $codeService->printable($saved);

        $this->assertNotEmpty($code);

        $this->assertTrue(
            $codeService->verify(
                $code,
                $saved['claimCodeHash']
            )
        );

        $ticketIds = $response->json('ticketIds');

        $this->authenticate($this->buyerId);

        $this->postJson(
            '/api/presential-purchases/claim',
            [
                'orderId' => $order['id'],
                'claimCode' => $code,
            ]
        )->assertOk()
            ->assertJsonPath('claimedTickets', 3);

        $after = $this->orderRef($order['id'])
            ->snapshot()->data();

        $this->assertSame(
            $this->buyerId,
            $after['userId']
        );

        $this->assertSame(
            'private_code',
            $after['claimMethod']
        );

        $this->assertNull($after['claimCodeHash']);
        $this->assertNull($after['claimCodeEncrypted']);

        $this->assertSame(
            $ticketIds,
            $after['issuedTicketIds']
        );

        $this->getJson('/api/tickets')
            ->assertOk()
            ->assertJsonCount(3, 'tickets');

        $this->getJson('/api/orders')
            ->assertOk()
            ->assertJsonCount(1, 'orders');

        $this->postJson(
            '/api/presential-purchases/claim',
            [
                'orderId' => $order['id'],
                'claimCode' => $code,
            ]
        )->assertStatus(404);

        $this->assertSame(2, $this->inventory()['sold']);
        $this->assertSame(0, $this->inventory()['reserved']);
        $this->assertSame(1, $this->inventory('vip')['sold']);
    }

    public function test_anonymous_claim_rejects_wrong_code(): void
    {
        $result = $this->createOrder(
            'anonymous-wrong-code-key',
            ['buyerMode' => 'anonymous']
        );

        $this->assertSame(201, $result['code']);

        $order = $result['order'];

        $this->authenticate($this->sellerId);

        $this->postJson(
            $this->confirmUrl($order['id']),
            $this->cash()
        )->assertOk();

        $before = $this->orderRef($order['id'])
            ->snapshot()->data();

        $this->authenticate($this->buyerId);

        $this->postJson(
            '/api/presential-purchases/claim',
            [
                'orderId' => $order['id'],
                'claimCode' => str_repeat('0', 32),
            ]
        )->assertStatus(404);

        $after = $this->orderRef($order['id'])
            ->snapshot()->data();

        $this->assertSame(
            $before['userId'],
            $after['userId']
        );

        $this->assertNull($after['claimedAt']);

        $this->assertSame(
            $before['claimCodeHash'],
            $after['claimCodeHash']
        );
    }

    public function test_guest_payment_replay_after_claim(): void
    {
        $input = [
            'buyerMode' => 'guest',
            'buyerEmail' => $this->buyerId . '@example.com',
        ];

        $result = $this->createOrder(
            'guest-claimed-replay-key',
            $input
        );

        $this->assertSame(201, $result['code']);

        $order = $result['order'];

        $this->authenticate($this->sellerId);

        $payment = $this->cash();

        $first = $this->postJson(
            $this->confirmUrl($order['id']),
            $payment
        )->assertOk();

        $this->authenticate($this->buyerId);

        $this->getJson('/api/tickets')
            ->assertOk()
            ->assertJsonCount(3, 'tickets');

        $this->authenticate($this->sellerId);

        $second = $this->postJson(
            $this->confirmUrl($order['id']),
            $payment
        )->assertOk()
            ->assertJsonPath('alreadyIssued', true);

        $this->assertSame(
            $first->json('ticketIds'),
            $second->json('ticketIds')
        );

        $repeat = $this->createOrder(
            'guest-claimed-replay-key',
            $input
        );

        $this->assertSame(409, $repeat['code']);

        $this->assertSame(2, $this->inventory()['sold']);
        $this->assertSame(0, $this->inventory()['reserved']);
        $this->assertSame(1, $this->inventory('vip')['sold']);

        $this->get(
            $this->ticketsPdfUrl($order['id'])
        )->assertOk();

        $saved = $this->orderRef($order['id'])
            ->snapshot()->data();

        $this->assertSame(
            $this->buyerId,
            $saved['userId']
        );

        $this->assertSame(
            $first->json('ticketIds'),
            $saved['issuedTicketIds']
        );
    }

    public function test_anonymous_payment_replay_after_claim(): void
    {
        $result = $this->createOrder(
            'anonymous-claimed-replay-key',
            ['buyerMode' => 'anonymous']
        );

        $this->assertSame(201, $result['code']);

        $order = $result['order'];

        $this->authenticate($this->sellerId);

        $payment = $this->cash();

        $first = $this->postJson(
            $this->confirmUrl($order['id']),
            $payment
        )->assertOk();

        $saved = $this->orderRef($order['id'])
            ->snapshot()->data();

        $codeService = new
            \App\Services\PresentialClaimCodeService();

        $code = $codeService->printable($saved);

        $this->assertNotEmpty($code);

        $this->authenticate($this->buyerId);

        $this->postJson(
            '/api/presential-purchases/claim',
            [
                'orderId' => $order['id'],
                'claimCode' => $code,
            ]
        )->assertOk();

        $this->authenticate($this->sellerId);

        $second = $this->postJson(
            $this->confirmUrl($order['id']),
            $payment
        )->assertOk()
            ->assertJsonPath('alreadyIssued', true);

        $this->assertSame(
            $first->json('ticketIds'),
            $second->json('ticketIds')
        );

        $repeat = $this->createOrder(
            'anonymous-claimed-replay-key',
            ['buyerMode' => 'anonymous']
        );

        $this->assertSame(409, $repeat['code']);

        $saved = $this->orderRef($order['id'])
            ->snapshot()->data();

        $this->assertNull(
            $codeService->printable($saved)
        );

        $this->get(
            $this->ticketsPdfUrl($order['id'])
        )->assertOk();

        $this->assertSame(2, $this->inventory()['sold']);
        $this->assertSame(0, $this->inventory()['reserved']);
        $this->assertSame(1, $this->inventory('vip')['sold']);
    }

    public function test_concurrent_anonymous_claim_has_one_owner(): void
    {
        $secondBuyer = $this->prefix . '-second-buyer';

        $this->createUser($secondBuyer, 'customer');

        $result = $this->createOrder(
            'anonymous-concurrent-claim-key',
            ['buyerMode' => 'anonymous']
        );

        $this->assertSame(201, $result['code']);

        $order = $result['order'];

        $this->authenticate($this->sellerId);

        $response = $this->postJson(
            $this->confirmUrl($order['id']),
            $this->cash()
        )->assertOk();

        $saved = $this->orderRef($order['id'])
            ->snapshot()->data();

        $code = (new \App\Services\PresentialClaimCodeService())
            ->printable($saved);

        $this->assertNotEmpty($code);

        $results = $this->runPaymentWorkers([
            [
                'uid' => $this->buyerId,
                'orderId' => $order['id'],
                'input' => ['claimCode' => $code],
            ],
            [
                'uid' => $secondBuyer,
                'orderId' => $order['id'],
                'input' => ['claimCode' => $code],
            ],
        ], 'PresentialClaimConcurrencyWorker.php');

        foreach ($results as $result) {
            $this->assertTrue(
                $result['success'],
                json_encode($results)
            );
        }

        $counts = array_column(
            $results,
            'claimedTickets'
        );

        sort($counts);

        $this->assertSame([0, 3], $counts);

        $winner = $results[0]['claimedTickets'] === 3
            ? $results[0]['uid']
            : $results[1]['uid'];

        $after = $this->orderRef($order['id'])
            ->snapshot()->data();

        $this->assertSame(
            $winner,
            $after['userId']
        );

        $this->assertNull($after['claimCodeHash']);
        $this->assertNull($after['claimCodeEncrypted']);

        foreach ($response->json('ticketIds') as $ticketId) {
            $ticket = $this->firestore
                ->collection('tickets')
                ->document($ticketId)
                ->snapshot()->data();

            $this->assertSame(
                $winner,
                $ticket['userId']
            );
        }

        $this->assertSame(2, $this->inventory()['sold']);
        $this->assertSame(0, $this->inventory()['reserved']);
        $this->assertSame(1, $this->inventory('vip')['sold']);
    }

    public function test_anonymous_ticket_can_be_scanned(): void
    {
        $result = $this->createOrder(
            'anonymous-scanner-key',
            ['buyerMode' => 'anonymous']
        );

        $this->assertSame(201, $result['code']);

        $order = $result['order'];

        $this->authenticate($this->sellerId);

        $response = $this->postJson(
            $this->confirmUrl($order['id']),
            $this->cash()
        )->assertOk();

        $ticketId = $response->json('ticketIds')[0];

        $ticket = $this->firestore
            ->collection('tickets')
            ->document($ticketId)
            ->snapshot()->data();

        $token = \Illuminate\Support\Facades\Crypt::decryptString(
            $ticket['qrTokenEncrypted']
        );

        // Abrir el periodo de acceso del evento.
        $this->event->update([
            [
                'path' => 'date',
                'value' => new Timestamp(
                    new DateTimeImmutable('-1 hour')
                ),
            ],
            [
                'path' => 'endAt',
                'value' => new Timestamp(
                    new DateTimeImmutable('+2 hours')
                ),
            ],
        ]);

        $assignment = $this->event
            ->collection('staffAssignments')
            ->document($this->staffId);

        $this->documents[] = $assignment;

        $assignment->set([
            'eventId' => $this->eventId,
            'sellerId' => $this->sellerId,
            'staffId' => $this->staffId,
            'assignedBy' => $this->sellerId,
            'status' => 'active',
        ]);

        $this->documents[] = $this->firestore
            ->collection('audit_logs')
            ->document(
                hash('sha256', 'ticket-access:' . $ticketId)
            );

        $scanner = app(
            \App\Services\TicketAccessService::class
        );

        $first = $scanner->validate(
            $this->firestore,
            $this->staffId,
            $this->eventId,
            $token
        );

        $this->assertSame(
            200,
            $first['code']
        );

        $this->assertTrue($first['accepted']);

        $second = $scanner->validate(
            $this->firestore,
            $this->staffId,
            $this->eventId,
            $token
        );

        $this->assertSame(409, $second['code']);

        $this->assertSame(
            'ALREADY_USED',
            $second['reason']
        );

        $this->assertSame(2, $this->inventory()['sold']);
        $this->assertSame(0, $this->inventory()['reserved']);
        $this->assertSame(1, $this->inventory('vip')['sold']);
    }

    public function test_private_receipt_requires_explicit_request(): void
    {
        $result = $this->createOrder(
            'anonymous-private-receipt-key',
            ['buyerMode' => 'anonymous']
        );

        $this->assertSame(201, $result['code']);

        $orderId = $result['order']['id'];

        $this->authenticate($this->sellerId);

        $this->postJson(
            $this->confirmUrl($orderId),
            $this->cash()
        )->assertOk();

        $url = $this->ticketsPdfUrl($orderId);

        // Reimpresion normal sin comprobante privado.
        $normal = $this->get($url)->assertOk();

        $private = $this->get(
            $url . '?includeClaimCode=1'
        )->assertOk();

        $this->assertStringStartsWith(
            '%PDF-',
            $normal->getContent()
        );

        $this->assertStringStartsWith(
            '%PDF-',
            $private->getContent()
        );

        $this->assertSame(
            3,
            preg_match_all('/\/Type\s*\/Page\b/', $normal->getContent())
        );

        $this->assertSame(
            4,
            preg_match_all('/\/Type\s*\/Page\b/', $private->getContent())
        );

        $this->get(
            $url . '?includeClaimCode=invalid'
        )->assertStatus(422);

        $saved = $this->orderRef($orderId)
            ->snapshot()->data();

        $code = (new \App\Services\PresentialClaimCodeService())
            ->printable($saved);

        $this->assertNotEmpty($code);

        $this->authenticate($this->buyerId);

        $this->postJson(
            '/api/presential-purchases/claim',
            [
                'orderId' => $orderId,
                'claimCode' => $code,
            ]
        )->assertOk();

        $this->authenticate($this->sellerId);

        $after = $this->get(
            $url . '?includeClaimCode=1'
        )->assertOk();

        $this->assertSame(
            3,
            preg_match_all('/\/Type\s*\/Page\b/', $after->getContent())
        );

        $this->assertSame(2, $this->inventory()['sold']);
        $this->assertSame(0, $this->inventory()['reserved']);
        $this->assertSame(1, $this->inventory('vip')['sold']);
    }

    public function test_default_settings_allow_cash(): void
    {
        $this->authenticate($this->sellerId);

        $this->getJson($this->settingsUrl())
            ->assertOk()
            ->assertJsonPath('sellerAllowed', true)
            ->assertJsonPath('settings.enabled', true)
            ->assertJsonPath('settings.cash', true)
            ->assertJsonPath(
                'settings.externalTerminal',
                false
            )
            ->assertJsonPath('simulation', true);
    }

    public function test_seller_can_enable_terminal(): void
    {
        $this->authenticate($this->sellerId);

        $settings = [
            'enabled' => true,
            'cash' => true,
            'externalTerminal' => true,
        ];

        $this->putJson($this->settingsUrl(), $settings)
            ->assertOk()
            ->assertJsonPath('changed', true)
            ->assertJsonPath(
                'settings.externalTerminal',
                true
            );

        $this->assertSame(
            $settings,
            $this->event->snapshot()
                ->data()['presentialSales']
        );

        $this->putJson($this->settingsUrl(), $settings)
            ->assertOk()
            ->assertJsonPath('changed', false);
    }

    public function test_seller_can_disable_presential_sales(): void
    {
        $this->authenticate($this->sellerId);

        $this->putJson(
            $this->settingsUrl(),
            [
                'enabled' => false,
                'cash' => false,
                'externalTerminal' => false,
            ]
        )->assertOk()
            ->assertJsonPath('effectiveEnabled', false);

        $result = $this->createOrder();

        $this->assertSame(409, $result['code']);

        $this->assertSame(
            0,
            $this->inventory()['reserved']
        );
    }

    public function test_settings_require_valid_booleans(): void
    {
        $this->authenticate($this->sellerId);

        $this->putJson(
            $this->settingsUrl(),
            [
                'enabled' => 'true',
                'cash' => true,
                'externalTerminal' => false,
            ]
        )->assertStatus(422);
    }

    public function test_enabled_sales_require_a_method(): void
    {
        $this->authenticate($this->sellerId);

        $this->putJson(
            $this->settingsUrl(),
            [
                'enabled' => true,
                'cash' => false,
                'externalTerminal' => false,
            ]
        )->assertStatus(422);
    }

    public function test_foreign_seller_cannot_configure_event(): void
    {
        $this->authenticate($this->otherSellerId);

        $this->getJson($this->settingsUrl())
            ->assertStatus(404);

        $this->putJson(
            $this->settingsUrl(),
            [
                'enabled' => true,
                'cash' => true,
                'externalTerminal' => true,
            ]
        )->assertStatus(404);
    }

    public function test_admin_can_restrict_seller(): void
    {
        $this->authenticate($this->adminId);

        $this->patchJson(
            $this->permissionUrl(),
            ['allowed' => false]
        )->assertOk()
            ->assertJsonPath(
                'presentialPaymentsAllowed',
                false
            );

        $result = $this->createOrder();

        $this->assertSame(403, $result['code']);

        $this->authenticate($this->sellerId);

        $this->getJson($this->settingsUrl())
            ->assertOk()
            ->assertJsonPath('sellerAllowed', false)
            ->assertJsonPath('effectiveEnabled', false);

        $this->putJson(
            $this->settingsUrl(),
            [
                'enabled' => true,
                'cash' => true,
                'externalTerminal' => true,
            ]
        )->assertStatus(403);
    }

    public function test_admin_can_restore_seller_permission(): void
    {
        $this->authenticate($this->adminId);

        $this->patchJson(
            $this->permissionUrl(),
            ['allowed' => false]
        )->assertOk();

        $this->patchJson(
            $this->permissionUrl(),
            ['allowed' => true]
        )->assertOk()
            ->assertJsonPath(
                'presentialPaymentsAllowed',
                true
            );

        $this->pendingOrder();
    }

    public function test_seller_cannot_change_own_permission(): void
    {
        $this->authenticate($this->sellerId);

        $this->patchJson(
            $this->permissionUrl(),
            ['allowed' => true]
        )->assertStatus(403);
    }

    public function test_cash_payment_issues_all_tickets(): void
    {
        $order = $this->pendingOrder();

        $this->authenticate($this->sellerId);

        $response = $this->postJson(
            $this->confirmUrl($order['id']),
            $this->cash()
        )->assertOk()
            ->assertJsonPath('status', 'paid')
            ->assertJsonPath('alreadyIssued', false)
            ->assertJsonPath('paymentMethod', 'cash')
            ->assertJsonPath('simulation', true)
            ->assertJsonCount(3, 'ticketIds');

        $payment = $this->paymentRef($order['id'])
            ->snapshot()
            ->data();

        $this->assertSame('cash', $payment['method']);
        $this->assertSame('approved', $payment['status']);
        $this->assertSame('manual', $payment['provider']);
        $this->assertSame(105000, $payment['amount']);
        $this->assertSame(
            150000,
            $payment['amountReceived']
        );
        $this->assertSame(45000, $payment['change']);

        $this->assertSame(
            $this->sellerId,
            $payment['confirmedBy']
        );

        $this->assertSame(
            'operator_confirmation',
            $payment['verificationType']
        );

        $this->assertTrue($payment['simulation']);

        $this->assertInstanceOf(
            Timestamp::class,
            $payment['confirmedAt']
        );

        $saved = $this->orderRef($order['id'])
            ->snapshot()
            ->data();

        $this->assertSame('paid', $saved['status']);

        $reservation = $this->event
            ->collection('reservations')
            ->document($order['reservationId'])
            ->snapshot()
            ->data();

        $this->assertSame(
            'confirmed',
            $reservation['status']
        );

        $this->assertSame(2, $this->inventory()['sold']);
        $this->assertSame(0, $this->inventory()['reserved']);

        $this->assertSame(
            1,
            $this->inventory('vip')['sold']
        );

        $this->assertSame(
            0,
            $this->inventory('vip')['reserved']
        );

        $hashes = [];

        foreach ($response->json('ticketIds') as $ticketId) {
            $ticket = $this->firestore
                ->collection('tickets')
                ->document($ticketId)
                ->snapshot()
                ->data();

            $this->assertSame(
                'valid',
                $ticket['status']
            );

            $this->assertSame(
                $order['id'],
                $ticket['orderId']
            );

            $this->assertNotEmpty(
                $ticket['qrTokenEncrypted']
            );

            $hashes[] = $ticket['qrTokenHash'];
        }

        $this->assertCount(
            3,
            array_unique($hashes)
        );
    }

    public function test_exact_cash_payment_has_no_change(): void
    {
        $order = $this->pendingOrder();

        $this->authenticate($this->sellerId);

        $this->postJson(
            $this->confirmUrl($order['id']),
            $this->cash(105000)
        )->assertOk();

        $payment = $this->paymentRef($order['id'])
            ->snapshot()
            ->data();

        $this->assertSame(0, $payment['change']);
    }

    public function test_insufficient_cash_is_rejected(): void
    {
        $order = $this->pendingOrder();

        $this->authenticate($this->sellerId);

        $this->postJson(
            $this->confirmUrl($order['id']),
            $this->cash(104999)
        )->assertStatus(422);

        $this->assertPending($order);
    }

    public function test_invalid_amounts_are_rejected(): void
    {
        $order = $this->pendingOrder();

        $this->authenticate($this->sellerId);

        foreach ([0, -1, '150000', 150000.5, true] as $amount) {
            $input = $this->cash();

            $input['amountReceived'] = $amount;

            $this->postJson(
                $this->confirmUrl($order['id']),
                $input
            )->assertStatus(422);
        }

        $this->assertPending($order);
    }

    public function test_client_cannot_override_order_total(): void
    {
        $order = $this->pendingOrder();

        $this->authenticate($this->sellerId);

        $input = $this->cash();

        $input['total'] = 1;

        $this->postJson(
            $this->confirmUrl($order['id']),
            $input
        )->assertStatus(422);

        $this->assertPending($order);
    }

    public function test_foreign_seller_cannot_confirm_payment(): void
    {
        $order = $this->pendingOrder();

        $this->authenticate($this->otherSellerId);

        $this->postJson(
            $this->confirmUrl($order['id']),
            $this->cash()
        )->assertStatus(404);

        $this->assertPending($order);
    }

    public function test_customer_staff_and_admin_cannot_confirm(): void
    {
        $order = $this->pendingOrder();

        foreach ([
            $this->buyerId,
            $this->staffId,
            $this->adminId,
        ] as $uid) {
            $this->authenticate($uid);

            $this->postJson(
                $this->confirmUrl($order['id']),
                $this->cash()
            )->assertStatus(403);
        }

        $this->assertPending($order);
    }

    public function test_revoked_permission_blocks_existing_order(): void
    {
        $order = $this->pendingOrder();

        $this->authenticate($this->adminId);

        $this->patchJson(
            $this->permissionUrl(),
            ['allowed' => false]
        )->assertOk();

        $this->authenticate($this->sellerId);

        $this->postJson(
            $this->confirmUrl($order['id']),
            $this->cash()
        )->assertStatus(403);

        $this->assertPending($order);
    }

    public function test_disabled_cash_blocks_confirmation(): void
    {
        $order = $this->pendingOrder();

        $this->authenticate($this->sellerId);

        $this->putJson(
            $this->settingsUrl(),
            [
                'enabled' => true,
                'cash' => false,
                'externalTerminal' => true,
            ]
        )->assertOk();

        $this->postJson(
            $this->confirmUrl($order['id']),
            $this->cash()
        )->assertStatus(409);

        $this->assertPending($order);
    }

    public function test_expired_reservation_cannot_be_paid(): void
    {
        $order = $this->pendingOrder();

        $expired = new Timestamp(
            new DateTimeImmutable('-1 hour')
        );

        $this->orderRef($order['id'])->update([
            [
                'path' => 'expiresAt',
                'value' => $expired,
            ],
        ]);

        $this->event
            ->collection('reservations')
            ->document($order['reservationId'])
            ->update([
                [
                    'path' => 'expiresAt',
                    'value' => $expired,
                ],
            ]);

        $this->authenticate($this->sellerId);

        $this->postJson(
            $this->confirmUrl($order['id']),
            $this->cash()
        )->assertStatus(409);

        $this->assertPending($order);
    }

    public function test_cancelled_event_cannot_be_paid(): void
    {
        $order = $this->pendingOrder();

        $this->event->update([
            [
                'path' => 'status',
                'value' => 'cancelled',
            ],
        ]);

        $this->authenticate($this->sellerId);

        $this->postJson(
            $this->confirmUrl($order['id']),
            $this->cash()
        )->assertStatus(409);

        $this->assertPending($order);
    }

    public function test_terminal_is_disabled_by_default(): void
    {
        $order = $this->pendingOrder();

        $this->authenticate($this->sellerId);

        $this->postJson(
            $this->confirmUrl($order['id']),
            $this->terminal()
        )->assertStatus(409);

        $this->assertPending($order);
    }

    public function test_external_terminal_payment_is_registered(): void
    {
        $this->enableTerminal();

        $order = $this->pendingOrder();

        $this->authenticate($this->sellerId);

        $this->postJson(
            $this->confirmUrl($order['id']),
            $this->terminal()
        )->assertOk()
            ->assertJsonPath('status', 'paid')
            ->assertJsonCount(3, 'ticketIds');

        $payment = $this->paymentRef($order['id'])
            ->snapshot()
            ->data();

        $this->assertSame(
            'external_terminal',
            $payment['method']
        );

        $this->assertSame(
            'TERMINAL-000001',
            $payment['externalReference']
        );

        $this->assertSame(105000, $payment['amount']);
        $this->assertSame(0, $payment['change']);
    }

    public function test_terminal_requires_exact_amount(): void
    {
        $this->enableTerminal();

        $order = $this->pendingOrder();

        $this->authenticate($this->sellerId);

        foreach ([104999, 105001] as $amount) {
            $this->postJson(
                $this->confirmUrl($order['id']),
                $this->terminal(
                    'TERMINAL-000001',
                    $amount
                )
            )->assertStatus(422);
        }

        $this->assertPending($order);
    }

    public function test_terminal_requires_valid_reference(): void
    {
        $this->enableTerminal();

        $order = $this->pendingOrder();

        $this->authenticate($this->sellerId);

        $input = $this->terminal();

        unset($input['externalReference']);

        $this->postJson(
            $this->confirmUrl($order['id']),
            $input
        )->assertStatus(422);

        $this->assertPending($order);
    }

    public function test_terminal_reference_cannot_pay_two_orders(): void
    {
        $this->enableTerminal();

        $first = $this->pendingOrder('first-order-key');
        $second = $this->pendingOrder('second-order-key');

        $this->authenticate($this->sellerId);

        $this->postJson(
            $this->confirmUrl($first['id']),
            $this->terminal()
        )->assertOk();

        $this->postJson(
            $this->confirmUrl($second['id']),
            $this->terminal('terminal-000001')
        )->assertStatus(409);

        $this->assertPending($second);

        $this->assertSame(2, $this->inventory()['sold']);
        $this->assertSame(2, $this->inventory()['reserved']);
    }

    public function test_repeated_payment_is_idempotent(): void
    {
        $order = $this->pendingOrder();

        $this->authenticate($this->sellerId);

        $first = $this->postJson(
            $this->confirmUrl($order['id']),
            $this->cash()
        )->assertOk()
            ->assertJsonPath('alreadyIssued', false);

        $second = $this->postJson(
            $this->confirmUrl($order['id']),
            $this->cash()
        )->assertOk()
            ->assertJsonPath('alreadyIssued', true);

        $this->assertSame(
            $first->json('ticketIds'),
            $second->json('ticketIds')
        );

        $this->assertSame(2, $this->inventory()['sold']);
        $this->assertSame(0, $this->inventory()['reserved']);

        $this->assertSame(
            3,
            $this->firestore
                ->collection('tickets')
                ->where('orderId', '=', $order['id'])
                ->documents()
                ->size()
        );

        $this->assertSame(
            1,
            $this->firestore
                ->collection('payments')
                ->where('orderId', '=', $order['id'])
                ->documents()
                ->size()
        );
    }

    public function test_repeated_payment_cannot_change_amount(): void
    {
        $order = $this->pendingOrder();

        $this->authenticate($this->sellerId);

        $this->postJson(
            $this->confirmUrl($order['id']),
            $this->cash()
        )->assertOk();

        $this->postJson(
            $this->confirmUrl($order['id']),
            $this->cash(160000)
        )->assertStatus(409);

        $payment = $this->paymentRef($order['id'])
            ->snapshot()
            ->data();

        $this->assertSame(
            150000,
            $payment['amountReceived']
        );
    }

    public function test_payment_creates_audit(): void
    {
        $order = $this->pendingOrder();

        $this->authenticate($this->sellerId);

        $this->postJson(
            $this->confirmUrl($order['id']),
            $this->cash()
        )->assertOk();

        $audit = $this->firestore
            ->collection('audit_logs')
            ->document(
                hash(
                    'sha256',
                    'presential-payment:' . $order['id']
                )
            )
            ->snapshot()
            ->data();

        $this->assertSame(
            'presential_payment_confirmed',
            $audit['action']
        );

        $this->assertSame(
            $this->sellerId,
            $audit['actorId']
        );

        $this->assertSame(
            'seller',
            $audit['actorRole']
        );

        $this->assertSame(105000, $audit['amount']);

        $this->assertTrue($audit['simulation']);

        $this->assertArrayNotHasKey('qrToken', $audit);
        $this->assertArrayNotHasKey('email', $audit);
    }

    public function test_failed_emission_does_not_register_payment(): void
    {
        $order = $this->pendingOrder();

        // Provocar un conflicto de auditoria.
        $this->firestore
            ->collection('audit_logs')
            ->document(
                hash(
                    'sha256',
                    'presential-issued:' . $order['id']
                )
            )
            ->set([
                'action' => 'test_conflict',
                'resourceId' => $order['id'],
            ]);

        $this->authenticate($this->sellerId);

        $response = $this->postJson(
            $this->confirmUrl($order['id']),
            $this->cash()
        );

        $this->assertContains(
            $response->getStatusCode(),
            [409, 500, 503]
        );

        $this->assertPending($order);

        $this->assertSame(0, $this->inventory()['sold']);
        $this->assertSame(2, $this->inventory()['reserved']);

        $this->assertFalse(
            $this->firestore
                ->collection('audit_logs')
                ->document(
                    hash(
                        'sha256',
                        'presential-payment:' . $order['id']
                    )
                )
                ->snapshot()
                ->exists()
        );
    }

    public function test_payment_details_are_available_in_reports(): void
    {
        $order = $this->pendingOrder();

        $this->authenticate($this->sellerId);

        $this->postJson(
            $this->confirmUrl($order['id']),
            $this->cash()
        )->assertOk();

        $report = app(SalesReportService::class)
            ->payments(
                $this->firestore,
                $this->sellerId,
                null,
                1,
                20,
                ['eventId' => $this->eventId]
            );

        $this->assertSame(
            105000,
            $report['summary']['totalAmount']
        );

        $this->assertSame(1, $report['count']);

        $record = $report['records'][0];

        $this->assertSame(
            'confirmed',
            $record['paymentStatus']
        );

        $this->assertSame(
            'cash',
            $record['paymentDetails']['method']
        );

        $this->assertSame(
            45000,
            $record['paymentDetails']['change']
        );

        $this->assertTrue(
            $record['paymentDetails']['simulation']
        );

        $this->assertFalse(
            $report['paymentVerification']['providerReconciled']
        );
    }

    public function test_missing_manual_payment_is_inconsistent(): void
    {
        $order = $this->pendingOrder();

        $this->authenticate($this->sellerId);

        $this->postJson(
            $this->confirmUrl($order['id']),
            $this->cash()
        )->assertOk();

        $this->paymentRef($order['id'])->delete();

        $report = app(SalesReportService::class)
            ->payments(
                $this->firestore,
                $this->sellerId,
                null,
                1,
                20,
                ['eventId' => $this->eventId]
            );

        $this->assertSame(
            'inconsistent',
            $report['records'][0]['paymentStatus']
        );

        $this->assertSame(
            0,
            $report['summary']['totalAmount']
        );
    }

    public function test_confirmation_requires_authentication(): void
    {
        $order = $this->pendingOrder();

        $this->postJson(
            $this->confirmUrl($order['id']),
            $this->cash()
        )->assertStatus(401);

        $this->assertPending($order);
    }

    private function runPaymentWorkers(
        array $operations,
        string $worker = 'PresentialPaymentConcurrencyWorker.php'
    ): array {
        $processes = [];
        $inputs = [];

        try {
            foreach ($operations as $operation) {
                $input = new \Symfony\Component\Process\InputStream();

                $process = new \Symfony\Component\Process\Process(
                    [
                        PHP_BINARY,
                        base_path(
                            'tests/Support/' . $worker
                        ),
                        $operation['uid'] ?? $this->sellerId,
                        $this->eventId,
                        $operation['orderId'],
                        base64_encode(
                            json_encode(
                                $operation['input'],
                                JSON_THROW_ON_ERROR
                            )
                        ),
                    ],
                    base_path(),
                    [
                        'APP_ENV' => 'testing',
                        'FIRESTORE_EMULATOR_HOST' => '127.0.0.1:8080',
                        'GOOGLE_CLOUD_PROJECT' => 'demo-bluepass-hu04',
                    ]
                );

                $process->setTimeout(60);
                $process->setInput($input);

                $processes[] = $process;
                $inputs[] = $input;

                $process->start();
            }

            foreach ($processes as $process) {
                $ready = $process->waitUntil(
                    static function (
                        string $type,
                        string $output
                    ) use ($process): bool {
                        return str_contains(
                            $process->getOutput(),
                            'READY'
                        );
                    }
                );

                $this->assertTrue($ready);
            }

            foreach ($inputs as $input) {
                $input->write("START\n");
                $input->close();
            }

            $results = [];

            foreach ($processes as $process) {
                $process->wait();

                $this->assertTrue(
                    $process->isSuccessful(),
                    $process->getErrorOutput()
                );

                $output = trim(
                    str_replace(
                        "READY\n",
                        '',
                        str_replace(
                            "\r\n",
                            "\n",
                            $process->getOutput()
                        )
                    )
                );

                $results[] = json_decode(
                    $output,
                    true,
                    512,
                    JSON_THROW_ON_ERROR
                );
            }

            return $results;

        } finally {
            foreach ($inputs as $input) {
                $input->close();
            }

            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
        }
    }

    public function test_concurrent_cash_payments_are_idempotent(): void
    {
        $order = $this->pendingOrder();

        $results = $this->runPaymentWorkers([
            [
                'orderId' => $order['id'],
                'input' => $this->cash(),
            ],
            [
                'orderId' => $order['id'],
                'input' => $this->cash(),
            ],
        ]);

        $this->assertTrue(
            $results[0]['success'],
            json_encode($results)
        );

        $this->assertTrue(
            $results[1]['success'],
            json_encode($results)
        );

        $this->assertSame(
            $results[0]['result']['ticketIds'],
            $results[1]['result']['ticketIds']
        );

        $retries = [
            $results[0]['result']['alreadyIssued'],
            $results[1]['result']['alreadyIssued'],
        ];

        sort($retries);

        $this->assertSame([false, true], $retries);

        $this->assertSame(2, $this->inventory()['sold']);
        $this->assertSame(0, $this->inventory()['reserved']);
        $this->assertSame(1, $this->inventory('vip')['sold']);
        $this->assertSame(0, $this->inventory('vip')['reserved']);

        $this->assertSame(
            1,
            $this->firestore
                ->collection('payments')
                ->where('orderId', '=', $order['id'])
                ->documents()
                ->size()
        );

        $this->assertSame(
            3,
            $this->firestore
                ->collection('tickets')
                ->where('orderId', '=', $order['id'])
                ->documents()
                ->size()
        );

        $this->assertSame(
            3,
            $this->firestore
                ->collection('audit_logs')
                ->where('resourceId', '=', $order['id'])
                ->documents()
                ->size()
        );
    }

    public function test_concurrent_cash_amounts_cannot_change_payment(): void
    {
        $order = $this->pendingOrder();

        $results = $this->runPaymentWorkers([
            [
                'orderId' => $order['id'],
                'input' => $this->cash(150000),
            ],
            [
                'orderId' => $order['id'],
                'input' => $this->cash(160000),
            ],
        ]);

        $successes = array_values(
            array_filter(
                $results,
                static fn (array $result): bool =>
                    $result['success'] === true
            )
        );

        $this->assertCount(
            1,
            $successes,
            json_encode($results)
        );

        $failures = array_values(
            array_filter(
                $results,
                static fn (array $result): bool =>
                    $result['success'] === false
            )
        );

        $this->assertSame(409, $failures[0]['code']);

        $payment = $this->paymentRef($order['id'])
            ->snapshot()
            ->data();

        $this->assertContains(
            $payment['amountReceived'],
            [150000, 160000]
        );

        $this->assertSame(
            $payment['amountReceived'] - 105000,
            $payment['change']
        );

        $this->assertSame(2, $this->inventory()['sold']);
        $this->assertSame(0, $this->inventory()['reserved']);
        $this->assertSame(1, $this->inventory('vip')['sold']);
        $this->assertSame(0, $this->inventory('vip')['reserved']);

        $this->assertSame(
            3,
            $this->firestore
                ->collection('tickets')
                ->where('orderId', '=', $order['id'])
                ->documents()
                ->size()
        );
    }

    public function test_concurrent_terminal_reference_cannot_pay_two_orders(): void
    {
        $this->enableTerminal();

        $first = $this->pendingOrder('concurrent-first-key');
        $second = $this->pendingOrder('concurrent-second-key');

        $input = $this->terminal('TERMINAL-CONCURRENT-001');

        $results = $this->runPaymentWorkers([
            [
                'orderId' => $first['id'],
                'input' => $input,
            ],
            [
                'orderId' => $second['id'],
                'input' => $input,
            ],
        ]);

        $successes = array_values(
            array_filter(
                $results,
                static fn (array $result): bool =>
                    $result['success'] === true
            )
        );

        $this->assertCount(
            1,
            $successes,
            json_encode($results)
        );

        $winnerId = $successes[0]['result']['orderId'];

        $loser = $winnerId === $first['id']
            ? $second
            : $first;

        $this->assertPending($loser);

        $this->assertTrue(
            $this->paymentRef($winnerId)
                ->snapshot()
                ->exists()
        );

        $this->assertSame(2, $this->inventory()['sold']);
        $this->assertSame(2, $this->inventory()['reserved']);
        $this->assertSame(1, $this->inventory('vip')['sold']);
        $this->assertSame(1, $this->inventory('vip')['reserved']);

        $this->assertSame(
            3,
            $this->firestore
                ->collection('tickets')
                ->where('orderId', '=', $winnerId)
                ->documents()
                ->size()
        );
    }

    public function test_cash_payment_is_counted_in_dashboards(): void
    {
        $order = $this->pendingOrder();

        $this->authenticate($this->sellerId);

        $this->postJson(
            $this->confirmUrl($order['id']),
            $this->cash()
        )->assertOk();

        $dashboard = app(
            \App\Services\DashboardReportService::class
        );

        $filters = [
            'eventId' => $this->eventId,
        ];

        $seller = $dashboard->sellerSummary(
            $this->firestore,
            $this->sellerId,
            $filters
        );

        $admin = $dashboard->administrativeSummary(
            $this->firestore,
            $filters
        );

        foreach ([$seller, $admin] as $result) {
            $sales = $result['sales'];

            $this->assertSame(1, $sales['confirmedOrders']);
            $this->assertSame(3, $sales['confirmedTicketQuantity']);
            $this->assertSame(100000, $sales['subtotal']);
            $this->assertSame(5000, $sales['fees']);
            $this->assertSame(105000, $sales['total']);
            $this->assertSame(0, $sales['inconsistentPayments']);

            $this->assertFalse(
                $result['paymentVerification']['providerReconciled']
            );
        }
    }

    public function test_inconsistent_manual_payment_is_excluded_from_dashboard(): void
    {
        $order = $this->pendingOrder();

        $this->authenticate($this->sellerId);

        $this->postJson(
            $this->confirmUrl($order['id']),
            $this->cash()
        )->assertOk();

        // Simular un registro de pago inconsistente.
        $this->paymentRef($order['id'])->update([
            [
                'path' => 'amount',
                'value' => 1,
            ],
        ]);

        $result = app(
            \App\Services\DashboardReportService::class
        )->sellerSummary(
            $this->firestore,
            $this->sellerId,
            ['eventId' => $this->eventId]
        );

        $sales = $result['sales'];

        $this->assertSame(0, $sales['confirmedOrders']);
        $this->assertSame(0, $sales['confirmedTicketQuantity']);
        $this->assertSame(0, $sales['total']);
        $this->assertSame(1, $sales['inconsistentPaidOrders']);
        $this->assertSame(1, $sales['inconsistentPayments']);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->firestore)) {
                foreach ([
                    $this->sellerId,
                    $this->adminId,
                ] as $actorId) {
                    $audits = $this->firestore
                        ->collection('audit_logs')
                        ->where('actorId', '=', $actorId)
                        ->documents();

                    foreach ($audits as $audit) {
                        $audit->reference()->delete();
                    }
                }

                $deleted = [];

                foreach (
                    array_reverse($this->documents)
                    as $document
                ) {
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
