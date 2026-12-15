<?php

namespace Tests\Feature;

use App\Services\TicketAccessService;
use App\Services\TicketIdGenerator;
use App\Services\TicketQrToken;
use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\DocumentReference;
use Kreait\Firebase\Auth\UserRecord;
use Kreait\Firebase\Contract\Auth;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\UnencryptedToken;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TicketAccessIntegrationTest extends TestCase
{
    private FirestoreClient $firestore;

    private string $prefix;
    private string $staffId;
    private string $otherStaffId;
    private string $sellerId;
    private string $buyerId;
    private string $adminId;
    private string $eventId;
    private string $orderId;
    private string $paymentReference;

    private DocumentReference $event;
    private DocumentReference $assignment;
    private DocumentReference $inventory;
    private DocumentReference $order;
    private DocumentReference $payment;

    private array $ticketIds = [];
    private array $tokens = [];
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

        $this->prefix = 'ticket-access-' .
            bin2hex(random_bytes(8));

        $this->staffId = $this->prefix . '-staff';
        $this->otherStaffId = $this->prefix . '-other-staff';
        $this->sellerId = $this->prefix . '-seller';
        $this->buyerId = $this->prefix . '-buyer';
        $this->adminId = $this->prefix . '-admin';
        $this->eventId = $this->prefix . '-event';
        $this->orderId = $this->prefix . '-order';

        $this->paymentReference =
            $this->prefix . '-payment';

        $this->createUser($this->staffId, 'staff');
        $this->createUser($this->otherStaffId, 'staff');
        $this->createUser($this->sellerId, 'seller');
        $this->createUser($this->buyerId, 'customer');
        $this->createUser($this->adminId, 'admin');

        $this->event = $this->firestore
            ->collection('events')
            ->document($this->eventId);

        $this->save($this->event, [
            'name' => 'Evento de validacion QR',
            'sellerId' => $this->sellerId,
            'status' => 'published',
            'visibility' => 'public',
            'venue' => 'Auditorio de prueba',
            'timezone' => 'America/Mexico_City',
            'date' => $this->timestamp('-1 hour'),
            'endAt' => $this->timestamp('+3 hours'),
            'createdAt' => $this->timestamp('-7 days'),
            'updatedAt' => $this->timestamp(),
        ]);

        $this->assignment = $this->event
            ->collection('staffAssignments')
            ->document($this->staffId);

        $this->save($this->assignment, [
            'eventId' => $this->eventId,
            'sellerId' => $this->sellerId,
            'staffId' => $this->staffId,
            'assignedBy' => $this->adminId,
            'status' => 'active',
            'createdAt' => $this->timestamp('-1 day'),
            'updatedAt' => $this->timestamp(),
        ]);

        $this->inventory = $this->event
            ->collection('ticketTypes')
            ->document('general');

        $this->save($this->inventory, [
            'name' => 'General',
            'status' => 'active',
            'price' => 25000,
            'currency' => 'MXN',
            'capacity' => 10,
            'sold' => 2,
            'reserved' => 1,
            'saleStartAt' => $this->timestamp('-7 days'),
            'saleEndAt' => $this->timestamp('-1 hour'),
            'updatedAt' => $this->timestamp('-2 hours'),
        ]);

        $this->ticketIds = app(TicketIdGenerator::class)
            ->generateForOrder($this->orderId, 2);

        $this->order = $this->firestore
            ->collection('orders')
            ->document($this->orderId);

        $this->save($this->order, [
            'eventId' => $this->eventId,
            'sellerId' => $this->sellerId,
            'userId' => $this->buyerId,
            'channel' => 'online',
            'status' => 'paid',
            'ticketTypeId' => 'general',
            'quantity' => 2,
            'unitPrice' => 25000,
            'currency' => 'MXN',
            'subtotal' => 50000,
            'fees' => 0,
            'total' => 50000,
            'items' => [
                [
                    'ticketTypeId' => 'general',
                    'quantity' => 2,
                    'unitPrice' => 25000,
                    'currency' => 'MXN',
                ],
            ],
            'paymentReference' => $this->paymentReference,
            'issuedTicketIds' => $this->ticketIds,
            'paidAt' => $this->timestamp('-2 hours'),
            'createdAt' => $this->timestamp('-3 hours'),
            'updatedAt' => $this->timestamp('-2 hours'),
        ]);

        $this->payment = $this->firestore
            ->collection('paymentReferences')
            ->document(
                hash('sha256', $this->paymentReference)
            );

        $this->save($this->payment, [
            'orderId' => $this->orderId,
            'paymentReference' => $this->paymentReference,
            'createdAt' => $this->timestamp('-2 hours'),
        ]);

        // Crear dos entradas autenticas de prueba.
        foreach ($this->ticketIds as $index => $ticketId) {
            $token = app(TicketQrToken::class)->generate();

            $this->tokens[$index] = $token;

            $this->save($this->ticket($index), [
                'orderId' => $this->orderId,
                'eventId' => $this->eventId,
                'ticketTypeId' => 'general',
                'userId' => $this->buyerId,
                'position' => $index + 1,
                'status' => 'valid',
                'qrTokenHash' => app(TicketQrToken::class)
                    ->hash($token),
                'qrTokenEncrypted' =>
                    \Illuminate\Support\Facades\Crypt
                        ::encryptString($token),
                'issuedAt' => $this->timestamp('-2 hours'),
                'usedAt' => null,
                'updatedAt' => $this->timestamp('-2 hours'),
            ]);

            $this->documents[] = $this->audit($index);
        }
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

    private function user(
        string $id
    ): DocumentReference {
        return $this->firestore
            ->collection('users')
            ->document($id);
    }

    private function createUser(
        string $id,
        string $role
    ): void {
        $this->save($this->user($id), [
            'authSubject' => $id,
            'name' => 'Usuario de prueba',
            'email' => $id . '@example.com',
            'role' => $role,
            'status' => 'active',
        ]);
    }

    private function ticket(
        int $index = 0
    ): DocumentReference {
        return $this->firestore
            ->collection('tickets')
            ->document($this->ticketIds[$index]);
    }

    private function audit(
        int $index = 0
    ): DocumentReference {
        return $this->firestore
            ->collection('audit_logs')
            ->document(
                hash(
                    'sha256',
                    'ticket-access:' . $this->ticketIds[$index]
                )
            );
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

    private function authenticate(
        ?string $uid = null,
        bool $disabled = false,
        bool $verified = true
    ): void {
        $uid ??= $this->staffId;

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
            'email' => $uid . '@example.com',
            'emailVerified' => $verified,
            'disabled' => $disabled,
            'createdAt' => '2026-11-12T12:00:00Z',
        ]);

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->with('ticket-access-test-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(Auth::class, $auth);

        $this->withToken('ticket-access-test-token');
    }

    private function scanEndpoint(): string
    {
        return '/api/staff/events/' .
            $this->eventId .
            '/validate-qr';
    }

    private function countsEndpoint(): string
    {
        return '/api/staff/events/' .
            $this->eventId .
            '/access-counts';
    }

    private function scan(?string $token = null)
    {
        return $this->postJson(
            $this->scanEndpoint(),
            [
                'qrValue' => $token ?? $this->tokens[0],
            ]
        );
    }

    private function assertInventoryUnchanged(): void
    {
        $inventory = $this->inventory
            ->snapshot()
            ->data();

        $this->assertSame(10, $inventory['capacity']);
        $this->assertSame(2, $inventory['sold']);
        $this->assertSame(1, $inventory['reserved']);
    }

    private function assertUnused(
        int $index = 0
    ): void {
        $ticket = $this->ticket($index)
            ->snapshot()
            ->data();

        $this->assertSame('valid', $ticket['status']);
        $this->assertNull($ticket['usedAt']);
        $this->assertArrayNotHasKey('usedBy', $ticket);

        $this->assertFalse(
            $this->audit($index)->snapshot()->exists()
        );

        $this->assertInventoryUnchanged();
    }

    public function test_scan_requires_authentication(): void
    {
        $this->scan()->assertUnauthorized();

        $this->assertUnused();
    }

    public static function unauthorizedRoles(): array
    {
        return [
            'customer' => ['buyerId'],
            'seller' => ['sellerId'],
            'admin' => ['adminId'],
        ];
    }

    #[DataProvider('unauthorizedRoles')]
    public function test_only_staff_can_scan(
        string $property
    ): void {
        $this->authenticate($this->{$property});

        $this->scan()->assertForbidden();

        $this->assertUnused();
    }

    public function test_unassigned_staff_cannot_scan(): void
    {
        $this->authenticate($this->otherStaffId);

        $this->scan()
            ->assertForbidden()
            ->assertJsonPath(
                'reason',
                'EVENT_NOT_AUTHORIZED'
            );

        $this->assertUnused();
    }

    public function test_revoked_staff_cannot_scan(): void
    {
        $this->update($this->assignment, [
            'status' => 'inactive',
        ]);

        $this->authenticate();

        $this->scan()
            ->assertForbidden()
            ->assertJsonPath('accepted', false);

        $this->assertUnused();
    }

    public function test_suspended_staff_cannot_scan(): void
    {
        $this->update($this->user($this->staffId), [
            'status' => 'suspended',
        ]);

        $this->authenticate();

        $this->scan()->assertForbidden();

        $this->assertUnused();
    }

    public function test_disabled_firebase_staff_cannot_scan(): void
    {
        $this->authenticate($this->staffId, true);

        $this->scan()->assertForbidden();

        $this->assertUnused();
    }

    public function test_unverified_staff_cannot_scan(): void
    {
        $this->authenticate(
            $this->staffId,
            false,
            false
        );

        $this->scan()->assertForbidden();

        $this->assertUnused();
    }

    public function test_inactive_seller_prevents_access(): void
    {
        $this->update($this->user($this->sellerId), [
            'status' => 'inactive',
        ]);

        $this->authenticate();

        $this->scan()->assertForbidden();

        $this->assertUnused();
    }

    public function test_inconsistent_assignment_is_rejected(): void
    {
        $this->update($this->assignment, [
            'sellerId' => $this->prefix . '-foreign-seller',
        ]);

        $this->authenticate();

        $this->scan()->assertForbidden();

        $this->assertUnused();
    }

    public function test_valid_qr_registers_access(): void
    {
        $this->authenticate();

        $response = $this->scan()
            ->assertOk()
            ->assertJsonPath('accepted', true)
            ->assertJsonPath('reason', 'ACCESS_GRANTED')
            ->assertJsonPath('eventId', $this->eventId)
            ->assertJsonPath(
                'ticket.id',
                $this->ticketIds[0]
            )
            ->assertJsonPath('ticket.status', 'used')
            ->assertJsonPath('countsAvailable', true)
            ->assertJsonPath('counts.sold', 2)
            ->assertJsonPath('counts.used', 1)
            ->assertJsonPath('counts.pending', 1)
            ->assertJsonPath('counts.isConsistent', true)
            ->assertJsonMissingPath('ticket.userId')
            ->assertJsonMissingPath('ticket.qrTokenHash')
            ->assertJsonMissingPath('ticket.qrTokenEncrypted');

        $ticket = $this->ticket()->snapshot()->data();

        $this->assertSame('used', $ticket['status']);

        $this->assertSame(
            $this->staffId,
            $ticket['usedBy']
        );

        $this->assertInstanceOf(
            Timestamp::class,
            $ticket['usedAt']
        );

        $this->assertStringNotContainsString(
            $this->tokens[0],
            $response->getContent()
        );

        $this->assertInventoryUnchanged();
    }

    public function test_used_qr_cannot_authorize_again(): void
    {
        $this->authenticate();

        $this->scan()->assertOk();

        $first = $this->ticket()
            ->snapshot()
            ->data();

        $this->scan()
            ->assertStatus(409)
            ->assertJsonPath('accepted', false)
            ->assertJsonPath('reason', 'ALREADY_USED')
            ->assertJsonPath('counts.used', 1)
            ->assertJsonPath('counts.pending', 1);

        $second = $this->ticket()
            ->snapshot()
            ->data();

        $this->assertEquals(
            $first['usedAt'],
            $second['usedAt']
        );

        $this->assertSame(
            $first['usedBy'],
            $second['usedBy']
        );

        $this->assertInventoryUnchanged();
    }

    public function test_unknown_qr_is_rejected(): void
    {
        $this->authenticate();

        $this->scan(
            app(TicketQrToken::class)->generate()
        )
            ->assertNotFound()
            ->assertJsonPath('accepted', false)
            ->assertJsonPath('reason', 'TICKET_NOT_FOUND');

        $this->assertUnused();
    }

    public static function invalidTokens(): array
    {
        return [
            'empty' => [''],
            'short' => ['abc123'],
            'uppercase' => [str_repeat('A', 64)],
            'non hexadecimal' => [str_repeat('z', 64)],
            'too long' => [str_repeat('a', 65)],
            'spaces' => [' ' . str_repeat('a', 64)],
        ];
    }

    #[DataProvider('invalidTokens')]
    public function test_invalid_qr_format_is_rejected(
        string $token
    ): void {
        $this->authenticate();

        $this->scan($token)
            ->assertStatus(422)
            ->assertJsonPath('accepted', false)
            ->assertJsonPath('reason', 'INVALID_QR');

        $this->assertUnused();
    }

    public function test_request_cannot_override_staff_identity(): void
    {
        $this->authenticate();

        $this->postJson($this->scanEndpoint(), [
            'qrValue' => $this->tokens[0],
            'staffId' => $this->otherStaffId,
        ])
            ->assertStatus(422)
            ->assertJsonPath('reason', 'INVALID_REQUEST');

        $this->assertUnused();
    }

    public function test_qr_cannot_be_submitted_as_array(): void
    {
        $this->authenticate();

        $this->postJson($this->scanEndpoint(), [
            'qrValue' => [$this->tokens[0]],
        ])->assertStatus(422);

        $this->assertUnused();
    }

    public function test_qr_from_another_event_is_rejected(): void
    {
        $this->update($this->ticket(), [
            'eventId' => $this->prefix . '-other-event',
        ]);

        $this->authenticate();

        $this->scan()
            ->assertStatus(409)
            ->assertJsonPath('accepted', false)
            ->assertJsonPath('reason', 'WRONG_EVENT');

        $this->assertUnused();
    }

    public function test_duplicate_qr_hash_is_rejected(): void
    {
        $this->update($this->ticket(1), [
            'qrTokenHash' => app(TicketQrToken::class)
                ->hash($this->tokens[0]),
        ]);

        $this->authenticate();

        $this->scan()
            ->assertNotFound()
            ->assertJsonPath('accepted', false);

        $this->assertUnused(0);
        $this->assertUnused(1);
    }

    public function test_cancelled_ticket_is_rejected(): void
    {
        $this->update($this->ticket(), [
            'status' => 'cancelled',
        ]);

        $this->authenticate();

        $this->scan()
            ->assertStatus(409)
            ->assertJsonPath('reason', 'TICKET_CANCELLED')
            ->assertJsonPath('accepted', false);

        $this->assertSame(
            'cancelled',
            $this->ticket()->snapshot()->data()['status']
        );

        $this->assertFalse(
            $this->audit()->snapshot()->exists()
        );

        $this->assertInventoryUnchanged();
    }

    public function test_unknown_ticket_status_is_rejected(): void
    {
        $this->update($this->ticket(), [
            'status' => 'unknown',
        ]);

        $this->authenticate();

        $this->scan()
            ->assertStatus(409)
            ->assertJsonPath(
                'reason',
                'INVALID_TICKET_STATUS'
            );

        $this->assertFalse(
            $this->audit()->snapshot()->exists()
        );

        $this->assertInventoryUnchanged();
    }

    public function test_future_event_rejects_access(): void
    {
        $this->update($this->event, [
            'date' => $this->timestamp('+1 hour'),
            'endAt' => $this->timestamp('+4 hours'),
        ]);

        $this->authenticate();

        $this->scan()
            ->assertStatus(409)
            ->assertJsonPath(
                'reason',
                'ACCESS_NOT_STARTED'
            );

        $this->assertUnused();
    }

    public function test_finished_event_rejects_access(): void
    {
        $this->update($this->event, [
            'date' => $this->timestamp('-3 hours'),
            'endAt' => $this->timestamp('-1 hour'),
        ]);

        $this->authenticate();

        $this->scan()
            ->assertStatus(409)
            ->assertJsonPath('reason', 'ACCESS_EXPIRED');

        $this->assertUnused();
    }

    public function test_unpublished_event_rejects_access(): void
    {
        $this->update($this->event, [
            'status' => 'unpublished',
        ]);

        $this->authenticate();

        $this->scan()
            ->assertStatus(409)
            ->assertJsonPath(
                'reason',
                'EVENT_UNAVAILABLE'
            );

        $this->assertUnused();
    }

    public function test_unpaid_order_rejects_access(): void
    {
        $this->update($this->order, [
            'status' => 'pending',
        ]);

        $this->authenticate();

        $this->scan()
            ->assertStatus(409)
            ->assertJsonPath(
                'reason',
                'ORDER_NOT_ELIGIBLE'
            );

        $this->assertUnused();
    }

    public function test_missing_payment_reference_rejects_access(): void
    {
        $this->payment->delete();

        $this->authenticate();

        $this->scan()
            ->assertStatus(409)
            ->assertJsonPath(
                'reason',
                'INCONSISTENT_TICKET'
            );

        $this->assertUnused();
    }

    public function test_inconsistent_payment_rejects_access(): void
    {
        $this->update($this->payment, [
            'orderId' => $this->prefix . '-other-order',
        ]);

        $this->authenticate();

        $this->scan()
            ->assertStatus(409)
            ->assertJsonPath(
                'reason',
                'INCONSISTENT_TICKET'
            );

        $this->assertUnused();
    }

    public function test_ticket_not_registered_in_order_is_rejected(): void
    {
        $this->update($this->order, [
            'issuedTicketIds' => [
                $this->ticketIds[1],
                $this->ticketIds[0],
            ],
        ]);

        $this->authenticate();

        $this->scan()
            ->assertStatus(409)
            ->assertJsonPath(
                'reason',
                'INCONSISTENT_TICKET'
            );

        $this->assertUnused();
    }

    public function test_future_issuance_timestamp_is_rejected(): void
    {
        $this->update($this->ticket(), [
            'issuedAt' => $this->timestamp('+1 hour'),
        ]);

        $this->authenticate();

        $this->scan()
            ->assertStatus(409)
            ->assertJsonPath(
                'reason',
                'INCONSISTENT_TICKET'
            );

        $this->assertUnused();
    }

    public function test_access_creates_one_audit(): void
    {
        $this->authenticate();

        $this->scan()->assertOk();

        $snapshot = $this->audit()->snapshot();

        $this->assertTrue($snapshot->exists());

        $audit = $snapshot->data();

        $this->assertSame(
            'access_confirmed',
            $audit['action']
        );

        $this->assertSame(
            $this->staffId,
            $audit['actorId']
        );

        $this->assertSame('staff', $audit['actorRole']);

        $this->assertSame(
            $this->eventId,
            $audit['eventId']
        );

        $this->assertSame(
            $this->ticketIds[0],
            $audit['resourceId']
        );

        $this->assertSame(
            'valid',
            $audit['previousStatus']
        );

        $this->assertSame(
            'used',
            $audit['newStatus']
        );

        $this->assertArrayNotHasKey('qrValue', $audit);
        $this->assertArrayNotHasKey('qrTokenHash', $audit);
        $this->assertArrayNotHasKey('userId', $audit);
        $this->assertArrayNotHasKey('email', $audit);

        $this->scan()->assertStatus(409);

        $this->assertEquals(
            $audit,
            $this->audit()->snapshot()->data()
        );
    }

    public function test_existing_audit_prevents_inconsistent_access(): void
    {
        $this->audit()->set([
            'action' => 'test_conflict',
            'resourceId' => $this->ticketIds[0],
        ]);

        $this->authenticate();

        $this->scan()
            ->assertStatus(409)
            ->assertJsonPath('accepted', false)
            ->assertJsonPath(
                'reason',
                'INCONSISTENT_TICKET'
            );

        $ticket = $this->ticket()
            ->snapshot()
            ->data();

        $this->assertSame('valid', $ticket['status']);
        $this->assertNull($ticket['usedAt']);

        $this->assertInventoryUnchanged();
    }

    public function test_counts_require_authentication(): void
    {
        $this->getJson($this->countsEndpoint())
            ->assertUnauthorized();
    }

    public function test_counts_reject_unassigned_staff(): void
    {
        $this->authenticate($this->otherStaffId);

        $this->getJson($this->countsEndpoint())
            ->assertForbidden()
            ->assertJsonMissingPath('counts');
    }

    public function test_counts_before_and_after_scanning(): void
    {
        $this->authenticate();

        $this->getJson($this->countsEndpoint())
            ->assertOk()
            ->assertJsonPath('counts.sold', 2)
            ->assertJsonPath('counts.used', 0)
            ->assertJsonPath('counts.pending', 2)
            ->assertJsonPath('atomicSnapshot', false);

        $this->scan()
            ->assertOk()
            ->assertJsonPath('counts.used', 1)
            ->assertJsonPath('counts.pending', 1);

        $this->scan($this->tokens[1])
            ->assertOk()
            ->assertJsonPath('counts.sold', 2)
            ->assertJsonPath('counts.used', 2)
            ->assertJsonPath('counts.pending', 0);

        $this->getJson($this->countsEndpoint())
            ->assertOk()
            ->assertJsonPath('counts.sold', 2)
            ->assertJsonPath('counts.used', 2)
            ->assertJsonPath('counts.pending', 0);

        $this->assertInventoryUnchanged();
    }

    public function test_counts_exclude_cancelled_tickets(): void
    {
        $this->update($this->ticket(1), [
            'status' => 'cancelled',
        ]);

        $this->authenticate();

        $this->getJson($this->countsEndpoint())
            ->assertOk()
            ->assertJsonPath('counts.sold', 1)
            ->assertJsonPath('counts.used', 0)
            ->assertJsonPath('counts.pending', 1)
            ->assertJsonPath('counts.cancelled', 1);

        $this->assertInventoryUnchanged();
    }

    public function test_counts_reject_external_event_parameter(): void
    {
        $this->authenticate();

        $this->getJson(
            $this->countsEndpoint() .
                '?eventId=' . $this->prefix . '-other'
        )->assertStatus(422);
    }

    public function test_staff_only_lists_assigned_events(): void
    {
        $otherEventId = $this->prefix . '-other-event';

        $otherEvent = $this->firestore
            ->collection('events')
            ->document($otherEventId);

        $data = $this->event->snapshot()->data();

        $data['name'] = 'Evento ajeno';

        $this->save($otherEvent, $data);

        $this->save(
            $otherEvent->collection('staffAssignments')
                ->document($this->otherStaffId),
            [
                'eventId' => $otherEventId,
                'sellerId' => $this->sellerId,
                'staffId' => $this->otherStaffId,
                'assignedBy' => $this->adminId,
                'status' => 'active',
            ]
        );

        $this->authenticate();

        $this->getJson('/api/staff/events')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath(
                'events.0.id',
                $this->eventId
            )
            ->assertJsonMissing([
                'id' => $otherEventId,
            ]);
    }

    public function test_revoked_assignment_is_not_listed(): void
    {
        $this->update($this->assignment, [
            'status' => 'inactive',
        ]);

        $this->authenticate();

        $this->getJson('/api/staff/events')
            ->assertOk()
            ->assertJsonPath('count', 0)
            ->assertJsonCount(0, 'events');
    }

    public function test_direct_service_rechecks_staff_permissions(): void
    {
        $result = app(TicketAccessService::class)
            ->validate(
                $this->firestore,
                $this->buyerId,
                $this->eventId,
                $this->tokens[0]
            );

        $this->assertSame(403, $result['code']);
        $this->assertFalse($result['accepted']);

        $this->assertUnused();
    }

    public function test_scan_response_disables_cache(): void
    {
        $this->authenticate();

        $response = $this->scan()->assertOk();

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get('Cache-Control')
        );

        $response->assertHeader(
            'X-Content-Type-Options',
            'nosniff'
        );
    }


    private function assignSecondStaff(): void
    {
        $this->save(
            $this->event->collection('staffAssignments')
                ->document($this->otherStaffId),
            [
                'eventId' => $this->eventId,
                'sellerId' => $this->sellerId,
                'staffId' => $this->otherStaffId,
                'assignedBy' => $this->adminId,
                'status' => 'active',
                'createdAt' => $this->timestamp(),
                'updatedAt' => $this->timestamp(),
            ]
        );
    }

    private function runConcurrentScans(
        string $firstToken,
        string $secondToken
    ): array {
        $inputs = [];
        $processes = [];

        $staffIds = [
            $this->staffId,
            $this->otherStaffId,
        ];

        foreach ($staffIds as $index => $staffId) {
            $inputs[$index] =
                new \Symfony\Component\Process\InputStream();

            $process = new \Symfony\Component\Process\Process(
                [
                    PHP_BINARY,
                    base_path(
                        'tests/Support/TicketAccessConcurrencyWorker.php'
                    ),
                    $staffId,
                    $this->eventId,
                ],
                base_path(),
                [
                    'APP_ENV' => 'testing',
                    'FIRESTORE_EMULATOR_HOST' => '127.0.0.1:8080',
                    'GOOGLE_CLOUD_PROJECT' => 'demo-bluepass-hu04',
                ]
            );

            $process->setInput($inputs[$index]);
            $process->setTimeout(60);

            $processes[] = $process;
        }

        try {
            foreach ($processes as $process) {
                $process->start();
            }

            $deadline = microtime(true) + 20;

            do {
                $ready = true;

                foreach ($processes as $process) {
                    if (!str_contains(
                        $process->getOutput(),
                        'READY'
                    )) {
                        $ready = false;

                        if (!$process->isRunning()) {
                            $this->fail(
                                'El trabajador termino antes de iniciar.'
                            );
                        }
                    }
                }

                if (!$ready) {
                    usleep(10000);
                }

            } while (
                !$ready &&
                microtime(true) < $deadline
            );

            $this->assertTrue(
                $ready,
                'Los trabajadores no estuvieron preparados.'
            );

            $tokens = [$firstToken, $secondToken];

            foreach ($inputs as $index => $input) {
                $input->write($tokens[$index] . PHP_EOL);
                $input->close();
            }

            $results = [];

            foreach ($processes as $process) {
                $process->wait();

                $this->assertTrue(
                    $process->isSuccessful(),
                    $process->getErrorOutput()
                );

                $json = preg_replace(
                    '/\AREADY\r?\n/',
                    '',
                    trim($process->getOutput())
                );

                $results[] = json_decode(
                    $json,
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

    public function test_concurrent_scans_accept_same_ticket_once(): void
    {
        $this->assignSecondStaff();

        $before = $this->inventory->snapshot()->data();

        $results = $this->runConcurrentScans(
            $this->tokens[0],
            $this->tokens[0]
        );

        $codes = array_column($results, 'code');
        sort($codes);

        $this->assertSame([200, 409], $codes);

        $reasons = array_column($results, 'reason');
        sort($reasons);

        $this->assertSame(
            ['ACCESS_GRANTED', 'ALREADY_USED'],
            $reasons
        );

        $this->assertCount(
            1,
            array_filter(
                $results,
                fn ($result) => $result['accepted'] === true
            )
        );

        $ticket = $this->ticket()->snapshot()->data();

        $this->assertSame('used', $ticket['status']);

        $this->assertContains(
            $ticket['usedBy'],
            [$this->staffId, $this->otherStaffId]
        );

        $audit = $this->audit()->snapshot()->data();

        $this->assertSame(
            $ticket['usedBy'],
            $audit['actorId']
        );

        $this->assertSame(
            1,
            $this->firestore
                ->collection('audit_logs')
                ->where('resourceId', '=', $this->ticketIds[0])
                ->documents()
                ->size()
        );

        $this->authenticate();

        $this->getJson($this->countsEndpoint())
            ->assertOk()
            ->assertJsonPath('counts.sold', 2)
            ->assertJsonPath('counts.used', 1)
            ->assertJsonPath('counts.pending', 1);

        $this->assertEquals(
            $before,
            $this->inventory->snapshot()->data()
        );

        $this->assertUnused(1);
    }

    public function test_concurrent_different_tickets_are_accepted(): void
    {
        $this->assignSecondStaff();

        $before = $this->inventory->snapshot()->data();

        $results = $this->runConcurrentScans(
            $this->tokens[0],
            $this->tokens[1]
        );

        $this->assertSame(
            [200, 200],
            array_column($results, 'code')
        );

        foreach ($results as $result) {
            $this->assertTrue($result['accepted']);
            $this->assertSame('ACCESS_GRANTED', $result['reason']);
        }

        foreach ([0, 1] as $index) {
            $ticket = $this->ticket($index)->snapshot()->data();

            $this->assertSame('used', $ticket['status']);
            $this->assertInstanceOf(Timestamp::class, $ticket['usedAt']);
            $this->assertTrue($this->audit($index)->snapshot()->exists());
        }

        $this->assertSame(
            $this->staffId,
            $this->ticket(0)->snapshot()->data()['usedBy']
        );

        $this->assertSame(
            $this->otherStaffId,
            $this->ticket(1)->snapshot()->data()['usedBy']
        );

        $this->authenticate();

        $this->getJson($this->countsEndpoint())
            ->assertOk()
            ->assertJsonPath('counts.sold', 2)
            ->assertJsonPath('counts.used', 2)
            ->assertJsonPath('counts.pending', 0);

        $this->assertEquals(
            $before,
            $this->inventory->snapshot()->data()
        );
    }

    public function test_revoked_staff_cannot_scan_during_operations(): void
    {
        $this->assignSecondStaff();

        $this->update(
            $this->event->collection('staffAssignments')
                ->document($this->otherStaffId),
            ['status' => 'inactive']
        );

        $results = $this->runConcurrentScans(
            $this->tokens[0],
            $this->tokens[1]
        );

        $this->assertSame(200, $results[0]['code']);
        $this->assertTrue($results[0]['accepted']);

        $this->assertSame(403, $results[1]['code']);
        $this->assertFalse($results[1]['accepted']);

        $this->assertSame(
            'EVENT_NOT_AUTHORIZED',
            $results[1]['reason']
        );

        $this->assertUnused(1);
    }

    public function test_multiple_category_position_cannot_be_swapped(): void
    {
        $this->save(
            $this->event->collection('ticketTypes')->document('vip'),
            [
                'name' => 'VIP',
                'status' => 'active',
                'capacity' => 10,
                'sold' => 1,
                'reserved' => 0,
                'price' => 50000,
                'currency' => 'MXN',
            ]
        );

        $order = $this->order->snapshot()->data();

        unset($order['ticketTypeId']);

        $order['items'] = [
            [
                'ticketTypeId' => 'general',
                'quantity' => 1,
                'unitPrice' => 25000,
                'currency' => 'MXN',
            ],
            [
                'ticketTypeId' => 'vip',
                'quantity' => 1,
                'unitPrice' => 50000,
                'currency' => 'MXN',
            ],
        ];

        $order['subtotal'] = 75000;
        $order['total'] = 75000;

        $this->order->set($order);

        $this->update($this->ticket(0), [
            'ticketTypeId' => 'vip',
        ]);

        $this->update($this->ticket(1), [
            'ticketTypeId' => 'general',
        ]);

        $this->authenticate();

        foreach ($this->tokens as $token) {
            $this->scan($token)
                ->assertStatus(409)
                ->assertJsonPath('accepted', false)
                ->assertJsonPath('reason', 'INCONSISTENT_TICKET');
        }

        $this->assertUnused(0);
        $this->assertUnused(1);
    }

    public function test_missing_ticket_type_prevents_access(): void
    {
        $this->inventory->delete();

        $this->authenticate();

        $this->scan()
            ->assertStatus(409)
            ->assertJsonPath('reason', 'INCONSISTENT_TICKET')
            ->assertJsonPath('accepted', false);

        $this->assertSame(
            'valid',
            $this->ticket()->snapshot()->data()['status']
        );

        $this->assertFalse(
            $this->audit()->snapshot()->exists()
        );
    }

    public function test_server_failure_does_not_confirm_access(): void
    {
        $this->authenticate();

        $service = Mockery::mock(TicketAccessService::class);

        $service->shouldReceive('validate')
            ->once()
            ->andThrow(
                new \RuntimeException('Internal test failure')
            );

        $this->app->instance(TicketAccessService::class, $service);

        $response = $this->scan()
            ->assertStatus(500)
            ->assertJsonPath('accepted', false)
            ->assertJsonPath('reason', 'SERVER_ERROR');

        $this->assertStringNotContainsString(
            'Internal test failure',
            $response->getContent()
        );

        $this->assertUnused();
    }

    public function test_count_failure_preserves_confirmed_access(): void
    {
        $this->authenticate();

        $reports = Mockery::mock(
            \App\Services\AccessReportService::class
        );

        $reports->shouldReceive('generate')
            ->once()
            ->andThrow(
                new \RuntimeException('Count service unavailable')
            );

        $this->app->instance(
            \App\Services\AccessReportService::class,
            $reports
        );

        $this->scan()
            ->assertOk()
            ->assertJsonPath('accepted', true)
            ->assertJsonPath('reason', 'ACCESS_GRANTED')
            ->assertJsonPath('countsAvailable', false)
            ->assertJsonPath('counts', null);

        $this->assertSame(
            'used',
            $this->ticket()->snapshot()->data()['status']
        );

        $this->assertTrue(
            $this->audit()->snapshot()->exists()
        );

        $this->assertInventoryUnchanged();

        $this->app->forgetInstance(
            \App\Services\AccessReportService::class
        );

        $this->getJson($this->countsEndpoint())
            ->assertOk()
            ->assertJsonPath('counts.sold', 2)
            ->assertJsonPath('counts.used', 1)
            ->assertJsonPath('counts.pending', 1);
    }


    public function test_hu16_accepted_scan_links_audit(): void
    {
        $this->authenticate();
        $this->scan()->assertOk();

        $ticketId = $this->ticketIds[0];

        $scanId = hash(
            'sha256',
            'accepted-scan:' . $ticketId
        );

        $snapshot = $this->firestore
            ->collection('ticket_scans')
            ->document($scanId)
            ->snapshot();

        $this->assertTrue($snapshot->exists());

        $scan = $snapshot->data();

        $this->assertSame('accepted', $scan['result']);
        $this->assertSame($ticketId, $scan['ticketId']);
        $this->assertSame($this->eventId, $scan['eventId']);
        $this->assertSame($this->staffId, $scan['staffId']);
        $this->assertSame($this->staffId, $scan['actorId']);
        $this->assertSame('staff', $scan['actorRole']);
        $this->assertSame(1, $scan['schemaVersion']);

        $this->assertInstanceOf(
            Timestamp::class,
            $scan['scannedAt']
        );

        $audit = $this->audit()->snapshot();

        $this->assertTrue($audit->exists());

        $this->assertSame(
            $audit->id(),
            $scan['auditLogId']
        );

        $this->assertSame(
            $scanId,
            $audit->data()['scanId']
        );

        $this->assertSame(
            'success',
            $audit->data()['result']
        );

        $this->assertStringNotContainsString(
            $this->tokens[0],
            json_encode($scan, JSON_THROW_ON_ERROR)
        );
    }

    public function test_hu16_repeated_scan_preserves_ticket_reference(): void
    {
        $this->authenticate();

        $this->scan()->assertOk();

        $this->scan()
            ->assertStatus(409)
            ->assertJsonPath('reason', 'ALREADY_USED')
            ->assertJsonMissingPath('_auditTicketId')
            ->assertJsonMissingPath('ticket.id');

        $accepted = [];
        $rejected = [];

        foreach (
            $this->firestore
                ->collection('ticket_scans')
                ->where('eventId', '=', $this->eventId)
                ->documents() as $snapshot
        ) {
            $data = $snapshot->data();

            if ($data['result'] === 'accepted') {
                $accepted[] = $data;
            }

            if ($data['result'] === 'used') {
                $rejected[] = $data;
            }
        }

        $this->assertCount(1, $accepted);
        $this->assertCount(1, $rejected);

        $this->assertSame(
            $this->ticketIds[0],
            $rejected[0]['ticketId']
        );

        $this->assertSame(
            'ALREADY_USED',
            $rejected[0]['reason']
        );

        $this->assertInventoryUnchanged();
    }

    public function test_hu16_invalid_scan_does_not_store_credentials(): void
    {
        $this->authenticate();

        $token = 'private-invalid-qr-test';

        $this->scan($token)
            ->assertStatus(422)
            ->assertJsonPath('reason', 'INVALID_QR');

        $scans = [];

        foreach (
            $this->firestore
                ->collection('ticket_scans')
                ->where('eventId', '=', $this->eventId)
                ->documents() as $snapshot
        ) {
            $scans[] = $snapshot->data();
        }

        $this->assertCount(1, $scans);

        $scan = $scans[0];

        $this->assertSame('invalid', $scan['result']);
        $this->assertNull($scan['ticketId']);
        $this->assertSame('INVALID_QR', $scan['reason']);

        foreach ([
            'qrValue',
            'qrTokenHash',
            'qrTokenEncrypted',
            'password',
            'email',
            'cardNumber',
        ] as $field) {
            $this->assertArrayNotHasKey($field, $scan);
        }

        $this->assertStringNotContainsString(
            $token,
            json_encode($scan, JSON_THROW_ON_ERROR)
        );

        $this->assertUnused();
    }

    public function test_hu16_server_error_is_registered_safely(): void
    {
        $this->authenticate();

        $secret = 'private-exception-message-test';

        $service = Mockery::mock(TicketAccessService::class);

        $service->shouldReceive('validate')
            ->once()
            ->andThrow(new \RuntimeException($secret));

        $this->app->instance(
            TicketAccessService::class,
            $service
        );

        $this->scan()->assertStatus(500);

        $errors = [];

        foreach (
            $this->firestore
                ->collection('audit_logs')
                ->where('eventId', '=', $this->eventId)
                ->documents() as $snapshot
        ) {
            $data = $snapshot->data();

            if (($data['result'] ?? null) === 'error') {
                $errors[] = $data;
            }
        }

        $this->assertCount(1, $errors);

        $error = $errors[0];

        $this->assertSame(
            'qr_validation',
            $error['action']
        );

        $this->assertSame(
            $this->staffId,
            $error['actorId']
        );

        $this->assertSame(
            'RuntimeException',
            $error['errorType']
        );

        $this->assertStringNotContainsString(
            $secret,
            json_encode($error, JSON_THROW_ON_ERROR)
        );

        $this->assertUnused();
    }

    public function test_hu16_admin_can_read_activity_over_http(): void
    {
        $this->authenticate();

        $this->scan()->assertOk();

        $this->authenticate($this->adminId);

        $this->getJson(
            '/api/admin/events/' .
            $this->eventId .
            '/activity'
        )
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath(
                'activity.0.source',
                'ticket_scans'
            )
            ->assertJsonPath(
                'activity.0.result',
                'accepted'
            )
            ->assertJsonPath(
                'activity.0.resourceId',
                $this->ticketIds[0]
            );
    }

    public function test_hu16_non_admin_roles_cannot_read_activity(): void
    {
        foreach ([
            $this->buyerId,
            $this->sellerId,
            $this->staffId,
        ] as $uid) {
            $this->authenticate($uid);

            $this->getJson(
                '/api/admin/events/' .
                $this->eventId .
                '/activity'
            )->assertForbidden();
        }
    }

    protected function tearDown(): void
    {
        // HU16: limpiar registros del evento de esta prueba.
        if (
            isset($this->firestore, $this->eventId) &&
            app()->environment('testing') &&
            getenv('FIRESTORE_EMULATOR_HOST') === '127.0.0.1:8080' &&
            str_starts_with(
                $this->firestore->collection('events')->name(),
                'projects/demo-bluepass-hu04/databases/'
            ) &&
            str_starts_with($this->eventId, 'ticket-access-')
        ) {
            foreach (['ticket_scans', 'audit_logs'] as $collection) {
                foreach (
                    $this->firestore
                        ->collection($collection)
                        ->where('eventId', '=', $this->eventId)
                        ->documents() as $snapshot
                ) {
                    $snapshot->reference()->delete();
                }
            }
        }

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