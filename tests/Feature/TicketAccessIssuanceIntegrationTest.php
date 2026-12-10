<?php

namespace Tests\Feature;

use App\Services\TicketAccessService;
use App\Services\TicketIssuanceService;
use App\Services\TicketIdGenerator;
use App\Services\TicketQrToken;
use App\Services\PurchaseNotificationService;
use App\Services\PurchaseEmailOutboxService;
use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\DocumentReference;
use Illuminate\Support\Facades\Crypt;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TicketAccessIssuanceIntegrationTest extends TestCase
{
    private FirestoreClient $firestore;

    private string $prefix;
    private string $staffId;
    private string $sellerId;
    private string $buyerId;
    private string $eventId;
    private string $orderId;
    private string $reservationId;
    private string $paymentReference;

    private DocumentReference $event;
    private DocumentReference $order;
    private DocumentReference $reservation;
    private DocumentReference $payment;

    private array $documents = [];
    private array $inventories = [];
    private array $ticketIds = [];
    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();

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

        // Evitar notificaciones y correos externos.
        $this->app->instance(
            PurchaseNotificationService::class,
            $this->createMock(PurchaseNotificationService::class)
        );

        $this->app->instance(
            PurchaseEmailOutboxService::class,
            $this->createMock(PurchaseEmailOutboxService::class)
        );

        $this->prefix = 'access-issuance-' .
            bin2hex(random_bytes(8));

        $this->staffId = $this->prefix . '-staff';
        $this->sellerId = $this->prefix . '-seller';
        $this->buyerId = $this->prefix . '-buyer';
        $this->eventId = $this->prefix . '-event';
        $this->orderId = $this->prefix . '-order';
        $this->reservationId = $this->prefix . '-reservation';

        $this->paymentReference =
            $this->prefix . '-payment';

        foreach ([
            $this->staffId => 'staff',
            $this->sellerId => 'seller',
            $this->buyerId => 'customer',
        ] as $id => $role) {
            $this->save(
                $this->firestore
                    ->collection('users')
                    ->document($id),
                [
                    'authSubject' => $id,
                    'name' => 'Usuario de prueba',
                    'role' => $role,
                    'status' => 'active',
                ]
            );
        }

        $this->event = $this->firestore
            ->collection('events')
            ->document($this->eventId);

        $this->save($this->event, [
            'name' => 'Evento de prueba de accesos',
            'sellerId' => $this->sellerId,
            'status' => 'published',
            'venue' => 'Auditorio',
            'date' => $this->timestamp('+1 hour'),
            'endAt' => $this->timestamp('+4 hours'),
            'createdAt' => $this->timestamp('-1 day'),
        ]);

        $this->save(
            $this->event
                ->collection('staffAssignments')
                ->document($this->staffId),
            [
                'eventId' => $this->eventId,
                'sellerId' => $this->sellerId,
                'staffId' => $this->staffId,
                'assignedBy' => $this->prefix . '-admin',
                'status' => 'active',
                'createdAt' => $this->timestamp(),
            ]
        );

        $this->order = $this->firestore
            ->collection('orders')
            ->document($this->orderId);

        $this->reservation = $this->event
            ->collection('reservations')
            ->document($this->reservationId);

        $this->payment = $this->firestore
            ->collection('paymentReferences')
            ->document(
                hash('sha256', $this->paymentReference)
            );

        $this->documents[] = $this->payment;
    }

    private function timestamp(
        string $value = 'now'
    ): Timestamp {
        return new Timestamp(
            new DateTimeImmutable($value)
        );
    }

    private function save(
        DocumentReference $document,
        array $data
    ): void {
        $this->documents[] = $document;

        $document->set($data);
    }

    private function update(
        DocumentReference $document,
        array $fields
    ): void {
        $updates = [];

        foreach ($fields as $path => $value) {
            $updates[] = [
                'path' => $path,
                'value' => $value,
            ];
        }

        $document->update($updates);
    }

    private function prepareOrder(
        bool $multiple
    ): void {
        $items = [
            [
                'ticketTypeId' => 'general',
                'quantity' => 2,
                'unitPrice' => 25000,
                'currency' => 'MXN',
                'subtotal' => 50000,
            ],
        ];

        if ($multiple) {
            // Enviar las categorias en un orden distinto.
            array_unshift($items, [
                'ticketTypeId' => 'vip',
                'quantity' => 1,
                'unitPrice' => 50000,
                'currency' => 'MXN',
                'subtotal' => 50000,
            ]);
        }

        $quantity = array_sum(
            array_column($items, 'quantity')
        );

        $subtotal = array_sum(
            array_column($items, 'subtotal')
        );

        foreach ($items as $item) {
            $typeId = $item['ticketTypeId'];

            $document = $this->event
                ->collection('ticketTypes')
                ->document($typeId);

            $this->save($document, [
                'name' => $typeId,
                'status' => 'active',
                'capacity' => 10,
                'sold' => 0,
                'reserved' => $item['quantity'],
                'price' => $item['unitPrice'],
                'currency' => 'MXN',
                'saleStartAt' => $this->timestamp('-1 day'),
                'saleEndAt' => $this->timestamp('+1 hour'),
            ]);

            $this->inventories[$typeId] = $document;
        }

        $reservation = [
            'eventId' => $this->eventId,
            'orderId' => $this->orderId,
            'userId' => $this->buyerId,
            'status' => 'active',
            'quantity' => $quantity,
            'currency' => 'MXN',
            'expiresAt' => $this->timestamp('+10 minutes'),
            'createdAt' => $this->timestamp(),
        ];

        $order = [
            'eventId' => $this->eventId,
            'sellerId' => $this->sellerId,
            'userId' => $this->buyerId,
            'reservationId' => $this->reservationId,
            'status' => 'pending',
            'channel' => 'online',
            'quantity' => $quantity,
            'currency' => 'MXN',
            'subtotal' => $subtotal,
            'fees' => 0,
            'total' => $subtotal,
            'createdAt' => $this->timestamp(),
            'expiresAt' => $this->timestamp('+10 minutes'),
        ];

        if ($multiple) {
            $order['items'] = $items;

            $reservation['items'] = array_map(
                static function (array $item): array {
                    unset($item['subtotal']);

                    return $item;
                },
                $items
            );
        } else {
            $order['ticketTypeId'] = 'general';
            $order['unitPrice'] = 25000;

            $reservation['ticketTypeId'] = 'general';
            $reservation['unitPrice'] = 25000;
        }

        $this->save($this->reservation, $reservation);
        $this->save($this->order, $order);

        $this->ticketIds = app(TicketIdGenerator::class)
            ->generateForOrder(
                $this->orderId,
                $quantity
            );

        foreach ($this->ticketIds as $ticketId) {
            $this->documents[] = $this->firestore
                ->collection('tickets')
                ->document($ticketId);

            $this->documents[] = $this->firestore
                ->collection('audit_logs')
                ->document(
                    hash(
                        'sha256',
                        'ticket-access:' . $ticketId
                    )
                );
        }
    }

    private function issueTickets(
        bool $multiple
    ): void {
        $this->prepareOrder($multiple);

        // Simular la confirmacion mediante el servicio existente.
        $result = app(TicketIssuanceService::class)
            ->issueForVerifiedPayment(
                $this->orderId,
                $this->paymentReference
            );

        $this->assertSame('paid', $result['status']);
        $this->assertFalse($result['alreadyIssued']);

        $this->assertSame(
            $this->ticketIds,
            $result['ticketIds']
        );

        $this->assertSame(
            'confirmed',
            $this->reservation->snapshot()->data()['status']
        );

        foreach ($this->ticketIds as $index => $ticketId) {
            $ticket = $this->ticket($index)
                ->snapshot()
                ->data();

            $token = Crypt::decryptString(
                $ticket['qrTokenEncrypted']
            );

            $this->assertTrue(
                app(TicketQrToken::class)->verify(
                    $token,
                    $ticket['qrTokenHash']
                )
            );

            $this->tokens[] = $token;
        }

        // Simular que el evento ya comenzo.
        $this->update($this->event, [
            'date' => $this->timestamp('-1 hour'),
        ]);
    }

    private function ticket(
        int $index
    ): DocumentReference {
        return $this->firestore
            ->collection('tickets')
            ->document($this->ticketIds[$index]);
    }

    private function service(): TicketAccessService
    {
        return app(TicketAccessService::class);
    }

    private function scan(int $index): array
    {
        return $this->service()->validate(
            $this->firestore,
            $this->staffId,
            $this->eventId,
            $this->tokens[$index]
        );
    }

    private function counts(): array
    {
        $result = $this->service()->counts(
            $this->firestore,
            $this->staffId,
            $this->eventId
        );

        $this->assertSame(200, $result['code']);

        return $result['counts'];
    }

    private function inventorySnapshot(): array
    {
        $result = [];

        foreach ($this->inventories as $typeId => $document) {
            $result[$typeId] = $document->snapshot()->data();
        }

        return $result;
    }

    public static function orderFormats(): array
    {
        return [
            'traditional' => [false, 2],
            'multiple' => [true, 3],
        ];
    }

    #[DataProvider('orderFormats')]
    public function test_issued_tickets_can_be_scanned(
        bool $multiple,
        int $quantity
    ): void {
        $this->issueTickets($multiple);

        $before = $this->inventorySnapshot();

        $counts = $this->counts();

        $this->assertSame($quantity, $counts['sold']);
        $this->assertSame(0, $counts['used']);
        $this->assertSame($quantity, $counts['pending']);

        foreach ($this->tokens as $index => $token) {
            $result = $this->scan($index);

            $this->assertSame(200, $result['code']);
            $this->assertTrue($result['accepted']);

            $this->assertSame(
                'ACCESS_GRANTED',
                $result['reason']
            );

            $this->assertTrue(
                $result['countsAvailable']
            );

            $this->assertSame(
                $quantity,
                $result['counts']['sold']
            );

            $this->assertSame(
                $index + 1,
                $result['counts']['used']
            );

            $this->assertSame(
                $quantity - $index - 1,
                $result['counts']['pending']
            );

            $this->assertSame(
                'used',
                $this->ticket($index)
                    ->snapshot()
                    ->data()['status']
            );
        }

        $this->assertEquals(
            $before,
            $this->inventorySnapshot()
        );

        $this->assertSame(
            'paid',
            $this->order->snapshot()->data()['status']
        );

        $duplicate = $this->scan(0);

        $this->assertSame(409, $duplicate['code']);
        $this->assertFalse($duplicate['accepted']);

        $this->assertSame(
            'ALREADY_USED',
            $duplicate['reason']
        );

        $this->assertSame(
            $quantity,
            $duplicate['counts']['used']
        );
    }

    public function test_multiple_issuance_preserves_category_positions(): void
    {
        $this->issueTickets(true);

        $expected = [
            'general',
            'general',
            'vip',
        ];

        foreach ($expected as $index => $typeId) {
            $this->assertSame(
                $typeId,
                $this->ticket($index)
                    ->snapshot()
                    ->data()['ticketTypeId']
            );

            $result = $this->scan($index);

            $this->assertTrue($result['accepted']);

            $this->assertSame(
                $typeId,
                $result['ticket']['ticketTypeId']
            );
        }
    }

    public function test_counts_exclude_swapped_categories(): void
    {
        $this->issueTickets(true);

        $this->update($this->ticket(0), [
            'ticketTypeId' => 'vip',
        ]);

        $this->update($this->ticket(2), [
            'ticketTypeId' => 'general',
        ]);

        $counts = $this->counts();

        $this->assertSame(1, $counts['sold']);
        $this->assertSame(1, $counts['pending']);
        $this->assertSame(2, $counts['inconsistent']);
        $this->assertFalse($counts['isConsistent']);

        $result = $this->scan(0);

        $this->assertFalse($result['accepted']);

        $this->assertSame(
            'INCONSISTENT_TICKET',
            $result['reason']
        );
    }

    public function test_counts_exclude_unregistered_payment(): void
    {
        $this->issueTickets(false);

        $this->payment->delete();

        $counts = $this->counts();

        $this->assertSame(0, $counts['sold']);
        $this->assertSame(0, $counts['used']);
        $this->assertSame(0, $counts['pending']);
        $this->assertSame(2, $counts['inconsistent']);
        $this->assertFalse($counts['isConsistent']);

        $result = $this->scan(0);

        $this->assertFalse($result['accepted']);
    }

    public function test_counts_exclude_invalid_qr_hash(): void
    {
        $this->issueTickets(false);

        $this->update($this->ticket(0), [
            'qrTokenHash' => 'invalid-hash',
        ]);

        $counts = $this->counts();

        $this->assertSame(1, $counts['sold']);
        $this->assertSame(1, $counts['pending']);
        $this->assertSame(1, $counts['inconsistent']);
        $this->assertFalse($counts['isConsistent']);
    }

    public static function eventWindows(): array
    {
        return [
            'future' => [
                '+1 hour',
                '+4 hours',
                'published',
                'ACCESS_NOT_STARTED',
            ],
            'finished' => [
                '-4 hours',
                '-1 hour',
                'published',
                'ACCESS_EXPIRED',
            ],
            'invalid dates' => [
                '+2 hours',
                '+1 hour',
                'published',
                'EVENT_UNAVAILABLE',
            ],
            'cancelled' => [
                '-1 hour',
                '+1 hour',
                'cancelled',
                'EVENT_UNAVAILABLE',
            ],
            'unpublished' => [
                '-1 hour',
                '+1 hour',
                'unpublished',
                'EVENT_UNAVAILABLE',
            ],
        ];
    }

    #[DataProvider('eventWindows')]
    public function test_issued_ticket_respects_event_window(
        string $start,
        string $end,
        string $status,
        string $reason
    ): void {
        $this->issueTickets(false);

        $before = $this->inventorySnapshot();

        $this->update($this->event, [
            'date' => $this->timestamp($start),
            'endAt' => $this->timestamp($end),
            'status' => $status,
        ]);

        $result = $this->scan(0);

        $this->assertSame(409, $result['code']);
        $this->assertFalse($result['accepted']);
        $this->assertSame($reason, $result['reason']);

        $ticket = $this->ticket(0)
            ->snapshot()
            ->data();

        $this->assertSame('valid', $ticket['status']);
        $this->assertNull($ticket['usedAt']);

        $this->assertEquals(
            $before,
            $this->inventorySnapshot()
        );
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->firestore)) {

                // HU16: limpiar escaneos del evento de prueba.
                if (
                    isset($this->event) &&
                    app()->environment('testing') &&
                    getenv('FIRESTORE_EMULATOR_HOST') ===
                        '127.0.0.1:8080' &&
                    getenv('GOOGLE_CLOUD_PROJECT') ===
                        'demo-bluepass-hu04' &&
                    str_starts_with(
                        $this->firestore
                            ->collection('events')->name(),
                        'projects/demo-bluepass-hu04/databases/'
                    ) &&
                    str_starts_with(
                        $this->event->id(),
                        'access-issuance-'
                    )
                ) {
                    foreach (
                        $this->firestore
                            ->collection('ticket_scans')
                            ->where(
                                'eventId',
                                '=',
                                $this->event->id()
                            )
                            ->documents() as $snapshot
                    ) {
                        $snapshot->reference()->delete();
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