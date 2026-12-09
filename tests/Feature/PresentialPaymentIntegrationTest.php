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
            ->with('presential-payment-test-token', true)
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
        string $key = 'presential-payment-key'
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
        array $operations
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
                            'tests/Support/PresentialPaymentConcurrencyWorker.php'
                        ),
                        $this->sellerId,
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