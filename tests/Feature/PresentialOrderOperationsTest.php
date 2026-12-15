<?php

namespace Tests\Feature;

use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\DocumentReference;
use Google\Cloud\Firestore\FirestoreClient;
use Kreait\Firebase\Auth\UserRecord;
use Kreait\Firebase\Contract\Auth;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\UnencryptedToken;
use Mockery;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class PresentialOrderOperationsTest extends TestCase
{
    private FirestoreClient $firestore;

    private DocumentReference $event;
    private DocumentReference $inventory;

    private string $sellerId;
    private string $otherSellerId;
    private string $buyerId;
    private string $otherBuyerId;
    private string $adminId;
    private string $staffId;
    private string $eventId;

    private array $documents = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Utilizar exclusivamente el emulador.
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

        $this->app->instance(
            FirestoreClient::class,
            $this->firestore
        );

        config(['bluepass.service_fee_percent' => '5']);

        $prefix = 'presential-operations-' .
            bin2hex(random_bytes(8));

        $this->sellerId = $prefix . '-seller';
        $this->otherSellerId = $prefix . '-other-seller';
        $this->buyerId = $prefix . '-buyer';
        $this->otherBuyerId = $prefix . '-other-buyer';
        $this->adminId = $prefix . '-admin';
        $this->staffId = $prefix . '-staff';
        $this->eventId = $prefix . '-event';

        $this->createUser($this->sellerId, 'seller');
        $this->createUser($this->otherSellerId, 'seller');
        $this->createUser($this->buyerId, 'customer');
        $this->createUser($this->otherBuyerId, 'customer');
        $this->createUser($this->adminId, 'admin');
        $this->createUser($this->staffId, 'staff');

        $now = new DateTimeImmutable();

        $this->event = $this->firestore
            ->collection('events')
            ->document($this->eventId);

        $this->inventory = $this->event
            ->collection('ticketTypes')
            ->document('general');

        $this->documents[] = $this->event;
        $this->documents[] = $this->inventory;

        $this->event->set([
            'name' => 'Evento de operaciones presenciales',
            'sellerId' => $this->sellerId,
            'status' => 'published',
            'visibility' => 'public',
            'date' => new Timestamp($now->modify('+2 days')),
            'endAt' => new Timestamp($now->modify('+3 days')),
            'createdAt' => new Timestamp($now),
            'updatedAt' => new Timestamp($now),
        ]);

        $this->inventory->set([
            'name' => 'General',
            'status' => 'active',
            'capacity' => 5,
            'sold' => 0,
            'reserved' => 0,
            'price' => 25000,
            'currency' => 'MXN',
            'saleStartAt' => new Timestamp(
                $now->modify('-1 day')
            ),
            'saleEndAt' => new Timestamp(
                $now->modify('+1 day')
            ),
            'updatedAt' => new Timestamp($now),
        ]);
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

    private function authenticate(string $uid): void
    {
        $token = Mockery::mock(UnencryptedToken::class);

        $token->shouldReceive('claims')
            ->andReturn(
                new DataSet(['sub' => $uid,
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
            ->with('presential-test-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(Auth::class, $auth);

        $this->withToken('presential-test-token');
    }

    private function endpoint(): string
    {
        return '/api/seller/events/' .
            $this->eventId .
            '/presential-orders';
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

    private function headers(
        string $key = 'presential-http-key'
    ): array {
        return ['Idempotency-Key' => $key];
    }

    private function registerCleanup(
        string $key,
        ?string $sellerId = null
    ): void {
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
                hash(
                    'sha256',
                    'presential-created:' . $orderId
                )
            );
    }

    private function createHttpOrder(
        string $key = 'presential-http-key',
        int $quantity = 2
    ) {
        $this->registerCleanup($key);

        return $this->postJson(
            $this->endpoint(),
            $this->selection($quantity),
            $this->headers($key)
        );
    }

    private function worker(
        string $mode,
        string $key,
        int $quantity,
        ?string $buyerId = null
    ): Process {
        if ($mode === 'presencial') {
            $this->registerCleanup($key);
        }

        $process = new Process(
            [
                PHP_BINARY,
                base_path(
                    'tests/Support/PresentialOrderConcurrencyWorker.php'
                ),
                $mode,
                $this->eventId,
                $this->sellerId,
                $buyerId ?? $this->buyerId,
                $key,
                (string) $quantity,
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

    private function runTogether(
        Process $first,
        Process $second
    ): array {
        $processes = [$first, $second];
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

    private function assertInventory(
        int $reserved,
        int $sold = 0
    ): void {
        $inventory = $this->inventory
            ->snapshot()
            ->data();

        $this->assertSame(
            $reserved,
            $inventory['reserved']
        );

        $this->assertSame(
            $sold,
            $inventory['sold']
        );

        $this->assertLessThanOrEqual(
            $inventory['capacity'],
            $inventory['reserved'] +
                $inventory['sold']
        );
    }

    public function test_endpoint_requires_authentication(): void
    {
        $this->postJson(
            $this->endpoint(),
            $this->selection(),
            $this->headers()
        )->assertUnauthorized();

        $this->assertInventory(0);
    }

    public function test_endpoint_rejects_customer(): void
    {
        $this->authenticate($this->buyerId);

        $this->postJson(
            $this->endpoint(),
            $this->selection(),
            $this->headers()
        )->assertForbidden();

        $this->assertInventory(0);
    }

    public function test_endpoint_rejects_admin(): void
    {
        $this->authenticate($this->adminId);

        $this->postJson(
            $this->endpoint(),
            $this->selection(),
            $this->headers()
        )->assertForbidden();

        $this->assertInventory(0);
    }

    public function test_endpoint_rejects_staff(): void
    {
        $this->authenticate($this->staffId);

        $this->postJson(
            $this->endpoint(),
            $this->selection(),
            $this->headers()
        )->assertForbidden();

        $this->assertInventory(0);
    }

    public function test_endpoint_rejects_foreign_seller(): void
    {
        $this->authenticate($this->otherSellerId);

        $this->registerCleanup(
            'presential-http-key',
            $this->otherSellerId
        );

        $this->postJson(
            $this->endpoint(),
            $this->selection(),
            $this->headers()
        )->assertNotFound();

        $this->assertInventory(0);
    }

    public function test_endpoint_rejects_suspended_seller(): void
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

        $this->authenticate($this->sellerId);

        $this->createHttpOrder()
            ->assertForbidden();

        $this->assertInventory(0);
    }

    public function test_endpoint_creates_owned_order(): void
    {
        $this->authenticate($this->sellerId);

        $response = $this->createHttpOrder();

        $response
            ->assertCreated()
            ->assertJsonPath('order.channel', 'presencial')
            ->assertJsonPath('order.status', 'pending')
            ->assertJsonPath('order.sellerId', $this->sellerId)
            ->assertJsonPath('order.quantity', 2)
            ->assertJsonPath('order.total', 52500)
            ->assertJsonPath('idempotent', false)
            ->assertJsonMissingPath('order.buyer')
            ->assertJsonMissingPath('order.paymentReference')
            ->assertJsonMissingPath('order.issuedTicketIds');

        $this->assertInventory(2);
    }

    public function test_endpoint_requires_idempotency_key(): void
    {
        $this->authenticate($this->sellerId);

        $this->postJson(
            $this->endpoint(),
            $this->selection()
        )->assertStatus(422);

        $this->assertInventory(0);
    }

    public function test_endpoint_rejects_external_seller_id(): void
    {
        $this->authenticate($this->sellerId);

        $input = $this->selection();
        $input['sellerId'] = $this->otherSellerId;

        $this->postJson(
            $this->endpoint(),
            $input,
            $this->headers()
        )->assertStatus(422);

        $this->assertInventory(0);
    }

    public function test_http_retry_does_not_duplicate_order(): void
    {
        $this->authenticate($this->sellerId);

        $first = $this->createHttpOrder()
            ->assertCreated();

        $second = $this->createHttpOrder()
            ->assertOk()
            ->assertJsonPath('idempotent', true);

        $this->assertSame(
            $first->json('order.id'),
            $second->json('order.id')
        );

        $this->assertInventory(2);
    }

    public function test_concurrent_same_key_creates_one_order(): void
    {
        $key = 'presential-concurrent-same';

        $results = $this->runTogether(
            $this->worker('presencial', $key, 2),
            $this->worker('presencial', $key, 2)
        );

        $codes = [
            $results[0]['result']['code'],
            $results[1]['result']['code'],
        ];

        sort($codes);

        $this->assertSame([200, 201], $codes);

        $this->assertSame(
            $results[0]['result']['order']['id'],
            $results[1]['result']['order']['id']
        );

        $this->assertSame(
            1,
            $this->event
                ->collection('reservations')
                ->documents()
                ->size()
        );

        $this->assertSame(
            1,
            $this->firestore
                ->collection('audit_logs')
                ->where('eventId', '=', $this->eventId)
                ->documents()
                ->size()
        );

        $this->assertInventory(2);
    }

    public function test_concurrent_presential_orders_cannot_oversell(): void
    {
        $results = $this->runTogether(
            $this->worker(
                'presencial',
                'presential-concurrent-first',
                4
            ),
            $this->worker(
                'presencial',
                'presential-concurrent-second',
                4
            )
        );

        $codes = [
            $results[0]['result']['code'],
            $results[1]['result']['code'],
        ];

        sort($codes);

        $this->assertSame([201, 409], $codes);

        $this->assertInventory(4);

        $this->assertSame(
            1,
            $this->event
                ->collection('reservations')
                ->documents()
                ->size()
        );
    }

    public function test_online_and_presential_share_inventory(): void
    {
        $results = $this->runTogether(
            $this->worker(
                'presencial',
                'presential-shared-inventory',
                4
            ),
            $this->worker(
                'online',
                'online-shared-inventory',
                4,
                $this->otherBuyerId
            )
        );

        $codes = [
            $results[0]['result']['code'],
            $results[1]['result']['code'],
        ];

        sort($codes);

        $this->assertSame([201, 409], $codes);

        $this->assertInventory(4);

        $this->assertSame(
            1,
            $this->event
                ->collection('reservations')
                ->documents()
                ->size()
        );
    }

    public function test_expiration_releases_presential_inventory(): void
    {
        $this->authenticate($this->sellerId);

        $response = $this->createHttpOrder()
            ->assertCreated();

        $orderId = $response->json('order.id');
        $reservationId = $response->json('order.reservationId');

        $order = $this->firestore
            ->collection('orders')
            ->document($orderId);

        $reservation = $this->event
            ->collection('reservations')
            ->document($reservationId);

        $expiredAt = new Timestamp(
            new DateTimeImmutable('-1 hour')
        );

        foreach ([$order, $reservation] as $document) {
            $document->update([
                [
                    'path' => 'expiresAt',
                    'value' => $expiredAt,
                ],
            ]);
        }

        $this->artisan('reservations:expire')
            ->assertExitCode(0);

        $this->assertSame(
            'expired',
            $order->snapshot()->data()['status']
        );

        $this->assertSame(
            'expired',
            $reservation->snapshot()->data()['status']
        );

        $this->assertInventory(0);

        // Repetir el proceso no debe liberar inventario adicional.
        $this->artisan('reservations:expire')
            ->assertExitCode(0);

        $this->assertInventory(0);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->firestore)) {
                if (isset($this->event)) {
                    foreach (
                        $this->event
                            ->collection('reservations')
                            ->documents() as $reservation
                    ) {
                        if ($reservation->exists()) {
                            $reservation
                                ->reference()
                                ->delete();
                        }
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