<?php

declare(strict_types=1);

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

class RefundIntegrationTest extends TestCase
{
    private ?FirestoreClient $firestore = null;

    private array $documents = [];

    private array $orderIds = [];

    private string $prefix;

    private string $adminId;

    private string $customerId;

    private string $otherCustomerId;

    private string $sellerId;

    private string $staffId;

    protected function setUp(): void
    {
        parent::setUp();

        // Impedir escrituras en Firebase real.
        $this->assertSame(
            'testing',
            app()->environment()
        );

        $this->assertSame(
            '127.0.0.1:8080',
            getenv('FIRESTORE_EMULATOR_HOST')
        );

        $this->assertSame(
            'demo-bluepass-hu04',
            getenv('GOOGLE_CLOUD_PROJECT')
        );

        $db = app(FirestoreClient::class);

        $this->assertSame(
            'projects/demo-bluepass-hu04/databases/(default)/documents/refunds',
            $db->collection('refunds')->name()
        );

        $this->firestore = $db;

        $this->prefix = 'hu19-refund-' .
            bin2hex(random_bytes(8));

        $this->app->instance(
            Auth::class,
            Mockery::mock(Auth::class)
        );

        $this->adminId = $this->createUser('admin');

        $this->customerId = $this->createUser('customer');

        $this->otherCustomerId =
            $this->createUser('customer');

        $this->sellerId = $this->createUser('seller');

        $this->staffId = $this->createUser('staff');
    }

    private function seedDocument(
        string $collection,
        string $id,
        array $data
    ): void {
        $reference = $this->firestore
            ->collection($collection)
            ->document($id);

        $this->documents[] = $reference;

        $reference->create($data);
    }

    private function createUser(
        string $role,
        string $status = 'active'
    ): string {
        $id = $this->prefix
            . '-user-'
            . bin2hex(random_bytes(5));

        $this->seedDocument('users', $id, [
            'name' => 'Usuario de prueba',
            'email' => $id . '@example.com',
            'authSubject' => $id,
            'role' => $role,
            'status' => $status,
        ]);

        return $id;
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
            'createdAt' => '2026-12-01T12:00:00Z',
        ]);

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->with('hu19-refund-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(Auth::class, $auth);

        $this->withToken('hu19-refund-token');
    }

    private function timestamp(
        string $value = 'now'
    ): Timestamp {
        return new Timestamp(
            new DateTimeImmutable($value)
        );
    }

    private function createOrder(
        ?string $userId = null,
        array $extra = [],
        bool $withPayment = false
    ): array {
        $uid = $userId ?? $this->customerId;

        $eventId = $this->prefix
            . '-event-'
            . bin2hex(random_bytes(5));

        $orderId = $this->prefix
            . '-order-'
            . bin2hex(random_bytes(5));

        $paymentReference = $this->prefix
            . '-payment-'
            . bin2hex(random_bytes(5));

        if ($withPayment) {
            $paymentReference = 'presential-cash-' .
                hash('sha256', $orderId);
        }

        $paymentReferenceId = hash(
            'sha256',
            $paymentReference
        );

        $ticketIds = app(TicketIdGenerator::class)
            ->generateForOrder($orderId, 2);

        $this->orderIds[] = $orderId;

        $this->seedDocument('events', $eventId, [
            'sellerId' => $this->sellerId,
            'name' => 'Evento de devoluciones',
            'description' => 'Evento para pruebas de HU-19.',
            'category' => 'Musica',
            'venue' => 'Auditorio de prueba',
            'timezone' => 'America/Mexico_City',
            'status' => 'published',
            'visibility' => 'public',
            'isPrivate' => false,
            'date' => $this->timestamp('+10 days'),
            'endAt' => $this->timestamp('+10 days +4 hours'),
            'createdAt' => $this->timestamp('-5 days'),
            'updatedAt' => $this->timestamp(),
        ]);

        $inventory = $this->firestore
            ->collection('events')
            ->document($eventId)
            ->collection('ticketTypes')
            ->document('general');

        $this->documents[] = $inventory;

        $inventory->create([
            'name' => 'General',
            'status' => 'active',
            'capacity' => 100,
            'sold' => 2,
            'reserved' => 0,
            'price' => 25000,
            'currency' => 'MXN',
        ]);

        $order = array_replace([
            'userId' => $uid,
            'eventId' => $eventId,
            'sellerId' => $this->sellerId,
            'channel' => $withPayment
                ? 'presencial'
                : 'online',
            'status' => 'paid',
            'ticketTypeId' => 'general',
            'quantity' => 2,
            'unitPrice' => 25000,
            'subtotal' => 50000,
            'fees' => 5000,
            'total' => 55000,
            'currency' => 'MXN',
            'items' => [
                [
                    'ticketTypeId' => 'general',
                    'quantity' => 2,
                    'unitPrice' => 25000,
                    'subtotal' => 50000,
                    'currency' => 'MXN',
                ],
            ],
            'paymentReference' => $paymentReference,
            'issuedTicketIds' => $ticketIds,
            'createdAt' => $this->timestamp('-2 days'),
            'paidAt' => $this->timestamp('-1 day'),
            'updatedAt' => $this->timestamp('-1 day'),
        ], $extra);

        $this->seedDocument(
            'orders',
            $orderId,
            $order
        );

        $this->seedDocument(
            'paymentReferences',
            $paymentReferenceId,
            [
                'orderId' => $orderId,
                'paymentReference' => $paymentReference,
                'createdAt' => $this->timestamp('-1 day'),
            ]
        );

        if ($withPayment) {
            $this->seedDocument(
                'payments',
                $orderId,
                [
                    'orderId' => $orderId,
                    'eventId' => $eventId,
                    'sellerId' => $this->sellerId,
                    'channel' => 'presencial',
                    'provider' => 'manual',
                    'method' => 'cash',
                    'verificationType' => 'operator_confirmation',
                    'status' => 'approved',
                    'amount' => 55000,
                    'amountReceived' => 60000,
                    'change' => 5000,
                    'currency' => 'MXN',
                    'paymentReference' => $paymentReference,
                    'externalReference' => null,
                    'confirmedBy' => $this->sellerId,
                    'simulation' => true,
                    'confirmedAt' => $order['paidAt'],
                ]
            );
        }

        foreach ($ticketIds as $position => $ticketId) {
            $this->seedDocument('tickets', $ticketId, [
                'orderId' => $orderId,
                'eventId' => $eventId,
                'userId' => $uid,
                'ticketTypeId' => 'general',
                'position' => $position + 1,
                'status' => 'valid',
                'usedAt' => null,
                'issuedAt' => $this->timestamp('-1 day'),

                // Campos ficticios para verificar privacidad.
                'qrTokenHash' => 'private-test-hash',
                'qrTokenEncrypted' => 'private-test-data',
            ]);
        }

        return [
            'orderId' => $orderId,
            'eventId' => $eventId,
            'userId' => $uid,
            'paymentReferenceId' => $paymentReferenceId,
            'ticketIds' => $ticketIds,
            'inventory' => $inventory,
        ];
    }

    private function eligibilityUrl(array $order): string
    {
        return '/api/orders/'
            . $order['orderId']
            . '/refund-eligibility';
    }

    private function createUrl(array $order): string
    {
        return '/api/orders/'
            . $order['orderId']
            . '/refunds';
    }

    private function refundId(array $order): string
    {
        return hash(
            'sha256',
            'refund:' . $order['orderId']
        );
    }

    private function adminUrl(string $id): string
    {
        return '/api/admin/refunds/' . $id;
    }

    private function decisionUrl(string $id): string
    {
        return $this->adminUrl($id) . '/status';
    }

    private function read(
        string $collection,
        string $id
    ): array {
        $snapshot = $this->firestore
            ->collection($collection)
            ->document($id)
            ->snapshot();

        $this->assertTrue($snapshot->exists());

        return $snapshot->data();
    }

    private function createRefund(
        array $order,
        string $reason = 'Solicito la devolucion de mi pedido.'
    ): string {
        $this->authenticate($order['userId']);

        $response = $this->postJson(
            $this->createUrl($order),
            ['reason' => $reason]
        )->assertCreated();

        $id = $response->json('refund.id');

        $this->assertSame(
            $this->refundId($order),
            $id
        );

        return $id;
    }

    private function audits(string $refundId): array
    {
        $result = [];

        foreach (
            $this->firestore
                ->collection('audit_logs')
                ->where('resourceId', '=', $refundId)
                ->documents() as $document
        ) {
            if ($document->exists()) {
                $result[] = $document->data();
            }
        }

        return $result;
    }

    private function commercialSnapshot(array $order): array
    {
        $tickets = [];

        foreach ($order['ticketIds'] as $ticketId) {
            $tickets[$ticketId] = $this->read(
                'tickets',
                $ticketId
            );
        }

        $payment = $this->firestore
            ->collection('payments')
            ->document($order['orderId'])
            ->snapshot();

        return [
            'order' => $this->read(
                'orders',
                $order['orderId']
            ),
            'reference' => $this->read(
                'paymentReferences',
                $order['paymentReferenceId']
            ),
            'payment' => $payment->exists()
                ? $payment->data()
                : null,
            'tickets' => $tickets,
            'inventory' => $order['inventory']
                ->snapshot()
                ->data(),
        ];
    }

    // ELEGIBILIDAD DEL COMPRADOR.

    public function test_hu08_owner_can_consult_technical_eligibility(): void
    {
        $order = $this->createOrder();

        $this->authenticate($this->customerId);

        $this->getJson(
            $this->eligibilityUrl($order)
        )
            ->assertOk()
            ->assertJsonPath('eligible', true)
            ->assertJsonPath('amount', 55000)
            ->assertJsonPath('currency', 'MXN')
            ->assertJsonPath('simulation', true)
            ->assertJsonPath(
                'commercialPolicyConfirmed',
                false
            )
            ->assertJsonPath(
                'providerReconciled',
                false
            )
            ->assertJsonCount(2, 'tickets');
    }

    public function test_hu08_unpaid_order_is_not_eligible(): void
    {
        $order = $this->createOrder(
            null,
            ['status' => 'pending']
        );

        $this->authenticate($this->customerId);

        $this->getJson(
            $this->eligibilityUrl($order)
        )
            ->assertOk()
            ->assertJsonPath('eligible', false)
            ->assertJsonPath(
                'reason',
                'ORDER_NOT_ELIGIBLE'
            );

        $this->postJson(
            $this->createUrl($order),
            ['reason' => 'Solicitud de devolucion.']
        )->assertStatus(409);
    }

    public function test_hu08_other_customer_cannot_consult_eligibility(): void
    {
        $order = $this->createOrder();

        $this->authenticate($this->otherCustomerId);

        $this->getJson(
            $this->eligibilityUrl($order)
        )->assertNotFound();

        $this->postJson(
            $this->createUrl($order),
            ['reason' => 'Solicitud de devolucion.']
        )->assertNotFound();
    }

    public function test_hu08_used_ticket_prevents_request(): void
    {
        $order = $this->createOrder();

        $this->firestore
            ->collection('tickets')
            ->document($order['ticketIds'][0])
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

        $this->authenticate($this->customerId);

        $this->getJson(
            $this->eligibilityUrl($order)
        )
            ->assertOk()
            ->assertJsonPath('eligible', false);

        $this->postJson(
            $this->createUrl($order),
            ['reason' => 'Solicitud de devolucion.']
        )->assertStatus(409);
    }

    public function test_hu08_missing_payment_reference_prevents_request(): void
    {
        $order = $this->createOrder();

        $this->firestore
            ->collection('paymentReferences')
            ->document($order['paymentReferenceId'])
            ->delete();

        $this->authenticate($this->customerId);

        $this->postJson(
            $this->createUrl($order),
            ['reason' => 'Solicitud de devolucion.']
        )->assertStatus(409);
    }

    // REGISTRO DE SOLICITUDES.

    public function test_hu08_customer_can_create_refund_request(): void
    {
        $order = $this->createOrder();

        $before = $this->commercialSnapshot($order);

        $id = $this->createRefund($order);

        $refund = $this->read('refunds', $id);

        $this->assertSame(
            'requested',
            $refund['status']
        );

        $this->assertSame(55000, $refund['amount']);

        $this->assertSame(
            $order['ticketIds'],
            $refund['ticketIds']
        );

        $this->assertSame(
            $this->customerId,
            $refund['userId']
        );

        $this->assertFalse(
            $refund['refundConfirmed']
        );

        $this->assertTrue($refund['simulation']);

        $this->assertNull($refund['reference']);

        $this->assertNull($refund['completedAt']);

        $this->assertEquals(
            $before,
            $this->commercialSnapshot($order)
        );

        $audits = $this->audits($id);

        $this->assertCount(1, $audits);

        $this->assertSame(
            'created',
            $audits[0]['action']
        );

        $this->assertSame(
            'customer',
            $audits[0]['actorRole']
        );
    }

    public function test_hu08_identical_request_is_idempotent(): void
    {
        $order = $this->createOrder();

        $id = $this->createRefund($order);

        $before = $this->read('refunds', $id);

        $this->postJson(
            $this->createUrl($order),
            [
                'reason' =>
                    'Solicito la devolucion de mi pedido.',
            ]
        )
            ->assertOk()
            ->assertJsonPath('idempotent', true)
            ->assertJsonPath('refund.id', $id);

        $this->assertEquals(
            $before,
            $this->read('refunds', $id)
        );

        $this->assertCount(1, $this->audits($id));
    }

    public function test_hu08_different_repeated_request_is_rejected(): void
    {
        $order = $this->createOrder();

        $id = $this->createRefund($order);

        $this->postJson(
            $this->createUrl($order),
            ['reason' => 'Un motivo de devolucion diferente.']
        )->assertStatus(409);

        $this->assertCount(1, $this->audits($id));
    }

    public function test_hu08_customer_cannot_manipulate_refund_amount(): void
    {
        $order = $this->createOrder();

        $this->authenticate($this->customerId);

        foreach ([
            'amount' => 99999999,
            'status' => 'completed',
            'currency' => 'USD',
            'userId' => $this->otherCustomerId,
            'refundConfirmed' => true,
            'reference' => 'fake-refund',
            'ticketIds' => ['other-ticket'],
        ] as $field => $value) {
            $this->postJson(
                $this->createUrl($order),
                [
                    'reason' => 'Solicitud de devolucion.',
                    $field => $value,
                ]
            )->assertStatus(422);
        }

        $snapshot = $this->firestore
            ->collection('refunds')
            ->document($this->refundId($order))
            ->snapshot();

        $this->assertFalse($snapshot->exists());
    }

    public function test_hu08_invalid_reason_is_rejected(): void
    {
        $order = $this->createOrder();

        $this->authenticate($this->customerId);

        foreach ([
            null,
            '',
            'corto',
            str_repeat('a', 2001),
        ] as $reason) {
            $this->postJson(
                $this->createUrl($order),
                ['reason' => $reason]
            )->assertStatus(422);
        }
    }

    public function test_hu08_existing_request_changes_eligibility(): void
    {
        $order = $this->createOrder();

        $id = $this->createRefund($order);

        $this->getJson(
            $this->eligibilityUrl($order)
        )
            ->assertOk()
            ->assertJsonPath('eligible', false)
            ->assertJsonPath('reason', 'EXISTING_REQUEST')
            ->assertJsonPath('refundId', $id)
            ->assertJsonPath(
                'refundStatus',
                'requested'
            );
    }

    // CONSULTA PROPIA DEL COMPRADOR.

    public function test_hu19_customer_lists_only_own_refunds(): void
    {
        $own = $this->createOrder();

        $other = $this->createOrder(
            $this->otherCustomerId
        );

        $ownId = $this->createRefund($own);

        $otherId = $this->createRefund($other);

        $this->authenticate($this->customerId);

        $response = $this->getJson('/api/refunds')
            ->assertOk()
            ->assertJsonPath('count', 1);

        $ids = array_column(
            $response->json('refunds'),
            'id'
        );

        $this->assertContains($ownId, $ids);

        $this->assertNotContains($otherId, $ids);
    }

    public function test_hu19_customer_can_consult_own_refund_detail(): void
    {
        $order = $this->createOrder();

        $id = $this->createRefund($order);

        $this->getJson('/api/refunds/' . $id)
            ->assertOk()
            ->assertJsonPath('refund.id', $id)
            ->assertJsonPath('order.id', $order['orderId'])
            ->assertJsonPath('payment.amount', 55000)
            ->assertJsonCount(2, 'tickets');
    }

    public function test_hu19_customer_cannot_consult_other_refund(): void
    {
        $order = $this->createOrder();

        $id = $this->createRefund($order);

        $this->authenticate($this->otherCustomerId);

        $this->getJson('/api/refunds/' . $id)
            ->assertNotFound();
    }

    public function test_hu19_customer_pagination_is_authorized(): void
    {
        $first = $this->createOrder();

        $second = $this->createOrder();

        $firstId = $this->createRefund($first);

        $secondId = $this->createRefund($second);

        $response = $this->getJson(
            '/api/refunds?limit=1'
        )
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath(
                'pagination.hasNextPage',
                true
            );

        $cursor = $response->json(
            'pagination.nextCursor'
        );

        $next = $this->getJson(
            '/api/refunds?limit=1&cursor=' . $cursor
        )
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath(
                'pagination.hasNextPage',
                false
            );

        $this->assertEqualsCanonicalizing(
            [$firstId, $secondId],
            [
                $response->json('refunds.0.id'),
                $next->json('refunds.0.id'),
            ]
        );
    }

    // CONSULTA ADMINISTRATIVA.

    public function test_hu19_admin_can_list_refunds(): void
    {
        $order = $this->createOrder();

        $id = $this->createRefund($order);

        $this->authenticate($this->adminId);

        $found = false;

        $cursor = null;

        do {
            $url = '/api/admin/refunds?limit=50';

            if ($cursor !== null) {
                $url .= '&cursor=' . $cursor;
            }

            $response = $this->getJson($url)
                ->assertOk();

            $ids = array_column(
                $response->json('refunds'),
                'id'
            );

            if (in_array($id, $ids, true)) {
                $found = true;
                break;
            }

            $cursor = $response->json(
                'pagination.nextCursor'
            );

        } while ($cursor !== null);

        $this->assertTrue($found);
    }

    public function test_hu19_admin_can_consult_order_payment_and_tickets(): void
    {
        $order = $this->createOrder();

        $id = $this->createRefund($order);

        $this->authenticate($this->adminId);

        $response = $this->getJson(
            $this->adminUrl($id)
        )
            ->assertOk()
            ->assertJsonPath('refund.amount', 55000)
            ->assertJsonPath('order.id', $order['orderId'])
            ->assertJsonPath(
                'payment.source',
                'paymentReferences'
            )
            ->assertJsonPath(
                'payment.providerReconciled',
                false
            )
            ->assertJsonCount(2, 'tickets');

        foreach ($response->json('tickets') as $ticket) {
            $this->assertArrayNotHasKey(
                'qrTokenHash',
                $ticket
            );

            $this->assertArrayNotHasKey(
                'qrTokenEncrypted',
                $ticket
            );

            $this->assertArrayNotHasKey(
                'qrValue',
                $ticket
            );
        }
    }

    public function test_hu19_admin_can_consult_manual_payment(): void
    {
        $order = $this->createOrder(
            null,
            [],
            true
        );

        $id = $this->createRefund($order);

        $this->authenticate($this->adminId);

        $this->getJson(
            $this->adminUrl($id)
        )
            ->assertOk()
            ->assertJsonPath(
                'payment.source',
                'payments'
            )
            ->assertJsonPath(
                'payment.status',
                'approved'
            )
            ->assertJsonPath(
                'payment.amount',
                55000
            )
            ->assertJsonPath(
                'payment.method',
                'cash'
            )
            ->assertJsonPath(
                'payment.providerReconciled',
                false
            );
    }

    public function test_hu19_customer_cannot_access_admin_refunds(): void
    {
        $order = $this->createOrder();

        $id = $this->createRefund($order);

        $this->getJson('/api/admin/refunds')
            ->assertForbidden();

        $this->getJson(
            $this->adminUrl($id)
        )->assertForbidden();
    }

    // DECISIONES ADMINISTRATIVAS.

    public function test_hu19_admin_can_approve_without_refunding(): void
    {
        $order = $this->createOrder();

        $id = $this->createRefund($order);

        $before = $this->commercialSnapshot($order);

        $this->authenticate($this->adminId);

        $this->patchJson(
            $this->decisionUrl($id),
            [
                'status' => 'approved',
                'reason' => 'Solicitud revisada administrativamente.',
            ]
        )
            ->assertOk()
            ->assertJsonPath('changed', true)
            ->assertJsonPath(
                'refund.status',
                'approved'
            )
            ->assertJsonPath(
                'refund.refundConfirmed',
                false
            )
            ->assertJsonPath(
                'refund.reference',
                null
            )
            ->assertJsonPath(
                'refund.completedAt',
                null
            );

        $refund = $this->read('refunds', $id);

        $this->assertSame(
            $this->adminId,
            $refund['decidedBy']
        );

        $this->assertInstanceOf(
            Timestamp::class,
            $refund['decidedAt']
        );

        $this->assertEquals(
            $before,
            $this->commercialSnapshot($order)
        );

        $audits = $this->audits($id);

        $this->assertCount(2, $audits);

        $decisions = array_values(
            array_filter(
                $audits,
                fn ($audit) =>
                    ($audit['action'] ?? null)
                        === 'updated'
            )
        );

        $this->assertCount(1, $decisions);

        $this->assertSame(
            'requested',
            $decisions[0]['previousStatus']
        );

        $this->assertSame(
            'approved',
            $decisions[0]['newStatus']
        );
    }

    public function test_hu19_admin_can_reject_without_commercial_changes(): void
    {
        $order = $this->createOrder();

        $id = $this->createRefund($order);

        $before = $this->commercialSnapshot($order);

        $this->authenticate($this->adminId);

        $this->patchJson(
            $this->decisionUrl($id),
            [
                'status' => 'rejected',
                'reason' => 'Solicitud rechazada durante la revision.',
            ]
        )
            ->assertOk()
            ->assertJsonPath(
                'refund.status',
                'rejected'
            )
            ->assertJsonPath(
                'refund.refundConfirmed',
                false
            );

        $this->assertEquals(
            $before,
            $this->commercialSnapshot($order)
        );

        $this->assertCount(2, $this->audits($id));
    }

    public function test_hu19_admin_cannot_mark_refund_completed(): void
    {
        $order = $this->createOrder();

        $id = $this->createRefund($order);

        $before = $this->read('refunds', $id);

        $this->authenticate($this->adminId);

        $this->patchJson(
            $this->decisionUrl($id),
            [
                'status' => 'completed',
                'reason' => 'Intento de finalizar la devolucion.',
            ]
        )->assertStatus(422);

        $this->assertEquals(
            $before,
            $this->read('refunds', $id)
        );

        $this->assertCount(1, $this->audits($id));
    }

    public function test_hu19_repeated_decision_is_idempotent(): void
    {
        $order = $this->createOrder();

        $id = $this->createRefund($order);

        $this->authenticate($this->adminId);

        $payload = [
            'status' => 'approved',
            'reason' => 'Solicitud revisada administrativamente.',
        ];

        $this->patchJson(
            $this->decisionUrl($id),
            $payload
        )
            ->assertOk()
            ->assertJsonPath('changed', true);

        $before = $this->read('refunds', $id);

        $this->patchJson(
            $this->decisionUrl($id),
            $payload
        )
            ->assertOk()
            ->assertJsonPath('changed', false);

        $this->assertEquals(
            $before,
            $this->read('refunds', $id)
        );

        $this->assertCount(2, $this->audits($id));
    }

    public function test_hu19_conflicting_decision_is_rejected(): void
    {
        $order = $this->createOrder();

        $id = $this->createRefund($order);

        $this->authenticate($this->adminId);

        $this->patchJson(
            $this->decisionUrl($id),
            [
                'status' => 'approved',
                'reason' => 'Solicitud revisada administrativamente.',
            ]
        )->assertOk();

        $this->patchJson(
            $this->decisionUrl($id),
            [
                'status' => 'rejected',
                'reason' => 'Intento de cambiar una decision anterior.',
            ]
        )->assertStatus(409);

        $this->assertSame(
            'approved',
            $this->read('refunds', $id)['status']
        );

        $this->assertCount(2, $this->audits($id));
    }

    public function test_hu19_customer_seller_and_staff_cannot_decide(): void
    {
        $order = $this->createOrder();

        $id = $this->createRefund($order);

        foreach ([
            $this->customerId,
            $this->sellerId,
            $this->staffId,
        ] as $uid) {
            $this->authenticate($uid);

            $this->patchJson(
                $this->decisionUrl($id),
                [
                    'status' => 'approved',
                    'reason' => 'Intento de decision no autorizada.',
                ]
            )->assertForbidden();
        }

        $this->assertSame(
            'requested',
            $this->read('refunds', $id)['status']
        );

        $this->assertCount(1, $this->audits($id));
    }

    public function test_hu19_suspended_admin_cannot_decide(): void
    {
        $order = $this->createOrder();

        $id = $this->createRefund($order);

        $admin = $this->createUser(
            'admin',
            'suspended'
        );

        $this->authenticate($admin);

        $this->patchJson(
            $this->decisionUrl($id),
            [
                'status' => 'approved',
                'reason' => 'Intento de decision no autorizada.',
            ]
        )->assertForbidden();

        $this->assertCount(1, $this->audits($id));
    }

    public function test_hu19_admin_cannot_inject_refund_confirmation(): void
    {
        $order = $this->createOrder();

        $id = $this->createRefund($order);

        $this->authenticate($this->adminId);

        foreach ([
            'refundConfirmed' => true,
            'reference' => 'fake-refund-reference',
            'amount' => 999999,
            'completedAt' => '2026-12-11T12:00:00Z',
        ] as $field => $value) {
            $this->patchJson(
                $this->decisionUrl($id),
                [
                    'status' => 'approved',
                    'reason' => 'Solicitud revisada administrativamente.',
                    $field => $value,
                ]
            )->assertStatus(422);
        }

        $this->assertSame(
            'requested',
            $this->read('refunds', $id)['status']
        );

        $this->assertCount(1, $this->audits($id));
    }

    public function test_hu19_approval_revalidates_ticket_usage(): void
    {
        $order = $this->createOrder();

        $id = $this->createRefund($order);

        $this->firestore
            ->collection('tickets')
            ->document($order['ticketIds'][0])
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

        $this->authenticate($this->adminId);

        $this->patchJson(
            $this->decisionUrl($id),
            [
                'status' => 'approved',
                'reason' => 'Solicitud revisada administrativamente.',
            ]
        )->assertStatus(409);

        $this->assertSame(
            'requested',
            $this->read('refunds', $id)['status']
        );

        $this->assertCount(1, $this->audits($id));
    }

    public function test_hu19_guest_cannot_access_refunds(): void
    {
        $this->getJson('/api/refunds')
            ->assertUnauthorized();

        $this->getJson('/api/admin/refunds')
            ->assertUnauthorized();
    }

    // LIMPIEZA EXCLUSIVA DE DOCUMENTOS DE PRUEBA.

    public function test_hu19_admin_listing_includes_commercial_context(): void
    {
        $order = $this->createOrder();

        $id = $this->createRefund($order);

        $this->authenticate($this->adminId);

        $cursor = null;
        $row = null;

        do {
            $url = '/api/admin/refunds?limit=50';

            if ($cursor !== null) {
                $url .= '&cursor=' . $cursor;
            }

            $response = $this->getJson($url)
                ->assertOk();

            foreach ($response->json('refunds') as $refund) {
                if ($refund['id'] === $id) {
                    $row = $refund;
                    break;
                }
            }

            $cursor = $response->json(
                'pagination.nextCursor'
            );

        } while ($row === null && $cursor !== null);

        $this->assertNotNull($row);

        $this->assertTrue(
            $row['contextAvailable']
        );

        $this->assertSame(
            $order['orderId'],
            $row['order']['id']
        );

        $this->assertSame(
            55000,
            $row['payment']['amount']
        );

        $this->assertFalse(
            $row['payment']['providerReconciled']
        );

        $this->assertCount(2, $row['tickets']);

        foreach ($row['tickets'] as $ticket) {
            $this->assertArrayNotHasKey(
                'qrTokenHash',
                $ticket
            );

            $this->assertArrayNotHasKey(
                'qrTokenEncrypted',
                $ticket
            );
        }
    }

    public function test_hu19_listing_preserves_inconsistent_refund_without_exposing_context(): void
    {
        $order = $this->createOrder();

        $id = $this->createRefund($order);

        $this->firestore
            ->collection('orders')
            ->document($order['orderId'])
            ->delete();

        $this->authenticate($this->adminId);

        $row = null;
        $cursor = null;

        do {
            $url = '/api/admin/refunds?limit=50';

            if ($cursor !== null) {
                $url .= '&cursor=' . $cursor;
            }

            $response = $this->getJson($url)
                ->assertOk();

            foreach ($response->json('refunds') as $refund) {
                if ($refund['id'] === $id) {
                    $row = $refund;
                    break;
                }
            }

            $cursor = $response->json(
                'pagination.nextCursor'
            );

        } while ($row === null && $cursor !== null);

        $this->assertNotNull($row);

        $this->assertFalse(
            $row['contextAvailable']
        );

        $this->assertNull($row['order']);
        $this->assertNull($row['payment']);
        $this->assertSame([], $row['tickets']);
        $this->assertSame('requested', $row['status']);
    }

    public function test_hu08_manual_payment_record_is_required(): void
    {
        $order = $this->createOrder(
            null,
            [],
            true
        );

        $this->firestore
            ->collection('payments')
            ->document($order['orderId'])
            ->delete();

        $this->authenticate($this->customerId);

        $this->getJson(
            $this->eligibilityUrl($order)
        )
            ->assertOk()
            ->assertJsonPath('eligible', false);

        $this->postJson(
            $this->createUrl($order),
            ['reason' => 'Solicitud de devolucion.']
        )->assertStatus(409);

        $this->assertFalse(
            $this->firestore
                ->collection('refunds')
                ->document($this->refundId($order))
                ->snapshot()
                ->exists()
        );
    }

    public function test_hu08_rejects_manual_payment_from_other_seller(): void
    {
        $order = $this->createOrder(
            null,
            [],
            true
        );

        $this->firestore
            ->collection('payments')
            ->document($order['orderId'])
            ->update([
                [
                    'path' => 'sellerId',
                    'value' => 'other-seller',
                ],
            ]);

        $this->authenticate($this->customerId);

        $this->postJson(
            $this->createUrl($order),
            ['reason' => 'Solicitud de devolucion.']
        )->assertStatus(409);
    }

    public function test_hu08_rejects_manual_payment_with_inconsistent_change(): void
    {
        $order = $this->createOrder(
            null,
            [],
            true
        );

        $this->firestore
            ->collection('payments')
            ->document($order['orderId'])
            ->update([
                [
                    'path' => 'change',
                    'value' => 90000,
                ],
            ]);

        $this->authenticate($this->customerId);

        $this->postJson(
            $this->createUrl($order),
            ['reason' => 'Solicitud de devolucion.']
        )->assertStatus(409);
    }

    public function test_hu08_accepts_consistent_external_terminal_payment(): void
    {
        $order = $this->createOrder(
            null,
            [],
            true
        );

        $externalReference = 'TERMINAL-TEST-12345';

        $reference = 'presential-terminal-' .
            hash(
                'sha256',
                $this->sellerId . ':' . $externalReference
            );

        $referenceId = hash(
            'sha256',
            $reference
        );

        $this->seedDocument(
            'paymentReferences',
            $referenceId,
            [
                'orderId' => $order['orderId'],
                'paymentReference' => $reference,
            ]
        );

        $this->firestore
            ->collection('orders')
            ->document($order['orderId'])
            ->update([
                [
                    'path' => 'paymentReference',
                    'value' => $reference,
                ],
            ]);

        $this->firestore
            ->collection('payments')
            ->document($order['orderId'])
            ->update([
                [
                    'path' => 'method',
                    'value' => 'external_terminal',
                ],
                [
                    'path' => 'externalReference',
                    'value' => $externalReference,
                ],
                [
                    'path' => 'paymentReference',
                    'value' => $reference,
                ],
                [
                    'path' => 'amountReceived',
                    'value' => 55000,
                ],
                [
                    'path' => 'change',
                    'value' => 0,
                ],
            ]);

        $id = $this->createRefund($order);

        $this->authenticate($this->adminId);

        $this->getJson(
            $this->adminUrl($id)
        )
            ->assertOk()
            ->assertJsonPath(
                'payment.method',
                'external_terminal'
            )
            ->assertJsonPath(
                'payment.providerReconciled',
                false
            );
    }

    public function test_hu19_approval_revalidates_manual_payment(): void
    {
        $order = $this->createOrder(
            null,
            [],
            true
        );

        $id = $this->createRefund($order);

        $before = $this->read('refunds', $id);

        $this->firestore
            ->collection('payments')
            ->document($order['orderId'])
            ->update([
                [
                    'path' => 'amount',
                    'value' => 100,
                ],
            ]);

        $this->authenticate($this->adminId);

        $this->patchJson(
            $this->decisionUrl($id),
            [
                'status' => 'approved',
                'reason' => 'Solicitud revisada administrativamente.',
            ]
        )->assertStatus(409);

        $this->assertEquals(
            $before,
            $this->read('refunds', $id)
        );

        $this->assertCount(
            1,
            $this->audits($id)
        );
    }

    public function test_hu19_customer_cannot_use_foreign_cursor(): void
    {
        $own = $this->createOrder();

        $other = $this->createOrder(
            $this->otherCustomerId
        );

        $this->createRefund($own);

        $otherId = $this->createRefund($other);

        $this->authenticate($this->customerId);

        $this->getJson(
            '/api/refunds?limit=1&cursor=' . $otherId
        )->assertStatus(422);
    }

    private function runRefundWorkers(
        array $operations
    ): array {
        $this->assertCount(2, $operations);

        $barrier = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'bluepass-refunds-'
            . bin2hex(random_bytes(12));

        if (!mkdir($barrier, 0700)) {
            throw new \RuntimeException(
                'No fue posible crear la barrera.'
            );
        }

        $processes = [];

        try {
            foreach ($operations as $index => $operation) {
                $process = new \Symfony\Component\Process\Process(
                    [
                        PHP_BINARY,
                        base_path(
                            'tests/Support/RefundConcurrencyWorker.php'
                        ),
                        $operation['operation'],
                        $operation['uid'],
                        $operation['resourceId'],
                        $barrier,
                        (string) ($index + 1),
                    ],
                    base_path(),
                    [
                        'APP_ENV' => 'testing',
                        'FIRESTORE_EMULATOR_HOST' =>
                            '127.0.0.1:8080',
                        'GOOGLE_CLOUD_PROJECT' =>
                            'demo-bluepass-hu04',
                    ]
                );

                $process->setTimeout(60);

                $processes[] = $process;

                $process->start();
            }

            $deadline = microtime(true) + 30;

            while (true) {
                $ready1 = $barrier
                    . DIRECTORY_SEPARATOR
                    . 'ready-1';

                $ready2 = $barrier
                    . DIRECTORY_SEPARATOR
                    . 'ready-2';

                clearstatcache(true, $ready1);
                clearstatcache(true, $ready2);

                if (
                    is_file($ready1) &&
                    is_file($ready2)
                ) {
                    break;
                }

                foreach ($processes as $process) {
                    if (!$process->isRunning()) {
                        throw new \RuntimeException(
                            'Proceso detenido antes de iniciar: '
                            . $process->getErrorOutput()
                        );
                    }
                }

                if (microtime(true) >= $deadline) {
                    throw new \RuntimeException(
                        'Los procesos no estuvieron preparados.'
                    );
                }

                usleep(10000);
            }

            $this->assertNotFalse(
                file_put_contents(
                    $barrier
                        . DIRECTORY_SEPARATOR
                        . 'start',
                    'start'
                )
            );

            $results = [];

            foreach ($processes as $process) {
                $process->wait();

                $this->assertSame(
                    0,
                    $process->getExitCode(),
                    $process->getErrorOutput()
                );

                $result = json_decode(
                    trim($process->getOutput()),
                    true,
                    512,
                    JSON_THROW_ON_ERROR
                );

                $this->assertIsArray($result);

                $this->assertArrayHasKey(
                    'httpStatus',
                    $result
                );

                $results[] = $result;
            }

            return $results;

        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
            }

            foreach (
                glob(
                    $barrier . DIRECTORY_SEPARATOR . '*'
                ) ?: [] as $file
            ) {
                if (is_file($file)) {
                    unlink($file);
                }
            }

            if (is_dir($barrier)) {
                rmdir($barrier);
            }
        }
    }

    public function test_hu08_concurrent_identical_requests_create_only_one_refund(): void
    {
        $order = $this->createOrder();

        $before = $this->commercialSnapshot($order);

        $operations = [
            [
                'operation' => 'create',
                'uid' => $this->customerId,
                'resourceId' => $order['orderId'],
            ],
            [
                'operation' => 'create',
                'uid' => $this->customerId,
                'resourceId' => $order['orderId'],
            ],
        ];

        $results = $this->runRefundWorkers(
            $operations
        );

        $this->assertEqualsCanonicalizing(
            [200, 201],
            array_column(
                $results,
                'httpStatus'
            )
        );

        $id = $this->refundId($order);

        foreach ($results as $result) {
            $this->assertSame(
                $id,
                $result['body']['refund']['id']
            );
        }

        $refund = $this->read('refunds', $id);

        $this->assertSame(
            'requested',
            $refund['status']
        );

        $this->assertFalse(
            $refund['refundConfirmed']
        );

        $this->assertCount(
            1,
            $this->audits($id)
        );

        $this->assertEquals(
            $before,
            $this->commercialSnapshot($order)
        );
    }

    public function test_hu08_concurrent_different_requests_cannot_duplicate_refund(): void
    {
        $order = $this->createOrder();

        $before = $this->commercialSnapshot($order);

        $results = $this->runRefundWorkers([
            [
                'operation' => 'create',
                'uid' => $this->customerId,
                'resourceId' => $order['orderId'],
            ],
            [
                'operation' => 'create_different',
                'uid' => $this->customerId,
                'resourceId' => $order['orderId'],
            ],
        ]);

        $this->assertEqualsCanonicalizing(
            [201, 409],
            array_column(
                $results,
                'httpStatus'
            )
        );

        $id = $this->refundId($order);

        $refund = $this->read('refunds', $id);

        $this->assertContains(
            $refund['reason'],
            [
                'Solicito la devolucion de mi pedido.',
                'Presento un motivo diferente de devolucion.',
            ]
        );

        $this->assertSame(
            'requested',
            $refund['status']
        );

        $this->assertCount(
            1,
            $this->audits($id)
        );

        $this->assertEquals(
            $before,
            $this->commercialSnapshot($order)
        );
    }

    public function test_hu19_concurrent_identical_approvals_change_status_once(): void
    {
        $order = $this->createOrder();

        $id = $this->createRefund($order);

        $before = $this->commercialSnapshot($order);

        $results = $this->runRefundWorkers([
            [
                'operation' => 'approve',
                'uid' => $this->adminId,
                'resourceId' => $id,
            ],
            [
                'operation' => 'approve',
                'uid' => $this->adminId,
                'resourceId' => $id,
            ],
        ]);

        $this->assertEqualsCanonicalizing(
            [200, 200],
            array_column(
                $results,
                'httpStatus'
            )
        );

        $changes = array_map(
            static fn (array $result): bool =>
                $result['body']['changed'],
            $results
        );

        $this->assertEqualsCanonicalizing(
            [true, false],
            $changes
        );

        $refund = $this->read('refunds', $id);

        $this->assertSame(
            'approved',
            $refund['status']
        );

        $this->assertFalse(
            $refund['refundConfirmed']
        );

        $this->assertNull(
            $refund['completedAt']
        );

        $this->assertCount(
            2,
            $this->audits($id)
        );

        $this->assertEquals(
            $before,
            $this->commercialSnapshot($order)
        );
    }

    public function test_hu19_concurrent_opposing_decisions_allow_only_one(): void
    {
        $order = $this->createOrder();

        $id = $this->createRefund($order);

        $secondAdmin = $this->createUser('admin');

        $before = $this->commercialSnapshot($order);

        $results = $this->runRefundWorkers([
            [
                'operation' => 'approve',
                'uid' => $this->adminId,
                'resourceId' => $id,
            ],
            [
                'operation' => 'reject',
                'uid' => $secondAdmin,
                'resourceId' => $id,
            ],
        ]);

        $this->assertEqualsCanonicalizing(
            [200, 409],
            array_column(
                $results,
                'httpStatus'
            )
        );

        $successful = array_values(
            array_filter(
                $results,
                static fn (array $result): bool =>
                    $result['httpStatus'] === 200
            )
        );

        $this->assertCount(1, $successful);

        $winner = $successful[0];

        $refund = $this->read('refunds', $id);

        $this->assertSame(
            $winner['operation'] === 'approve'
                ? 'approved'
                : 'rejected',
            $refund['status']
        );

        $this->assertSame(
            $winner['actorId'],
            $refund['decidedBy']
        );

        $this->assertFalse(
            $refund['refundConfirmed']
        );

        $audits = $this->audits($id);

        $this->assertCount(2, $audits);

        $decisions = array_values(
            array_filter(
                $audits,
                static fn (array $audit): bool =>
                    ($audit['action'] ?? null)
                        === 'updated'
            )
        );

        $this->assertCount(1, $decisions);

        $this->assertSame(
            $refund['status'],
            $decisions[0]['newStatus']
        );

        $this->assertSame(
            $winner['actorId'],
            $decisions[0]['actorId']
        );

        $this->assertEquals(
            $before,
            $this->commercialSnapshot($order)
        );
    }

    public function test_hu08_existing_creation_audit_prevents_inconsistent_request(): void
    {
        $order = $this->createOrder();

        $id = $this->refundId($order);

        $auditId = hash(
            'sha256',
            'refund-created:' . $id
        );

        $this->seedDocument(
            'audit_logs',
            $auditId,
            [
                'resourceId' => $id,
                'resourceType' => 'refunds',
                'action' => 'test_conflict',
            ]
        );

        $before = $this->commercialSnapshot($order);

        $this->authenticate($this->customerId);

        $this->postJson(
            $this->createUrl($order),
            [
                'reason' =>
                    'Solicito la devolucion de mi pedido.',
            ]
        )->assertStatus(409);

        $this->assertFalse(
            $this->firestore
                ->collection('refunds')
                ->document($id)
                ->snapshot()
                ->exists()
        );

        $this->assertCount(
            1,
            $this->audits($id)
        );

        $this->assertEquals(
            $before,
            $this->commercialSnapshot($order)
        );
    }

    public function test_hu19_existing_decision_audit_prevents_inconsistent_approval(): void
    {
        $order = $this->createOrder();

        $id = $this->createRefund($order);

        $auditId = hash(
            'sha256',
            'refund-decision:' . $id
        );

        $this->seedDocument(
            'audit_logs',
            $auditId,
            [
                'resourceId' => $id,
                'resourceType' => 'refunds',
                'action' => 'test_conflict',
            ]
        );

        $beforeRefund = $this->read(
            'refunds',
            $id
        );

        $beforeCommercial =
            $this->commercialSnapshot($order);

        $this->authenticate($this->adminId);

        $this->patchJson(
            $this->decisionUrl($id),
            [
                'status' => 'approved',
                'reason' =>
                    'Solicitud revisada administrativamente.',
            ]
        )->assertStatus(409);

        $this->assertEquals(
            $beforeRefund,
            $this->read('refunds', $id)
        );

        $this->assertCount(
            2,
            $this->audits($id)
        );

        $this->assertEquals(
            $beforeCommercial,
            $this->commercialSnapshot($order)
        );
    }

    /**
     * Ejecutar la transaccion real y provocar un
     * conflicto de escritura antes de confirmarla.
     */
    private function verifyRefundAtomicity(
        array $order,
        bool $decision
    ): void {
        $id = $this->refundId($order);

        if ($decision) {
            $this->createRefund($order);
        }

        $beforeRefund = $decision
            ? $this->read('refunds', $id)
            : null;

        $beforeCommercial =
            $this->commercialSnapshot($order);

        $beforeAudits = $this->audits($id);

        $notificationRefs = [];

        foreach ([
            'refund_requested',
            'refund_approved',
            'refund_rejected',
        ] as $type) {
            $notificationRefs[] = $this->firestore
                ->collection('notifications')
                ->document(hash('sha256', $type . ':' . $id));
        }

        $notificationRefs[] = $this->firestore
            ->collection('admin_notifications')
            ->document($this->adminId)
            ->collection('items')
            ->document(hash('sha256', 'refund_requested:' . $id));

        $beforeNotifications = [];

        foreach ($notificationRefs as $reference) {
            $snapshot = $reference->snapshot();

            $beforeNotifications[] = $snapshot->exists()
                ? $snapshot->data()
                : null;
        }

        $conflictId = $this->prefix
            . '-audit-conflict';

        $this->seedDocument(
            'audit_logs',
            $conflictId,
            [
                'action' => 'test_existing_document',
                'value' => 'original',
            ]
        );

        $conflictRef = $this->firestore
            ->collection('audit_logs')
            ->document($conflictId);

        $beforeConflict = $conflictRef
            ->snapshot()
            ->data();

        $callbackCompleted = false;

        $transactions = Mockery::mock(
            \App\Services\FirestoreTransactionService::class
        );

        $transactions
            ->shouldReceive('run')
            ->once()
            ->andReturnUsing(
                function (
                    FirestoreClient $db,
                    callable $callback
                ) use (
                    $conflictRef,
                    &$callbackCompleted
                ) {
                    return $db->runTransaction(
                        function (
                            \Google\Cloud\Firestore\Transaction
                                $transaction
                        ) use (
                            $callback,
                            $conflictRef,
                            &$callbackCompleted
                        ) {
                            $guard = new \App\Services\FirestoreAtomicTransactionGuard();

                            $guard->protect($transaction);

                            $result = $callback(
                                $transaction
                            );

                            $callbackCompleted = true;

                            // Forzar un fallo real de commit:
                            // el documento ya existe.
                            $transaction->create(
                                $conflictRef,
                                [
                                    'action' =>
                                        'test_conflicting_write',
                                ]
                            );

                            return $result;
                        },
                        [
                            'maxRetries' => 1,
                        ]
                    );
                }
            );

        $service = new \App\Services\RefundService(
            $transactions
        );

        $failure = null;

        try {
            if ($decision) {
                $service->decide(
                    $this->firestore,
                    $this->adminId,
                    $id,
                    'approved',
                    'Solicitud revisada administrativamente.'
                );

            } else {
                $service->create(
                    $this->firestore,
                    $this->customerId,
                    $order['orderId'],
                    'Solicito la devolucion de mi pedido.'
                );
            }

        } catch (\Throwable $exception) {
            $failure = $exception;
        }

        // Confirmar que las validaciones y escrituras
        // preparadas por el servicio si fueron ejecutadas.
        $this->assertTrue($callbackCompleted);

        foreach ($notificationRefs as $index => $reference) {
            $snapshot = $reference->snapshot();

            $this->assertEquals(
                $beforeNotifications[$index],
                $snapshot->exists() ? $snapshot->data() : null,
                'Una transaccion fallida modifico una notificacion.'
            );
        }

        $this->assertNotNull($failure);

        $this->assertInstanceOf(
            \Google\Cloud\Core\Exception\ServiceException::class,
            $failure
        );

        $snapshot = $this->firestore
            ->collection('refunds')
            ->document($id)
            ->snapshot();

        if ($decision) {
            $this->assertTrue(
                $snapshot->exists()
            );

            $this->assertEquals(
                $beforeRefund,
                $snapshot->data()
            );

        } else {
            $this->assertFalse(
                $snapshot->exists()
            );
        }

        $this->assertEquals(
            $beforeAudits,
            $this->audits($id)
        );

        $this->assertEquals(
            $beforeConflict,
            $conflictRef->snapshot()->data()
        );

        $this->assertEquals(
            $beforeCommercial,
            $this->commercialSnapshot($order)
        );
    }

    public function test_hu08_failed_transaction_rolls_back_refund_and_audit(): void
    {
        $order = $this->createOrder();

        $this->verifyRefundAtomicity(
            $order,
            false
        );
    }

    public function test_hu19_failed_transaction_rolls_back_decision_and_audit(): void
    {
        $order = $this->createOrder();

        $this->verifyRefundAtomicity(
            $order,
            true
        );
    }

    public function test_admin_refund_detail_includes_display_names(): void
    {
        $order = $this->createOrder();

        $id = $this->createRefund($order);

        $this->authenticate($this->adminId);

        $this->getJson($this->adminUrl($id))
            ->assertOk()
            ->assertJsonPath(
                'refund.buyerName',
                'Usuario de prueba'
            )
            ->assertJsonPath(
                'refund.eventName',
                'Evento de devoluciones'
            )
            ->assertJsonPath(
                'mode',
                'emulator'
            );
    }

    public function test_admin_prefers_buyer_name_from_order(): void
    {
        $order = $this->createOrder(
            null,
            [
                'buyer' => [
                    'name' => 'Comprador del pedido',
                    'email' => 'private@example.test',
                ],
            ]
        );

        $id = $this->createRefund($order);

        $this->authenticate($this->adminId);

        $this->getJson($this->adminUrl($id))
            ->assertOk()
            ->assertJsonPath(
                'refund.buyerName',
                'Comprador del pedido'
            )
            ->assertJsonMissing([
                'email' => 'private@example.test',
            ]);
    }

    public function test_missing_event_name_returns_null(): void
    {
        $order = $this->createOrder();

        $id = $this->createRefund($order);

        $this->firestore
            ->collection('events')
            ->document($order['eventId'])
            ->delete();

        $this->authenticate($this->adminId);

        $this->getJson($this->adminUrl($id))
            ->assertOk()
            ->assertJsonPath(
                'refund.eventName',
                null
            );
    }

    public function test_customer_does_not_receive_admin_display_names(): void
    {
        $order = $this->createOrder();

        $id = $this->createRefund($order);

        $this->getJson('/api/refunds/' . $id)
            ->assertOk()
            ->assertJsonMissingPath(
                'refund.buyerName'
            )
            ->assertJsonMissingPath(
                'refund.eventName'
            );
    }

    public function test_admin_listing_includes_display_names(): void
    {
        $order = $this->createOrder();

        $id = $this->createRefund($order);

        $this->authenticate($this->adminId);

        $cursor = null;
        $row = null;

        do {
            $url = '/api/admin/refunds?limit=50';

            if ($cursor !== null) {
                $url .= '&cursor=' . $cursor;
            }

            $response = $this->getJson($url)
                ->assertOk();

            foreach ($response->json('refunds') as $refund) {
                if ($refund['id'] === $id) {
                    $row = $refund;

                    break;
                }
            }

            $cursor = $response->json(
                'pagination.nextCursor'
            );

        } while ($row === null && $cursor !== null);

        $this->assertNotNull($row);

        $this->assertSame(
            'Usuario de prueba',
            $row['buyerName']
        );

        $this->assertSame(
            'Evento de devoluciones',
            $row['eventName']
        );
    }

    public function test_emulator_keeps_original_refund_collection(): void
    {
        $this->assertSame(
            'refunds',
            \App\Services\RefundEnvironment::collection(
                $this->firestore
            )
        );

        $this->assertSame(
            'audit_logs',
            \App\Services\RefundEnvironment::auditCollection(
                $this->firestore
            )
        );
    }

    public function test_integration_mode_is_not_enabled_in_testing(): void
    {
        config([
            'bluepass.admin_refund_read_enabled' => true,
            'bluepass.admin_refund_simulation_enabled' => true,
            'bluepass.admin_refund_demo_project' =>
                'demo-bluepass-hu04',
        ]);

        $this->assertFalse(
            \App\Services\RefundEnvironment::isIntegration(
                $this->firestore
            )
        );

        $this->assertSame(
            'emulator',
            \App\Services\RefundEnvironment::mode(
                $this->firestore
            )
        );
    }

    protected function tearDown(): void
    {
        try {
            if ($this->firestore !== null) {
                foreach ($this->orderIds as $orderId) {
                    $id = hash(
                        'sha256',
                        'refund:' . $orderId
                    );

                    foreach (
                        $this->firestore
                            ->collection('audit_logs')
                            ->where('resourceId', '=', $id)
                            ->documents() as $audit
                    ) {
                        if ($audit->exists()) {
                            $audit->reference()->delete();
                        }
                    }

                    $this->firestore
                        ->collection('refunds')
                        ->document($id)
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

    public function test_customer_receives_refund_notifications(): void
    {
        foreach (['approved', 'rejected'] as $status) {
            $order = $this->createOrder();
            $id = $this->createRefund($order);

            $requestedId = hash(
                'sha256',
                'refund_requested:' . $id
            );

            $requested = $this->read(
                'notifications',
                $requestedId
            );

            $this->assertSame(
                $this->customerId,
                $requested['userId']
            );

            $this->assertSame(
                'refund_requested',
                $requested['type']
            );

            $this->assertSame(
                $id,
                $requested['refundId']
            );

            $this->authenticate($this->adminId);

            $payload = [
                'status' => $status,
                'reason' => 'Solicitud revisada administrativamente.',
            ];

            $this->patchJson(
                $this->decisionUrl($id),
                $payload
            )->assertOk();

            $type = 'refund_' . $status;

            $notificationId = hash(
                'sha256',
                $type . ':' . $id
            );

            $notification = $this->read(
                'notifications',
                $notificationId
            );

            $this->assertSame(
                $this->customerId,
                $notification['userId']
            );

            $this->assertSame(
                $type,
                $notification['type']
            );

            $this->assertSame(
                $id,
                $notification['refundId']
            );

            $this->assertSame(
                'unread',
                $notification['status']
            );

            $this->assertNull(
                $notification['readAt']
            );

            $this->assertInstanceOf(
                Timestamp::class,
                $notification['createdAt']
            );

            $this->patchJson(
                $this->decisionUrl($id),
                $payload
            )
                ->assertOk()
                ->assertJsonPath('changed', false);

            $this->assertEquals(
                $notification,
                $this->read(
                    'notifications',
                    $notificationId
                )
            );

            $this->getJson(
                '/api/users/me/notifications'
            )->assertForbidden();

            $this->authenticate($this->otherCustomerId);

            $this->getJson('/api/users/me/notifications')
                ->assertOk()
                ->assertJsonMissing([
                    'id' => $notificationId,
                ]);

            $this->patchJson(
                '/api/users/me/notifications/' .
                $notificationId . '/read'
            )->assertNotFound();

            $this->assertSame(
                'unread',
                $this->read(
                    'notifications',
                    $notificationId
                )['status']
            );

            $this->authenticate($this->customerId);

            $this->getJson(
                '/api/users/me/notifications'
            )
                ->assertOk()
                ->assertJsonFragment([
                    'id' => $notificationId,
                    'type' => $type,
                    'refundId' => $id,
                    'status' => 'unread',
                ]);

            $this->patchJson(
                '/api/users/me/notifications/' .
                $notificationId . '/read'
            )->assertOk();

            $read = $this->read(
                'notifications',
                $notificationId
            );

            $this->assertSame(
                'read',
                $read['status']
            );

            $this->assertInstanceOf(
                Timestamp::class,
                $read['readAt']
            );

            $this->patchJson(
                '/api/users/me/notifications/' .
                $notificationId . '/read'
            )->assertOk();

            $this->assertEquals(
                $read['readAt'],
                $this->read(
                    'notifications',
                    $notificationId
                )['readAt']
            );
        }
    }

    public function test_refund_notifies_only_active_administrators(): void
    {
        $secondAdmin = $this->createUser('admin');

        $inactiveAdmin = $this->createUser(
            'admin',
            'suspended'
        );

        $order = $this->createOrder();

        $id = $this->createRefund($order);

        $notificationId = hash(
            'sha256',
            'refund_requested:' . $id
        );

        foreach ([$this->adminId, $secondAdmin] as $uid) {
            $reference = $this->firestore
                ->collection('admin_notifications')
                ->document($uid)
                ->collection('items')
                ->document($notificationId);

            $this->documents[] = $reference;

            $snapshot = $reference->snapshot();

            $this->assertTrue($snapshot->exists());

            $data = $snapshot->data();

            $this->assertSame($uid, $data['userId']);
            $this->assertSame('refund_requested', $data['type']);
            $this->assertSame('unread', $data['status']);

            $this->assertSame(
                $id,
                $data['references']['refundId']
            );

            $this->authenticate($uid);

            $this->getJson('/api/admin/notifications')
                ->assertOk()
                ->assertJsonFragment([
                    'id' => $notificationId,
                    'type' => 'refund_requested',
                    'status' => 'unread',
                ]);
        }

        foreach ([
            $inactiveAdmin,
            $this->customerId,
            $this->sellerId,
            $this->staffId,
        ] as $uid) {
            $snapshot = $this->firestore
                ->collection('admin_notifications')
                ->document($uid)
                ->collection('items')
                ->document($notificationId)
                ->snapshot();

            $this->assertFalse($snapshot->exists());
        }

        $this->authenticate($this->adminId);

        $this->patchJson(
            '/api/admin/notifications/' .
            $notificationId . '/read'
        )->assertOk();

        $this->authenticate($secondAdmin);

        $this->getJson('/api/admin/notifications')
            ->assertOk()
            ->assertJsonFragment([
                'id' => $notificationId,
                'status' => 'unread',
            ]);

        $this->authenticate($this->customerId);

        $this->getJson('/api/admin/notifications')
            ->assertForbidden();
    }
}