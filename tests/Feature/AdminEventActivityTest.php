<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\AdminEventActivityController;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\Request;
use DateTimeImmutable;
use Tests\TestCase;

class AdminEventActivityTest extends TestCase
{
    private FirestoreClient $db;

    private string $prefix;

    private string $adminId;

    private string $eventId;

    private string $otherEventId;

    private array $documents = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (
            !app()->environment('testing') ||
            getenv('FIRESTORE_EMULATOR_HOST') !==
                '127.0.0.1:8080'
        ) {
            $this->fail(
                'Estas pruebas requieren Firestore Emulator.'
            );
        }

        $this->db = app(FirestoreClient::class);

        $expected = 'projects/demo-bluepass-hu04/databases/';

        $this->assertStringStartsWith(
            $expected,
            $this->db->collection('events')->name()
        );

        $this->prefix = 'hu16-' . bin2hex(random_bytes(8));

        $this->adminId = $this->prefix . '-admin';
        $this->eventId = $this->prefix . '-event';
        $this->otherEventId = $this->prefix . '-other';

        $this->seedDocument(
            'users',
            $this->adminId,
            [
                'authSubject' => $this->adminId,
                'role' => 'admin',
                'status' => 'active',
            ]
        );

        $this->seedDocument(
            'events',
            $this->eventId,
            ['name' => 'Evento de prueba']
        );

        $this->seedDocument(
            'events',
            $this->otherEventId,
            ['name' => 'Otro evento de prueba']
        );
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->documents) as $ref) {
            $ref->delete();
        }

        parent::tearDown();
    }

    public function test_admin_can_read_event_activity(): void
    {
        $this->audit('created');

        $response = $this->activity();

        $this->assertSame(200, $response->getStatusCode());

        $data = $response->getData(true);

        $this->assertSame(
            $this->eventId,
            $data['eventId']
        );

        $this->assertSame(
            1,
            $data['pagination']['total']
        );

        $this->assertSame(
            'created',
            $data['activity'][0]['action']
        );
    }

    public function test_activity_is_isolated_by_event(): void
    {
        $this->audit('created');

        $this->audit(
            'updated',
            ['eventId' => $this->otherEventId]
        );

        $data = $this->activity()->getData(true);

        $this->assertSame(
            1,
            $data['pagination']['total']
        );
    }

    public function test_historical_event_audit_is_included(): void
    {
        $this->seedDocument(
            'audit_logs',
            $this->prefix . '-legacy',
            [
                'action' => 'updated',
                'resourceType' => 'events',
                'resourceId' => $this->eventId,
                'actorId' => $this->adminId,
                'actorRole' => 'admin',
                'createdAt' => $this->timestamp(),
            ]
        );

        $data = $this->activity()->getData(true);

        $this->assertSame(
            1,
            $data['pagination']['total']
        );

        $this->assertSame(
            'unknown',
            $data['activity'][0]['result']
        );
    }

    public function test_historical_review_audit_is_included(): void
    {
        $this->seedDocument(
            'audit_logs',
            $this->prefix . '-review',
            [
                'action' => 'hidden',
                'resourceType' => 'reviews',
                'resourceId' => $this->eventId . ':buyer',
                'actorId' => $this->adminId,
                'actorRole' => 'admin',
                'createdAt' => $this->timestamp(),
            ]
        );

        $data = $this->activity()->getData(true);

        $this->assertSame(
            1,
            $data['pagination']['total']
        );

        $this->assertSame(
            'hidden',
            $data['activity'][0]['action']
        );
    }

    public function test_sensitive_fields_are_not_exposed(): void
    {
        $this->audit('updated', [
            'email' => 'private@example.test',
            'password' => 'secret-test-password',
            'qrValue' => 'secret-test-qr',
            'cardNumber' => 'secret-test-card',
            'exceptionMessage' => 'secret-test-error',
        ]);

        $response = $this->activity();

        $this->assertSame(200, $response->getStatusCode());

        $body = $response->getContent();

        foreach ([
            'private@example.test',
            'secret-test-password',
            'secret-test-qr',
            'secret-test-card',
            'secret-test-error',
        ] as $secret) {
            $this->assertStringNotContainsString(
                $secret,
                $body
            );
        }
    }

    public function test_activity_supports_pagination(): void
    {
        $this->audit('created');
        $this->audit('updated');
        $this->audit('published');

        $data = $this->activity([
            'page' => 2,
            'perPage' => 1,
        ])->getData(true);

        $this->assertCount(1, $data['activity']);

        $this->assertSame(
            3,
            $data['pagination']['total']
        );

        $this->assertTrue(
            $data['pagination']['hasNextPage']
        );

        $this->assertTrue(
            $data['pagination']['hasPreviousPage']
        );
    }

    public function test_activity_supports_action_filter(): void
    {
        $this->audit('created');
        $this->audit('updated');

        $data = $this->activity([
            'action' => 'updated',
        ])->getData(true);

        $this->assertSame(
            1,
            $data['pagination']['total']
        );

        $this->assertSame(
            'updated',
            $data['activity'][0]['action']
        );
    }

    public function test_activity_supports_result_filter(): void
    {
        $this->audit('updated');

        $this->audit('event_management', [
            'result' => 'error',
        ]);

        $data = $this->activity([
            'result' => 'error',
        ])->getData(true);

        $this->assertSame(
            1,
            $data['pagination']['total']
        );

        $this->assertSame(
            'error',
            $data['activity'][0]['result']
        );
    }

    public function test_activity_supports_date_filter(): void
    {
        $this->audit('created', [
            'createdAt' => new Timestamp(
                new DateTimeImmutable(
                    '2026-12-01T12:00:00Z'
                )
            ),
        ]);

        $this->audit('updated', [
            'createdAt' => new Timestamp(
                new DateTimeImmutable(
                    '2026-12-10T12:00:00Z'
                )
            ),
        ]);

        $data = $this->activity([
            'from' => '2026-12-10',
            'to' => '2026-12-10',
        ])->getData(true);

        $this->assertSame(
            1,
            $data['pagination']['total']
        );

        $this->assertSame(
            'updated',
            $data['activity'][0]['action']
        );
    }

    public function test_linked_access_is_not_displayed_twice(): void
    {
        $ticketId = $this->prefix . '-ticket';
        $staffId = $this->prefix . '-staff';

        $auditId = $this->audit('access_confirmed', [
            'resourceType' => 'tickets',
            'resourceId' => $ticketId,
            'actorId' => $staffId,
            'actorRole' => 'staff',
        ]);

        $this->seedDocument(
            'ticket_scans',
            $this->prefix . '-scan',
            [
                'eventId' => $this->eventId,
                'ticketId' => $ticketId,
                'staffId' => $staffId,
                'auditLogId' => $auditId,
                'result' => 'accepted',
                'reason' => 'ACCESS_GRANTED',
                'scannedAt' => $this->timestamp(),
            ]
        );

        $data = $this->activity()->getData(true);

        $this->assertSame(
            1,
            $data['pagination']['total']
        );

        $this->assertSame(
            'ticket_scans',
            $data['activity'][0]['source']
        );

        $this->assertSame(
            $auditId,
            $data['activity'][0]['auditLogId']
        );
    }

    public function test_rejected_scans_are_included(): void
    {
        $this->seedDocument(
            'ticket_scans',
            $this->prefix . '-rejected',
            [
                'eventId' => $this->eventId,
                'ticketId' => $this->prefix . '-ticket',
                'staffId' => $this->prefix . '-staff',
                'result' => 'used',
                'reason' => 'ALREADY_USED',
                'scannedAt' => $this->timestamp(),
            ]
        );

        $data = $this->activity()->getData(true);

        $this->assertSame(
            'used',
            $data['activity'][0]['result']
        );

        $this->assertSame(
            'ALREADY_USED',
            $data['activity'][0]['reason']
        );
    }

    public function test_other_roles_cannot_read_activity(): void
    {
        foreach (['customer', 'seller', 'staff'] as $role) {
            $this->assertSame(
                403,
                $this->activity([], $role)->getStatusCode()
            );
        }
    }

    public function test_missing_identity_is_rejected(): void
    {
        $request = Request::create('/', 'GET');

        $response = app(
            AdminEventActivityController::class
        )->index(
            $request,
            $this->eventId,
            $this->db
        );

        $this->assertSame(
            401,
            $response->getStatusCode()
        );
    }

    public function test_suspended_admin_is_rejected(): void
    {
        $this->db
            ->collection('users')
            ->document($this->adminId)
            ->update([
                [
                    'path' => 'status',
                    'value' => 'suspended',
                ],
            ]);

        $this->assertSame(
            403,
            $this->activity()->getStatusCode()
        );
    }

    public function test_invalid_parameters_are_rejected(): void
    {
        $invalid = [
            ['page' => 0],
            ['perPage' => 101],
            ['result' => 'invalid_result'],
            ['token' => 'not-allowed'],
            ['from' => 'invalid-date'],
            [
                'from' => '2026-12-20',
                'to' => '2026-12-10',
            ],
        ];

        foreach ($invalid as $query) {
            $this->assertSame(
                422,
                $this->activity($query)->getStatusCode()
            );
        }
    }

    public function test_nonexistent_event_returns_404(): void
    {
        $response = $this->activity(
            [],
            'admin',
            $this->prefix . '-missing'
        );

        $this->assertSame(
            404,
            $response->getStatusCode()
        );
    }

    public function test_response_disables_cache(): void
    {
        $response = $this->activity();

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get('Cache-Control')
        );
    }

    public function test_http_endpoint_requires_authentication(): void
    {
        $this->getJson(
            '/api/admin/events/' .
                $this->eventId .
                '/activity'
        )->assertStatus(401);
    }

    private function activity(
        array $query = [],
        string $role = 'admin',
        ?string $eventId = null
    ) {
        $request = Request::create(
            '/',
            'GET',
            $query
        );

        $request->attributes->set(
            'firebase_uid',
            $this->adminId
        );

        $request->attributes->set(
            'firebase_role',
            $role
        );

        return app(
            AdminEventActivityController::class
        )->index(
            $request,
            $eventId ?? $this->eventId,
            $this->db
        );
    }

    private function audit(
        string $action,
        array $extra = []
    ): string {
        $id = $this->prefix .
            '-audit-' .
            bin2hex(random_bytes(5));

        $this->seedDocument(
            'audit_logs',
            $id,
            array_replace(
                [
                    'eventId' => $this->eventId,
                    'action' => $action,
                    'resourceType' => 'events',
                    'resourceId' => $this->eventId,
                    'actorId' => $this->adminId,
                    'actorRole' => 'admin',
                    'result' => 'success',
                    'createdAt' => $this->timestamp(),
                ],
                $extra
            )
        );

        return $id;
    }

    private function seedDocument(
        string $collection,
        string $id,
        array $data
    ): void {
        $ref = $this->db
            ->collection($collection)
            ->document($id);

        $ref->create($data);

        $this->documents[] = $ref;
    }

    private function timestamp(): Timestamp
    {
        return new Timestamp(
            new DateTimeImmutable()
        );
    }
}