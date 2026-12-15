<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\TicketAccessService;
use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\DocumentReference;
use Google\Cloud\Firestore\FirestoreClient;
use Kreait\Firebase\Auth\UserRecord;
use Kreait\Firebase\Contract\Auth;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\UnencryptedToken;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StaffScanHistoryIntegrationTest extends TestCase
{
    private ?FirestoreClient $firestore = null;

    private array $documents = [];

    private string $prefix;
    private string $staffId;
    private string $otherStaffId;
    private string $sellerId;
    private string $adminId;
    private string $customerId;
    private string $eventId;
    private string $otherEventId;
    private string $ticketId;

    private DocumentReference $assignment;
    private DocumentReference $ticket;
    private DocumentReference $inventory;

    protected function setUp(): void
    {
        parent::setUp();

        // Impedir operaciones contra Firebase real.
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

        $firestore = new FirestoreClient([
            'projectId' => 'demo-bluepass-hu04',
            'transport' => 'rest',
        ]);

        $this->assertSame(
            'projects/demo-bluepass-hu04/databases/(default)/documents/ticket_scans',
            $firestore->collection('ticket_scans')->name()
        );

        $this->firestore = $firestore;

        $this->app->instance(
            FirestoreClient::class,
            $this->firestore
        );

        // Nunca utilizar Firebase Authentication real.
        $this->app->instance(
            Auth::class,
            Mockery::mock(Auth::class)
        );

        $this->prefix = 'hu22-history-' .
            bin2hex(random_bytes(8));

        $this->staffId = $this->prefix . '-staff';

        $this->otherStaffId =
            $this->prefix . '-other-staff';

        $this->sellerId = $this->prefix . '-seller';

        $this->adminId = $this->prefix . '-admin';

        $this->customerId =
            $this->prefix . '-customer';

        $this->eventId = $this->prefix . '-event';

        $this->otherEventId =
            $this->prefix . '-other-event';

        $this->ticketId =
            $this->prefix . '-ticket';

        $this->createUser($this->staffId, 'staff');

        $this->createUser(
            $this->otherStaffId,
            'staff'
        );

        $this->createUser($this->sellerId, 'seller');

        $this->createUser($this->adminId, 'admin');

        $this->createUser(
            $this->customerId,
            'customer'
        );

        $event = $this->firestore
            ->collection('events')
            ->document($this->eventId);

        $this->save($event, [
            'name' => 'Evento de historial HU-22',
            'sellerId' => $this->sellerId,
            'status' => 'published',
            'date' => $this->timestamp('-1 hour'),
            'endAt' => $this->timestamp('+3 hours'),
        ]);

        $otherEvent = $this->firestore
            ->collection('events')
            ->document($this->otherEventId);

        $this->save($otherEvent, [
            'name' => 'Evento no asignado',
            'sellerId' => $this->sellerId,
            'status' => 'published',
        ]);

        $this->assignment = $event
            ->collection('staffAssignments')
            ->document($this->staffId);

        $this->save($this->assignment, [
            'eventId' => $this->eventId,
            'sellerId' => $this->sellerId,
            'staffId' => $this->staffId,
            'assignedBy' => $this->adminId,
            'status' => 'active',
        ]);

        $this->save(
            $otherEvent
                ->collection('staffAssignments')
                ->document($this->otherStaffId),
            [
                'eventId' => $this->otherEventId,
                'sellerId' => $this->sellerId,
                'staffId' => $this->otherStaffId,
                'assignedBy' => $this->adminId,
                'status' => 'active',
            ]
        );

        $this->inventory = $event
            ->collection('ticketTypes')
            ->document('general');

        $this->save($this->inventory, [
            'name' => 'General',
            'capacity' => 100,
            'sold' => 20,
            'reserved' => 5,
            'status' => 'active',
        ]);

        $this->ticket = $this->firestore
            ->collection('tickets')
            ->document($this->ticketId);

        $this->save($this->ticket, [
            'eventId' => $this->eventId,
            'ticketTypeId' => 'general',
            'userId' => $this->customerId,
            'status' => 'valid',
            'usedAt' => null,
            'qrTokenHash' => 'private-test-hash',
            'qrTokenEncrypted' => 'private-test-data',
        ]);
    }

    private function timestamp(
        string $value = 'now'
    ): Timestamp {
        return new Timestamp(
            new DateTimeImmutable($value)
        );
    }

    private function save(
        DocumentReference $reference,
        array $data
    ): void {
        $this->documents[] = $reference;

        $reference->create($data);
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
            'email' => $id . '@example.test',
            'role' => $role,
            'status' => 'active',
        ]);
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
                new DataSet([
                    'sub' => $uid,
                    'auth_time' => time() - 60,
                ], '')
            );

        $user = UserRecord::fromResponseData([
            'localId' => $uid,
            'email' => $uid . '@example.test',
            'emailVerified' => $verified,
            'disabled' => $disabled,
            'createdAt' => '2026-12-01T12:00:00Z',
        ]);

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->with('hu22-history-test-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(Auth::class, $auth);

        $this->withToken('hu22-history-test-token');
    }

    private function endpoint(
        ?string $eventId = null
    ): string {
        return '/api/staff/events/' .
            ($eventId ?? $this->eventId) .
            '/scan-history';
    }

    private function scan(
        string $suffix,
        string $date = '2026-12-14T18:00:00Z',
        array $extra = []
    ): string {
        $id = $this->prefix . '-scan-' . $suffix;

        $reference = $this->firestore
            ->collection('ticket_scans')
            ->document($id);

        $this->save(
            $reference,
            array_replace([
                'eventId' => $this->eventId,
                'staffId' => $this->staffId,
                'actorId' => $this->staffId,
                'actorRole' => 'staff',
                'action' => 'qr_validation',
                'ticketId' => $this->ticketId,
                'result' => 'accepted',
                'reason' => 'ACCESS_GRANTED',
                'scannedAt' => $this->timestamp($date),
                'createdAt' => $this->timestamp($date),
                'schemaVersion' => 1,
            ], $extra)
        );

        return $id;
    }

    private function update(
        DocumentReference $reference,
        array $fields
    ): void {
        $updates = [];

        foreach ($fields as $path => $value) {
            $updates[] = [
                'path' => $path,
                'value' => $value,
            ];
        }

        $reference->update($updates);
    }

    private function snapshotCollection(
        string $collection
    ): array {
        $result = [];

        foreach (
            $this->firestore
                ->collection($collection)
                ->where('eventId', '=', $this->eventId)
                ->documents() as $document
        ) {
            if ($document->exists()) {
                $result[$document->id()] =
                    $document->data();
            }
        }

        ksort($result);

        return $result;
    }

    private function stateSnapshot(): array
    {
        return [
            'ticket' =>
                $this->ticket->snapshot()->data(),

            'inventory' =>
                $this->inventory->snapshot()->data(),

            'assignment' =>
                $this->assignment->snapshot()->data(),

            'scans' =>
                $this->snapshotCollection('ticket_scans'),

            'audits' =>
                $this->snapshotCollection('audit_logs'),
        ];
    }

    public function test_hu22_history_requires_authentication(): void
    {
        $this->getJson($this->endpoint())
            ->assertUnauthorized();
    }

    public static function unauthorizedRoles(): array
    {
        return [
            'customer' => ['customerId'],
            'seller' => ['sellerId'],
            'admin' => ['adminId'],
        ];
    }

    #[DataProvider('unauthorizedRoles')]
    public function test_hu22_only_staff_can_read_history(
        string $property
    ): void {
        $this->scan('accepted');

        $this->authenticate($this->{$property});

        $this->getJson($this->endpoint())
            ->assertForbidden()
            ->assertJsonMissingPath('scans');
    }

    public function test_hu22_active_staff_can_read_assigned_event(): void
    {
        $id = $this->scan('accepted');

        $this->authenticate();

        $this->getJson($this->endpoint())
            ->assertOk()
            ->assertJsonPath(
                'eventId',
                $this->eventId
            )
            ->assertJsonPath('count', 1)
            ->assertJsonPath('scans.0.id', $id)
            ->assertJsonPath(
                'scans.0.ticketId',
                $this->ticketId
            )
            ->assertJsonPath(
                'scans.0.result',
                'accepted'
            )
            ->assertJsonPath(
                'scans.0.reason',
                'ACCESS_GRANTED'
            )
            ->assertJsonPath(
                'scans.0.scannedAt',
                '2026-12-14T18:00:00.000000Z'
            )
            ->assertJsonPath('timezone', 'UTC');
    }

    public function test_hu22_empty_history_returns_success(): void
    {
        $this->authenticate();

        $this->getJson($this->endpoint())
            ->assertOk()
            ->assertJsonPath('count', 0)
            ->assertJsonCount(0, 'scans')
            ->assertJsonPath(
                'pagination.hasNextPage',
                false
            )
            ->assertJsonPath(
                'pagination.nextCursor',
                null
            );
    }

    public function test_hu22_unassigned_staff_cannot_read_history(): void
    {
        $this->scan('accepted');

        $this->authenticate($this->otherStaffId);

        $this->getJson($this->endpoint())
            ->assertForbidden()
            ->assertJsonPath(
                'reason',
                'EVENT_NOT_AUTHORIZED'
            )
            ->assertJsonMissingPath('scans');
    }

    public function test_hu22_staff_cannot_read_foreign_event(): void
    {
        $this->scan('foreign', extra: [
            'eventId' => $this->otherEventId,
            'staffId' => $this->otherStaffId,
        ]);

        $this->authenticate();

        $this->getJson(
            $this->endpoint($this->otherEventId)
        )
            ->assertForbidden()
            ->assertJsonMissingPath('scans');
    }

    public function test_hu22_revoked_assignment_is_rejected(): void
    {
        $this->update($this->assignment, [
            'status' => 'inactive',
        ]);

        $this->authenticate();

        $this->getJson($this->endpoint())
            ->assertForbidden();
    }

    public static function inactiveStatuses(): array
    {
        return [
            'inactive' => ['inactive'],
            'suspended' => ['suspended'],
        ];
    }

    #[DataProvider('inactiveStatuses')]
    public function test_hu22_inactive_staff_is_rejected(
        string $status
    ): void {
        $this->update(
            $this->user($this->staffId),
            ['status' => $status]
        );

        $this->authenticate();

        $this->getJson($this->endpoint())
            ->assertForbidden();
    }

    public function test_hu22_disabled_firebase_account_is_rejected(): void
    {
        $this->authenticate(
            $this->staffId,
            true
        );

        $this->getJson($this->endpoint())
            ->assertForbidden();
    }

    public function test_hu22_unverified_account_is_rejected(): void
    {
        $this->authenticate(
            $this->staffId,
            false,
            false
        );

        $this->getJson($this->endpoint())
            ->assertForbidden();
    }

    public function test_hu22_inactive_seller_is_rejected(): void
    {
        $this->update(
            $this->user($this->sellerId),
            ['status' => 'inactive']
        );

        $this->authenticate();

        $this->getJson($this->endpoint())
            ->assertForbidden();
    }

    public function test_hu22_inconsistent_assignment_is_rejected(): void
    {
        $this->update($this->assignment, [
            'sellerId' => $this->prefix . '-foreign-seller',
        ]);

        $this->authenticate();

        $this->getJson($this->endpoint())
            ->assertForbidden();
    }

    public function test_hu22_nonexistent_event_is_rejected(): void
    {
        $this->authenticate();

        $this->getJson(
            $this->endpoint($this->prefix . '-missing')
        )->assertForbidden();
    }

    public function test_hu22_history_is_isolated_by_event(): void
    {
        $own = $this->scan('own');

        $foreign = $this->scan('foreign', extra: [
            'eventId' => $this->otherEventId,
            'staffId' => $this->otherStaffId,
        ]);

        $this->authenticate();

        $response = $this->getJson(
            $this->endpoint()
        )
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('scans.0.id', $own);

        $response->assertJsonMissing([
            'id' => $foreign,
        ]);
    }

    public function test_hu22_history_contains_event_scans_from_other_staff(): void
    {
        $own = $this->scan('own');

        $other = $this->scan(
            'second-staff',
            extra: [
                'staffId' => $this->otherStaffId,
                'actorId' => $this->otherStaffId,
            ]
        );

        $this->authenticate();

        $response = $this->getJson(
            $this->endpoint()
        )
            ->assertOk()
            ->assertJsonPath('count', 2);

        $this->assertEqualsCanonicalizing(
            [$own, $other],
            array_column(
                $response->json('scans'),
                'id'
            )
        );
    }

    public function test_hu22_sensitive_fields_are_never_exposed(): void
    {
        $this->scan('private', extra: [
            'qrValue' => 'private-qr-value',
            'qrTokenHash' => 'private-hash',
            'qrTokenEncrypted' => 'private-encrypted',
            'userId' => $this->customerId,
            'email' => 'private@example.test',
            'buyerName' => 'Comprador privado',
            'orderId' => 'private-order-id',
            'paymentReference' => 'private-payment',
            'auditLogId' => 'private-audit',
        ]);

        $this->authenticate();

        $response = $this->getJson(
            $this->endpoint()
        )->assertOk();

        $this->assertEqualsCanonicalizing(
            [
                'id',
                'ticketId',
                'scannedAt',
                'result',
                'reason',
            ],
            array_keys($response->json('scans.0'))
        );

        foreach ([
            'private-qr-value',
            'private-hash',
            'private-encrypted',
            'private@example.test',
            'Comprador privado',
            'private-order-id',
            'private-payment',
            'private-audit',
            $this->customerId,
        ] as $secret) {
            $this->assertStringNotContainsString(
                $secret,
                $response->getContent()
            );
        }
    }

    public function test_hu22_all_supported_scan_results_are_returned(): void
    {
        $results = [
            'accepted' => 'ACCESS_GRANTED',
            'used' => 'ALREADY_USED',
            'cancelled' => 'TICKET_CANCELLED',
            'invalid' => 'INVALID_QR',
            'wrong_event' => 'WRONG_EVENT',
        ];

        foreach ($results as $result => $reason) {
            $this->scan($result, extra: [
                'result' => $result,
                'reason' => $reason,
            ]);
        }

        $this->authenticate();

        $response = $this->getJson(
            $this->endpoint()
        )
            ->assertOk()
            ->assertJsonPath('count', 5);

        $this->assertEqualsCanonicalizing(
            array_keys($results),
            array_column(
                $response->json('scans'),
                'result'
            )
        );
    }

    public function test_hu22_wrong_event_does_not_expose_ticket_reference(): void
    {
        $this->scan('wrong', extra: [
            'result' => 'wrong_event',
            'reason' => 'WRONG_EVENT',
            'ticketId' => 'foreign-ticket-reference',
        ]);

        $this->authenticate();

        $this->getJson($this->endpoint())
            ->assertOk()
            ->assertJsonPath(
                'scans.0.ticketId',
                null
            )
            ->assertJsonPath(
                'scans.0.result',
                'wrong_event'
            );
    }

    public function test_hu22_unknown_ticket_can_have_null_reference(): void
    {
        $this->scan('invalid', extra: [
            'ticketId' => null,
            'result' => 'invalid',
            'reason' => 'TICKET_NOT_FOUND',
        ]);

        $this->authenticate();

        $this->getJson($this->endpoint())
            ->assertOk()
            ->assertJsonPath(
                'scans.0.ticketId',
                null
            )
            ->assertJsonPath(
                'scans.0.result',
                'invalid'
            );
    }

    public function test_hu22_records_are_ordered_by_recent_date(): void
    {
        $old = $this->scan(
            'old',
            '2026-12-14T15:00:00Z'
        );

        $recent = $this->scan(
            'recent',
            '2026-12-14T19:00:00Z'
        );

        $middle = $this->scan(
            'middle',
            '2026-12-14T17:00:00Z'
        );

        $this->authenticate();

        $response = $this->getJson(
            $this->endpoint()
        )->assertOk();

        $this->assertSame(
            [$recent, $middle, $old],
            array_column(
                $response->json('scans'),
                'id'
            )
        );
    }

    public function test_hu22_equal_timestamps_have_stable_order(): void
    {
        $third = $this->scan('c');

        $first = $this->scan('a');

        $second = $this->scan('b');

        $this->authenticate();

        $response = $this->getJson(
            $this->endpoint()
        )->assertOk();

        $this->assertSame(
            [$first, $second, $third],
            array_column(
                $response->json('scans'),
                'id'
            )
        );
    }

    public function test_hu22_cursor_pagination_does_not_duplicate_records(): void
    {
        $ids = [];

        foreach (['a', 'b', 'c', 'd', 'e'] as $suffix) {
            $ids[] = $this->scan($suffix);
        }

        $this->authenticate();

        $first = $this->getJson(
            $this->endpoint() . '?limit=2'
        )
            ->assertOk()
            ->assertJsonPath('count', 2)
            ->assertJsonPath(
                'pagination.hasNextPage',
                true
            );

        $cursor = $first->json(
            'pagination.nextCursor'
        );

        $second = $this->getJson(
            $this->endpoint() .
                '?limit=2&cursor=' . $cursor
        )
            ->assertOk()
            ->assertJsonPath('count', 2)
            ->assertJsonPath(
                'pagination.hasNextPage',
                true
            );

        $third = $this->getJson(
            $this->endpoint() .
                '?limit=2&cursor=' .
                $second->json('pagination.nextCursor')
        )
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath(
                'pagination.hasNextPage',
                false
            )
            ->assertJsonPath(
                'pagination.nextCursor',
                null
            );

        $received = array_merge(
            array_column($first->json('scans'), 'id'),
            array_column($second->json('scans'), 'id'),
            array_column($third->json('scans'), 'id')
        );

        $this->assertSame($ids, $received);

        $this->assertCount(
            5,
            array_unique($received)
        );
    }

    public function test_hu22_newer_scan_does_not_shift_next_page(): void
    {
        $firstId = $this->scan(
            'first',
            '2026-12-14T18:00:00Z'
        );

        $secondId = $this->scan(
            'second',
            '2026-12-14T17:00:00Z'
        );

        $this->authenticate();

        $first = $this->getJson(
            $this->endpoint() . '?limit=1'
        )
            ->assertOk()
            ->assertJsonPath(
                'scans.0.id',
                $firstId
            );

        $this->scan(
            'newer',
            '2026-12-14T19:00:00Z'
        );

        $this->getJson(
            $this->endpoint() .
                '?limit=1&cursor=' .
                $first->json('pagination.nextCursor')
        )
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath(
                'scans.0.id',
                $secondId
            )
            ->assertJsonPath(
                'pagination.hasNextPage',
                false
            );
    }

    public function test_hu22_cursor_from_other_event_is_rejected(): void
    {
        $this->scan('a');
        $this->scan('b');

        $this->authenticate();

        $first = $this->getJson(
            $this->endpoint() . '?limit=1'
        )->assertOk();

        $cursor = $first->json(
            'pagination.nextCursor'
        );

        $this->authenticate($this->otherStaffId);

        $this->getJson(
            $this->endpoint($this->otherEventId) .
                '?cursor=' . $cursor
        )->assertStatus(422);
    }

    public static function invalidQueries(): array
    {
        return [
            'zero limit' => ['limit=0'],
            'negative limit' => ['limit=-1'],
            'large limit' => ['limit=101'],
            'decimal limit' => ['limit=1.5'],
            'invalid limit' => ['limit=abc'],
            'array limit' => ['limit[]=2'],
            'invalid cursor' => ['cursor=invalid'],
            'empty cursor' => ['cursor='],
            'array cursor' => ['cursor[]=abc'],
            'foreign event' => ['eventId=foreign'],
            'foreign staff' => ['staffId=foreign'],
            'unsupported page' => ['page=1'],
        ];
    }

    #[DataProvider('invalidQueries')]
    public function test_hu22_invalid_query_is_rejected(
        string $query
    ): void {
        $this->authenticate();

        $this->getJson(
            $this->endpoint() . '?' . $query
        )->assertStatus(422);
    }

    public function test_hu22_malformed_records_are_omitted(): void
    {
        $valid = $this->scan('valid');

        $this->scan('invalid-date', extra: [
            'scannedAt' => 'invalid',
        ]);

        $this->scan('invalid-result', extra: [
            'result' => 'unknown-result',
        ]);

        $this->scan('invalid-staff', extra: [
            'staffId' => null,
        ]);

        $this->authenticate();

        $this->getJson($this->endpoint())
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('scans.0.id', $valid);
    }

    public function test_hu22_unknown_reason_is_not_exposed(): void
    {
        $this->scan('unknown-reason', extra: [
            'reason' => 'private-unknown-value',
        ]);

        $this->authenticate();

        $this->getJson($this->endpoint())
            ->assertOk()
            ->assertJsonPath('scans.0.reason', null);
    }

    public function test_hu22_history_is_read_only(): void
    {
        $this->scan('accepted');

        $this->scan('used', extra: [
            'result' => 'used',
            'reason' => 'ALREADY_USED',
        ]);

        $before = $this->stateSnapshot();

        $this->authenticate();

        for ($i = 0; $i < 3; $i++) {
            $this->getJson($this->endpoint())
                ->assertOk()
                ->assertJsonPath('count', 2);
        }

        $this->assertEquals(
            $before,
            $this->stateSnapshot()
        );
    }

    public function test_hu22_history_does_not_duplicate_audit_records(): void
    {
        $auditId = $this->prefix . '-audit';

        $this->save(
            $this->firestore
                ->collection('audit_logs')
                ->document($auditId),
            [
                'eventId' => $this->eventId,
                'resourceType' => 'tickets',
                'resourceId' => $this->ticketId,
                'action' => 'access_confirmed',
                'result' => 'success',
            ]
        );

        $id = $this->scan('accepted', extra: [
            'auditLogId' => $auditId,
        ]);

        $before = $this->stateSnapshot();

        $this->authenticate();

        $this->getJson($this->endpoint())
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('scans.0.id', $id);

        $this->assertEquals(
            $before,
            $this->stateSnapshot()
        );
    }

    public function test_hu22_permission_revoked_between_pages_is_rejected(): void
    {
        $this->scan('a');
        $this->scan('b');

        $this->authenticate();

        $first = $this->getJson(
            $this->endpoint() . '?limit=1'
        )->assertOk();

        $this->update($this->assignment, [
            'status' => 'inactive',
        ]);

        $this->getJson(
            $this->endpoint() .
                '?cursor=' .
                $first->json('pagination.nextCursor')
        )->assertForbidden();
    }

    public function test_hu22_direct_service_rechecks_permissions(): void
    {
        $result = app(TicketAccessService::class)
            ->scanHistory(
                $this->firestore,
                $this->customerId,
                $this->eventId
            );

        $this->assertSame(403, $result['code']);

        $this->assertArrayNotHasKey(
            'scans',
            $result
        );
    }

    public function test_hu22_history_response_disables_cache(): void
    {
        $this->authenticate();

        $response = $this->getJson(
            $this->endpoint()
        )->assertOk();

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get('Cache-Control')
        );

        $response->assertHeader(
            'X-Content-Type-Options',
            'nosniff'
        );
    }

    public function test_hu22_history_remains_available_after_event_ends(): void
    {
        $event = $this->firestore
            ->collection('events')
            ->document($this->eventId);

        $this->update($event, [
            'date' => $this->timestamp('-2 days'),
            'endAt' => $this->timestamp('-1 day'),
        ]);

        $this->scan('historical');

        $this->authenticate();

        $this->getJson($this->endpoint())
            ->assertOk()
            ->assertJsonPath('count', 1);
    }

    protected function tearDown(): void
    {
        try {
            if (
                $this->firestore !== null &&
                app()->environment('testing') &&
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