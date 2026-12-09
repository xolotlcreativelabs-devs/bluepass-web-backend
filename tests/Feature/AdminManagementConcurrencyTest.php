<?php

namespace Tests\Feature;

use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AdminManagementConcurrencyTest extends TestCase
{
    private FirestoreClient $firestore;

    private array $documents = [];

    private array $adminIds = [];

    private string $sellerId;

    private string $staffId;

    private string $customerId;

    private string $eventId;

    protected function setUp(): void
    {
        parent::setUp();

        if (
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

        $this->adminIds = [
            $this->createUser('admin'),
            $this->createUser('admin'),
        ];

        $this->sellerId = $this->createUser('seller');

        $this->staffId = $this->createUser('staff');

        $this->customerId = $this->createUser('customer');

        $this->eventId = 'admin-concurrency-event-' .
            bin2hex(random_bytes(8));

        $event = $this->firestore
            ->collection('events')
            ->document($this->eventId);

        $this->documents[] = $event;

        $now = new DateTimeImmutable();

        $event->create([
            'name' => 'Evento de concurrencia',
            'sellerId' => $this->sellerId,
            'venue' => 'Recinto de prueba',
            'status' => 'published',
            'visibility' => 'public',
            'timezone' => 'America/Mexico_City',
            'date' => new Timestamp(
                $now->modify('+10 days')
            ),
            'endAt' => new Timestamp(
                $now->modify('+10 days +4 hours')
            ),
            'createdAt' => new Timestamp($now),
            'updatedAt' => new Timestamp($now),
        ]);

        $this->documents[] = $this->assignmentReference();
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->firestore)) {
                foreach ($this->adminIds as $adminId) {
                    $audits = $this->firestore
                        ->collection('audit_logs')
                        ->where(
                            'actorId',
                            '=',
                            $adminId
                        )
                        ->documents();

                    foreach ($audits as $audit) {
                        if ($audit->exists()) {
                            $audit->reference()->delete();
                        }
                    }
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

    private function createUser(string $role): string
    {
        $id = 'admin-concurrency-user-' .
            bin2hex(random_bytes(8));

        $reference = $this->firestore
            ->collection('users')
            ->document($id);

        $this->documents[] = $reference;

        $now = new Timestamp(
            new DateTimeImmutable()
        );

        $reference->create([
            'name' => 'Usuario de concurrencia',
            'email' => $id . '@example.com',
            'authSubject' => $id,
            'role' => $role,
            'status' => 'active',
            'createdAt' => $now,
            'updatedAt' => $now,
        ]);

        return $id;
    }

    private function assignmentReference()
    {
        return $this->firestore
            ->collection('events')
            ->document($this->eventId)
            ->collection('staffAssignments')
            ->document($this->staffId);
    }

    private function createAssignment(): void
    {
        $now = new Timestamp(
            new DateTimeImmutable()
        );

        $this->assignmentReference()->create([
            'eventId' => $this->eventId,
            'sellerId' => $this->sellerId,
            'staffId' => $this->staffId,
            'assignedBy' => $this->adminIds[0],
            'status' => 'active',
            'createdAt' => $now,
            'updatedAt' => $now,
        ]);
    }

    private function worker(
        string $operation,
        string $adminId,
        string $resourceId,
        string $value
    ): Process {
        $process = new Process(
            [
                PHP_BINARY,
                base_path(
                    'tests/Support/AdminManagementConcurrencyWorker.php'
                ),
                $operation,
                $adminId,
                $resourceId,
                $value,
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
                    'Fallo un proceso PHP: ' .
                    $process->getErrorOutput() .
                    $process->getOutput()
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
                    $process->stop();
                }
            }
        }
    }

    private function readAudits(): array
    {
        $audits = [];

        foreach ($this->adminIds as $adminId) {
            $documents = $this->firestore
                ->collection('audit_logs')
                ->where(
                    'actorId',
                    '=',
                    $adminId
                )
                ->documents();

            foreach ($documents as $document) {
                if ($document->exists()) {
                    $audits[] = $document->data();
                }
            }
        }

        return $audits;
    }

    private function assertStatuses(
        array $expected,
        array $results
    ): void {
        $statuses = array_column(
            $results,
            'httpStatus'
        );

        sort($statuses);

        $this->assertSame(
            $expected,
            $statuses,
            json_encode(
                $results,
                JSON_PRETTY_PRINT |
                JSON_UNESCAPED_UNICODE
            )
        );
    }

    /**
     * Dos administradores no deben crear
     * asignaciones duplicadas.
     */
    public function test_concurrent_assignments_create_only_one_assignment(): void
    {
        $results = $this->runTogether(
            $this->worker(
                'assign',
                $this->adminIds[0],
                $this->eventId,
                $this->staffId
            ),
            $this->worker(
                'assign',
                $this->adminIds[1],
                $this->eventId,
                $this->staffId
            )
        );

        $this->assertStatuses(
            [200, 201],
            $results
        );

        $assignments = [];

        $documents = $this->firestore
            ->collection('events')
            ->document($this->eventId)
            ->collection('staffAssignments')
            ->documents();

        foreach ($documents as $document) {
            if ($document->exists()) {
                $assignments[] = $document->data();
            }
        }

        $this->assertCount(1, $assignments);

        $assignment = $assignments[0];

        $this->assertSame(
            'active',
            $assignment['status']
        );

        $this->assertSame(
            $this->staffId,
            $assignment['staffId']
        );

        $this->assertSame(
            $this->eventId,
            $assignment['eventId']
        );

        $audits = $this->readAudits();

        $this->assertCount(1, $audits);

        $this->assertSame(
            'created',
            $audits[0]['action']
        );

        $this->assertSame(
            'staffAssignments',
            $audits[0]['resourceType']
        );

        $this->assertSame(
            $assignment['assignedBy'],
            $audits[0]['actorId']
        );
    }

    /**
     * Dos revocaciones simultaneas deben
     * producir un solo cambio efectivo.
     */
    public function test_concurrent_revocations_create_only_one_audit(): void
    {
        $this->createAssignment();

        $results = $this->runTogether(
            $this->worker(
                'revoke',
                $this->adminIds[0],
                $this->eventId,
                $this->staffId
            ),
            $this->worker(
                'revoke',
                $this->adminIds[1],
                $this->eventId,
                $this->staffId
            )
        );

        $this->assertStatuses(
            [200, 200],
            $results
        );

        $changed = array_filter(
            $results,
            static fn (array $result): bool =>
                ($result['body']['changed'] ?? null)
                    === true
        );

        $this->assertCount(1, $changed);

        $assignment = $this->assignmentReference()
            ->snapshot()
            ->data();

        $this->assertSame(
            'inactive',
            $assignment['status']
        );

        $this->assertInstanceOf(
            Timestamp::class,
            $assignment['revokedAt']
        );

        $audits = $this->readAudits();

        $this->assertCount(1, $audits);

        $this->assertSame(
            'revoked',
            $audits[0]['action']
        );

        $this->assertSame(
            $assignment['revokedBy'],
            $audits[0]['actorId']
        );
    }

    /**
     * Dos roles diferentes no pueden asignarse
     * simultaneamente al mismo comprador.
     */
    public function test_concurrent_different_roles_allow_only_one_change(): void
    {
        $results = $this->runTogether(
            $this->worker(
                'changeRole',
                $this->adminIds[0],
                $this->customerId,
                'seller'
            ),
            $this->worker(
                'changeRole',
                $this->adminIds[1],
                $this->customerId,
                'staff'
            )
        );

        $this->assertStatuses(
            [200, 409],
            $results
        );

        $profile = $this->firestore
            ->collection('users')
            ->document($this->customerId)
            ->snapshot()
            ->data();

        $this->assertContains(
            $profile['role'],
            ['seller', 'staff']
        );

        $audits = $this->readAudits();

        $this->assertCount(1, $audits);

        $this->assertSame(
            'customer',
            $audits[0]['previousValue']
        );

        $this->assertSame(
            $profile['role'],
            $audits[0]['newValue']
        );

        $this->assertSame(
            $this->customerId,
            $audits[0]['resourceId']
        );
    }

    /**
     * Dos solicitudes del mismo rol deben
     * generar una unica modificacion.
     */
    public function test_concurrent_same_role_is_idempotent(): void
    {
        $results = $this->runTogether(
            $this->worker(
                'changeRole',
                $this->adminIds[0],
                $this->customerId,
                'seller'
            ),
            $this->worker(
                'changeRole',
                $this->adminIds[1],
                $this->customerId,
                'seller'
            )
        );

        $this->assertStatuses(
            [200, 200],
            $results
        );

        $changed = array_filter(
            $results,
            static fn (array $result): bool =>
                ($result['body']['changed'] ?? null)
                    === true
        );

        $this->assertCount(1, $changed);

        $profile = $this->firestore
            ->collection('users')
            ->document($this->customerId)
            ->snapshot()
            ->data();

        $this->assertSame(
            'seller',
            $profile['role']
        );

        $this->assertCount(
            1,
            $this->readAudits()
        );
    }
}