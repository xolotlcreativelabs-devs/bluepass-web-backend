<?php

namespace Tests\Feature;

use App\Services\PresentialOrderService;
use App\Services\TicketIssuanceService;
use App\Services\TicketIdGenerator;
use App\Services\SalesReportService;
use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\DocumentReference;
use RuntimeException;
use Tests\TestCase;

class PresentialTicketIssuanceTest extends TestCase
{
    private FirestoreClient $firestore;

    private DocumentReference $event;

    private string $sellerId;
    private string $buyerId;
    private string $eventId;
    private string $prefix;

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
            $this->fail('Estas pruebas requieren Firestore Emulator.');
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
            'mail.default' => 'array',
        ]);

        $this->prefix = 'presential-issue-' .
            bin2hex(random_bytes(8));

        $this->sellerId = $this->prefix . '-seller';
        $this->buyerId = $this->prefix . '-buyer';
        $this->eventId = $this->prefix . '-event';

        $this->createUser($this->sellerId, 'seller');
        $this->createUser($this->buyerId, 'customer');

        $now = new DateTimeImmutable();

        $this->event = $this->firestore
            ->collection('events')
            ->document($this->eventId);

        $this->documents[] = $this->event;

        $this->event->set([
            'name' => 'Evento de emision presencial',
            'sellerId' => $this->sellerId,
            'status' => 'published',
            'visibility' => 'public',
            'date' => new Timestamp($now->modify('+2 days')),
            'endAt' => new Timestamp($now->modify('+3 days')),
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
        $document = $this->firestore
            ->collection('users')
            ->document($id);

        $this->documents[] = $document;

        $document->set([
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
        $document = $this->event
            ->collection('ticketTypes')
            ->document($id);

        $this->documents[] = $document;

        $now = new DateTimeImmutable();

        $document->set([
            'name' => $id,
            'status' => 'active',
            'capacity' => 10,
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

    private function orderRef(
        string $orderId
    ): DocumentReference {
        return $this->firestore
            ->collection('orders')
            ->document($orderId);
    }

    private function inventoryRef(
        string $typeId
    ): DocumentReference {
        return $this->event
            ->collection('ticketTypes')
            ->document($typeId);
    }

    private function createOrder(
        string $key = 'presential-issue-key'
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

        $this->documents[] = $this->event
            ->collection('reservations')
            ->document($reservationId);

        $this->documents[] = $this->firestore
            ->collection('audit_logs')
            ->document(
                hash(
                    'sha256',
                    'presential-created:' . $orderId
                )
            );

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

        $this->documents[] = $this->firestore
            ->collection('audit_logs')
            ->document(
                hash(
                    'sha256',
                    'presential-issued:' . $orderId
                )
            );

        $ticketIds = app(TicketIdGenerator::class)
            ->generateForOrder($orderId, 3);

        foreach ($ticketIds as $ticketId) {
            $this->documents[] = $this->firestore
                ->collection('tickets')
                ->document($ticketId);
        }

        $result = app(PresentialOrderService::class)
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

        $this->assertSame(201, $result['code']);

        return $result['order'];
    }

    private function reference(
        string $suffix = 'payment'
    ): string {
        return 'test-' . $this->prefix . '-' . $suffix;
    }

    private function paymentRef(
        string $reference
    ): DocumentReference {
        return $this->firestore
            ->collection('paymentReferences')
            ->document(hash('sha256', $reference));
    }

    private function simulateVerifiedPayment(
        string $orderId,
        string $reference
    ): array {
        // Simular exclusivamente la llamada interna posterior
        // a una verificacion de pago.
        // No representa un cobro real.

        if (
            !app()->environment('testing') ||
            getenv('FIRESTORE_EMULATOR_HOST') !== '127.0.0.1:8080' ||
            getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-bluepass-hu04'
        ) {
            throw new RuntimeException(
                'Simulacion fuera del entorno permitido.'
            );
        }

        $this->documents[] = $this->paymentRef($reference);

        return app(TicketIssuanceService::class)
            ->issueForVerifiedPayment(
                $orderId,
                $reference
            );
    }

    private function tickets(
        string $orderId
    ): array {
        $tickets = [];

        $documents = $this->firestore
            ->collection('tickets')
            ->where('orderId', '=', $orderId)
            ->documents();

        foreach ($documents as $document) {
            if ($document->exists()) {
                $tickets[$document->id()] = $document->data();
            }
        }

        return $tickets;
    }

    private function assertInventory(
        string $typeId,
        int $sold,
        int $reserved
    ): void {
        $inventory = $this->inventoryRef($typeId)
            ->snapshot()
            ->data();

        $this->assertSame($sold, $inventory['sold']);
        $this->assertSame($reserved, $inventory['reserved']);

        $this->assertLessThanOrEqual(
            $inventory['capacity'],
            $inventory['sold'] + $inventory['reserved']
        );
    }

    public function test_pending_order_has_no_tickets(): void
    {
        $order = $this->createOrder();

        $this->assertSame('pending', $order['status']);

        $this->assertCount(
            0,
            $this->tickets($order['id'])
        );

        $this->assertInventory('general', 0, 2);
        $this->assertInventory('vip', 0, 1);
    }

    public function test_verified_payment_simulation_issues_tickets(): void
    {
        $order = $this->createOrder();

        $result = $this->simulateVerifiedPayment(
            $order['id'],
            $this->reference()
        );

        $this->assertSame('paid', $result['status']);
        $this->assertFalse($result['alreadyIssued']);
        $this->assertCount(3, $result['ticketIds']);

        $saved = $this->orderRef($order['id'])
            ->snapshot()
            ->data();

        $this->assertSame('paid', $saved['status']);
        $this->assertSame('presencial', $saved['channel']);
        $this->assertSame($this->sellerId, $saved['sellerId']);
        $this->assertSame($this->buyerId, $saved['userId']);
        $this->assertSame(105000, $saved['total']);
    }

    public function test_each_entry_has_independent_qr(): void
    {
        $order = $this->createOrder();

        $this->simulateVerifiedPayment(
            $order['id'],
            $this->reference()
        );

        $tickets = $this->tickets($order['id']);

        $this->assertCount(3, $tickets);

        $hashes = [];
        $positions = [];
        $types = [];

        foreach ($tickets as $ticket) {
            $this->assertSame('valid', $ticket['status']);
            $this->assertSame($order['id'], $ticket['orderId']);
            $this->assertSame($this->eventId, $ticket['eventId']);
            $this->assertSame($this->buyerId, $ticket['userId']);

            $this->assertNotEmpty($ticket['qrTokenHash']);
            $this->assertNotEmpty($ticket['qrTokenEncrypted']);
            $this->assertNull($ticket['usedAt']);

            $hashes[] = $ticket['qrTokenHash'];
            $positions[] = $ticket['position'];
            $types[] = $ticket['ticketTypeId'];
        }

        $this->assertCount(3, array_unique($hashes));

        sort($positions);
        sort($types);

        $this->assertSame([1, 2, 3], $positions);

        $this->assertSame(
            ['general', 'general', 'vip'],
            $types
        );
    }

    public function test_emission_settles_central_inventory(): void
    {
        $order = $this->createOrder();

        $this->assertInventory('general', 0, 2);
        $this->assertInventory('vip', 0, 1);

        $this->simulateVerifiedPayment(
            $order['id'],
            $this->reference()
        );

        $this->assertInventory('general', 2, 0);
        $this->assertInventory('vip', 1, 0);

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

    public function test_repeated_confirmation_does_not_duplicate_entries(): void
    {
        $order = $this->createOrder();
        $reference = $this->reference();

        $first = $this->simulateVerifiedPayment(
            $order['id'],
            $reference
        );

        $second = $this->simulateVerifiedPayment(
            $order['id'],
            $reference
        );

        $this->assertFalse($first['alreadyIssued']);
        $this->assertTrue($second['alreadyIssued']);

        $this->assertSame(
            $first['ticketIds'],
            $second['ticketIds']
        );

        $this->assertCount(
            3,
            $this->tickets($order['id'])
        );

        $this->assertInventory('general', 2, 0);
        $this->assertInventory('vip', 1, 0);
    }

    public function test_payment_reference_cannot_pay_two_orders(): void
    {
        $first = $this->createOrder('presential-first-key');
        $second = $this->createOrder('presential-second-key');

        $reference = $this->reference();

        $this->simulateVerifiedPayment(
            $first['id'],
            $reference
        );

        try {
            $this->simulateVerifiedPayment(
                $second['id'],
                $reference
            );

            $this->fail(
                'La referencia no debe pagar dos pedidos.'
            );
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString(
                'otro pedido',
                $exception->getMessage()
            );
        }

        $this->assertCount(
            3,
            $this->tickets($first['id'])
        );

        $this->assertCount(
            0,
            $this->tickets($second['id'])
        );

        $this->assertSame(
            'pending',
            $this->orderRef($second['id'])
                ->snapshot()
                ->data()['status']
        );

        $this->assertInventory('general', 2, 2);
        $this->assertInventory('vip', 1, 1);
    }

    public function test_expired_order_cannot_issue_tickets(): void
    {
        $order = $this->createOrder();

        $expiration = new Timestamp(
            new DateTimeImmutable('-1 hour')
        );

        $reservation = $this->event
            ->collection('reservations')
            ->document($order['reservationId']);

        foreach ([
            $this->orderRef($order['id']),
            $reservation,
        ] as $document) {
            $document->update([
                [
                    'path' => 'expiresAt',
                    'value' => $expiration,
                ],
            ]);
        }

        $reference = $this->reference();

        try {
            $this->simulateVerifiedPayment(
                $order['id'],
                $reference
            );

            $this->fail(
                'No deben emitirse boletos de reservas vencidas.'
            );
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString(
                'vencio',
                $exception->getMessage()
            );
        }

        $this->assertCount(
            0,
            $this->tickets($order['id'])
        );

        $this->assertFalse(
            $this->paymentRef($reference)
                ->snapshot()
                ->exists()
        );

        $this->assertInventory('general', 0, 2);
        $this->assertInventory('vip', 0, 1);
    }

    public function test_payment_reference_is_registered(): void
    {
        $order = $this->createOrder();
        $reference = $this->reference();

        $this->simulateVerifiedPayment(
            $order['id'],
            $reference
        );

        $payment = $this->paymentRef($reference)
            ->snapshot();

        $this->assertTrue($payment->exists());

        $this->assertSame(
            $order['id'],
            $payment->data()['orderId']
        );

        $this->assertSame(
            $reference,
            $payment->data()['paymentReference']
        );
    }

    public function test_inconsistent_order_amount_prevents_emission(): void
    {
        $order = $this->createOrder();

        $this->orderRef($order['id'])->update([
            [
                'path' => 'total',
                'value' => 1,
            ],
        ]);

        $reference = $this->reference();

        try {
            $this->simulateVerifiedPayment(
                $order['id'],
                $reference
            );

            $this->fail(
                'No debe emitirse un pedido con importes alterados.'
            );
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString(
                'importes',
                $exception->getMessage()
            );
        }

        $this->assertCount(
            0,
            $this->tickets($order['id'])
        );

        $this->assertFalse(
            $this->paymentRef($reference)
                ->snapshot()
                ->exists()
        );

        $this->assertInventory('general', 0, 2);
        $this->assertInventory('vip', 0, 1);
    }

    public function test_purchase_notification_is_not_duplicated(): void
    {
        $order = $this->createOrder();
        $reference = $this->reference();

        $this->simulateVerifiedPayment(
            $order['id'],
            $reference
        );

        $this->simulateVerifiedPayment(
            $order['id'],
            $reference
        );

        $notifications = $this->firestore
            ->collection('notifications')
            ->where('orderId', '=', $order['id'])
            ->documents();

        $this->assertSame(1, $notifications->size());

        foreach ($notifications as $notification) {
            $data = $notification->data();

            $this->assertSame(
                'purchase_confirmed',
                $data['type']
            );

            $this->assertSame(3, $data['ticketCount']);
            $this->assertSame($this->buyerId, $data['userId']);
        }
    }

    public function test_email_outbox_is_not_duplicated(): void
    {
        $order = $this->createOrder();
        $reference = $this->reference();

        $this->simulateVerifiedPayment(
            $order['id'],
            $reference
        );

        $this->simulateVerifiedPayment(
            $order['id'],
            $reference
        );

        $emails = $this->firestore
            ->collection('purchaseEmailOutbox')
            ->where('orderId', '=', $order['id'])
            ->documents();

        $this->assertSame(1, $emails->size());

        foreach ($emails as $email) {
            $this->assertSame(
                'pending',
                $email->data()['status']
            );

            $this->assertSame(
                3,
                $email->data()['ticketCount']
            );
        }
    }

    public function test_report_counts_simulated_presential_payment(): void
    {
        $order = $this->createOrder();

        $this->simulateVerifiedPayment(
            $order['id'],
            $this->reference()
        );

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
            1,
            $report['summary']['confirmedOrders']
        );

        $this->assertSame(
            3,
            $report['summary']['confirmedTicketQuantity']
        );

        $this->assertSame(
            105000,
            $report['summary']['totalAmount']
        );

        $this->assertSame(
            'presencial',
            $report['records'][0]['channel']
        );

        $this->assertSame(
            'confirmed',
            $report['records'][0]['paymentStatus']
        );

        $this->assertFalse(
            $report['paymentVerification']['providerReconciled']
        );
    }


    private function issuanceWorker(
        string $orderId,
        string $reference
    ): \Symfony\Component\Process\Process {
        $this->documents[] = $this->paymentRef($reference);

        $process = new \Symfony\Component\Process\Process(
            [
                PHP_BINARY,
                base_path(
                    'tests/Support/PresentialIssuanceConcurrencyWorker.php'
                ),
                $orderId,
                $reference,
            ],
            base_path(),
            [
                'APP_ENV' => 'testing',
                'FIRESTORE_EMULATOR_HOST' => '127.0.0.1:8080',
                'GOOGLE_CLOUD_PROJECT' => 'demo-bluepass-hu04',
            ]
        );

        $process->setTimeout(60);

        return $process;
    }

    private function runIssuanceTogether(
        string $firstOrder,
        string $firstReference,
        string $secondOrder,
        string $secondReference
    ): array {
        $processes = [
            $this->issuanceWorker(
                $firstOrder,
                $firstReference
            ),
            $this->issuanceWorker(
                $secondOrder,
                $secondReference
            ),
        ];

        $results = [];

        try {
            foreach ($processes as $process) {
                $process->start();
            }

            foreach ($processes as $process) {
                $process->wait();

                $this->assertTrue(
                    $process->isSuccessful(),
                    $process->getErrorOutput() .
                        $process->getOutput()
                );

                $results[] = json_decode(
                    trim($process->getOutput()),
                    true,
                    512,
                    JSON_THROW_ON_ERROR
                );
            }
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
        }

        return $results;
    }

    public function test_concurrent_presential_emission_is_idempotent(): void
    {
        $order = $this->createOrder();

        $reference = $this->reference();

        $results = $this->runIssuanceTogether(
            $order['id'],
            $reference,
            $order['id'],
            $reference
        );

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

        $this->assertSame(
            [false, true],
            $retries
        );

        $this->assertCount(
            3,
            $this->tickets($order['id'])
        );

        $this->assertInventory('general', 2, 0);
        $this->assertInventory('vip', 1, 0);

        $this->assertSame(
            1,
            $this->firestore
                ->collection('notifications')
                ->where('orderId', '=', $order['id'])
                ->documents()
                ->size()
        );

        $this->assertSame(
            1,
            $this->firestore
                ->collection('purchaseEmailOutbox')
                ->where('orderId', '=', $order['id'])
                ->documents()
                ->size()
        );
    }

    public function test_concurrent_orders_cannot_share_presential_payment(): void
    {
        $first = $this->createOrder('presential-first-key');
        $second = $this->createOrder('presential-second-key');

        $reference = $this->reference();

        $results = $this->runIssuanceTogether(
            $first['id'],
            $reference,
            $second['id'],
            $reference
        );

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

        $loserId = $winnerId === $first['id']
            ? $second['id']
            : $first['id'];

        $this->assertCount(
            3,
            $this->tickets($winnerId)
        );

        $this->assertCount(
            0,
            $this->tickets($loserId)
        );

        $this->assertSame(
            'paid',
            $this->orderRef($winnerId)
                ->snapshot()
                ->data()['status']
        );

        $this->assertSame(
            'pending',
            $this->orderRef($loserId)
                ->snapshot()
                ->data()['status']
        );

        $this->assertSame(
            $winnerId,
            $this->paymentRef($reference)
                ->snapshot()
                ->data()['orderId']
        );

        $this->assertInventory('general', 2, 2);
        $this->assertInventory('vip', 1, 1);
    }

    public function test_concurrent_different_references_cannot_duplicate_order(): void
    {
        $order = $this->createOrder();

        $firstReference = $this->reference('first');

        $secondReference = $this->reference('second');

        $results = $this->runIssuanceTogether(
            $order['id'],
            $firstReference,
            $order['id'],
            $secondReference
        );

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

        $this->assertCount(
            3,
            $this->tickets($order['id'])
        );

        $saved = $this->orderRef($order['id'])
            ->snapshot()
            ->data();

        $this->assertSame('paid', $saved['status']);

        $registered = $saved['paymentReference'];

        $this->assertContains(
            $registered,
            [$firstReference, $secondReference]
        );

        $otherReference = $registered === $firstReference
            ? $secondReference
            : $firstReference;

        $this->assertTrue(
            $this->paymentRef($registered)
                ->snapshot()
                ->exists()
        );

        $this->assertFalse(
            $this->paymentRef($otherReference)
                ->snapshot()
                ->exists()
        );

        $this->assertInventory('general', 2, 0);
        $this->assertInventory('vip', 1, 0);
    }


    private function issuanceAuditRef(
        string $orderId
    ): DocumentReference {
        return $this->firestore
            ->collection('audit_logs')
            ->document(
                hash(
                    'sha256',
                    'presential-issued:' . $orderId
                )
            );
    }

    public function test_presential_emission_creates_audit(): void
    {
        $order = $this->createOrder();

        $this->assertFalse(
            $this->issuanceAuditRef($order['id'])
                ->snapshot()
                ->exists()
        );

        $this->simulateVerifiedPayment(
            $order['id'],
            $this->reference()
        );

        $audit = $this->issuanceAuditRef($order['id'])
            ->snapshot();

        $this->assertTrue($audit->exists());

        $data = $audit->data();

        $this->assertSame('issued', $data['action']);
        $this->assertSame('orders', $data['resourceType']);
        $this->assertSame($order['id'], $data['resourceId']);
        $this->assertSame('system', $data['actorId']);
        $this->assertSame('system', $data['actorRole']);
        $this->assertSame($this->sellerId, $data['sellerId']);
        $this->assertSame($this->eventId, $data['eventId']);
        $this->assertSame('presencial', $data['channel']);
        $this->assertSame('pending', $data['previousStatus']);
        $this->assertSame('paid', $data['newStatus']);
        $this->assertSame(3, $data['ticketCount']);

        $this->assertArrayNotHasKey('email', $data);
        $this->assertArrayNotHasKey('buyer', $data);
        $this->assertArrayNotHasKey('qrToken', $data);
        $this->assertArrayNotHasKey('paymentReference', $data);
    }

    public function test_presential_emission_audit_is_idempotent(): void
    {
        $order = $this->createOrder();
        $reference = $this->reference();

        $this->simulateVerifiedPayment(
            $order['id'],
            $reference
        );

        $firstAudit = $this->issuanceAuditRef($order['id'])
            ->snapshot()
            ->data();

        $this->simulateVerifiedPayment(
            $order['id'],
            $reference
        );

        $secondAudit = $this->issuanceAuditRef($order['id'])
            ->snapshot()
            ->data();

        $this->assertEquals($firstAudit, $secondAudit);

        $audits = $this->firestore
            ->collection('audit_logs')
            ->where('resourceId', '=', $order['id'])
            ->documents();

        $this->assertSame(2, $audits->size());

        $actions = [];

        foreach ($audits as $audit) {
            $actions[] = $audit->data()['action'];
        }

        sort($actions);

        $this->assertSame(
            ['created', 'issued'],
            $actions
        );

        $this->assertCount(
            3,
            $this->tickets($order['id'])
        );
    }

    public function test_failed_presential_emission_has_no_audit(): void
    {
        $order = $this->createOrder();

        $this->orderRef($order['id'])->update([
            [
                'path' => 'total',
                'value' => 1,
            ],
        ]);

        try {
            $this->simulateVerifiedPayment(
                $order['id'],
                $this->reference()
            );

            $this->fail(
                'No debe emitirse un pedido inconsistente.'
            );
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString(
                'importes',
                $exception->getMessage()
            );
        }

        $this->assertFalse(
            $this->issuanceAuditRef($order['id'])
                ->snapshot()
                ->exists()
        );

        $this->assertCount(
            0,
            $this->tickets($order['id'])
        );

        $this->assertInventory('general', 0, 2);
        $this->assertInventory('vip', 0, 1);
    }

    public function test_audit_conflict_prevents_partial_emission(): void
    {
        $order = $this->createOrder();
        $reference = $this->reference();

        $this->issuanceAuditRef($order['id'])->create([
            'action' => 'test_conflict',
            'resourceId' => $order['id'],
        ]);

        $exceptionCaught = false;

        try {
            $this->simulateVerifiedPayment(
                $order['id'],
                $reference
            );
        } catch (\Exception $exception) {
            $exceptionCaught = true;
        }

        $this->assertTrue($exceptionCaught);

        $saved = $this->orderRef($order['id'])
            ->snapshot()
            ->data();

        $this->assertSame('pending', $saved['status']);

        $this->assertCount(
            0,
            $this->tickets($order['id'])
        );

        $this->assertFalse(
            $this->paymentRef($reference)
                ->snapshot()
                ->exists()
        );

        $reservation = $this->event
            ->collection('reservations')
            ->document($order['reservationId'])
            ->snapshot()
            ->data();

        $this->assertSame('active', $reservation['status']);

        $this->assertInventory('general', 0, 2);
        $this->assertInventory('vip', 0, 1);

        $this->assertSame(
            0,
            $this->firestore
                ->collection('notifications')
                ->where('orderId', '=', $order['id'])
                ->documents()
                ->size()
        );

        $this->assertSame(
            0,
            $this->firestore
                ->collection('purchaseEmailOutbox')
                ->where('orderId', '=', $order['id'])
                ->documents()
                ->size()
        );
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->firestore)) {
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