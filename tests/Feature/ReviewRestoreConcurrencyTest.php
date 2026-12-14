<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\AuditLogger;
use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ReviewRestoreConcurrencyTest extends TestCase
{
    private ?FirestoreClient $firestore = null;

    private string $prefix;

    private array $documents = [];

    private array $adminIds = [];

    private string $sellerId;

    private string $buyerId;

    private string $eventId;

    private string $initialAuditId;

    protected function setUp(): void
    {
        parent::setUp();

        // Proteger Firebase real.
        if (
            !app()->environment('testing') ||
            getenv('FIRESTORE_EMULATOR_HOST')
                !== '127.0.0.1:8080' ||
            getenv('GOOGLE_CLOUD_PROJECT')
                !== 'demo-bluepass-hu04'
        ) {
            $this->fail(
                'Estas pruebas requieren Firestore Emulator.'
            );
        }

        $firestore = new FirestoreClient([
            'projectId' => 'demo-bluepass-hu04',
            'transport' => 'rest',
        ]);

        $this->assertSame(
            'projects/demo-bluepass-hu04/databases/(default)/documents/events',
            $firestore->collection('events')->name()
        );

        $this->firestore = $firestore;

        $this->prefix =
            'review-restore-concurrency-' .
            bin2hex(random_bytes(8));

        $this->adminIds = [
            $this->createUser('admin', 'admin1'),
            $this->createUser('admin', 'admin2'),
        ];

        $this->sellerId = $this->createUser(
            'seller',
            'seller'
        );

        $this->buyerId = $this->createUser(
            'customer',
            'buyer'
        );

        $this->eventId = $this->prefix . '-event';

        $this->createEvent();

        $this->createHiddenReview();

        $this->createInitialAudit();
    }

    private function createUser(
        string $role,
        string $suffix
    ): string {
        $id = $this->prefix . '-' . $suffix;

        $reference = $this->firestore
            ->collection('users')
            ->document($id);

        $now = new Timestamp(
            new DateTimeImmutable()
        );

        $reference->create([
            'name' => 'Usuario de concurrencia ' . $suffix,
            'email' => $id . '@example.test',
            'authSubject' => $id,
            'role' => $role,
            'status' => 'active',
            'createdAt' => $now,
            'updatedAt' => $now,
        ]);

        $this->documents[] = $reference;

        return $id;
    }

    private function createEvent(): void
    {
        $reference = $this->firestore
            ->collection('events')
            ->document($this->eventId);

        $now = new DateTimeImmutable();

        $reference->create([
            'name' => 'Evento de concurrencia DEMO',
            'description' => 'Evento temporal de pruebas.',
            'sellerId' => $this->sellerId,
            'category' => 'Musica',
            'venue' => 'Recinto DEMO',
            'timezone' => 'America/Mexico_City',
            'status' => 'published',
            'visibility' => 'public',
            'isPrivate' => false,
            'date' => new Timestamp(
                $now->modify('-5 days')
            ),
            'endAt' => new Timestamp(
                $now->modify('-4 days')
            ),
            'createdAt' => new Timestamp(
                $now->modify('-10 days')
            ),
            'updatedAt' => new Timestamp($now),
        ]);

        $this->documents[] = $reference;
    }

    private function reviewReference()
    {
        return $this->firestore
            ->collection('events')
            ->document($this->eventId)
            ->collection('reviews')
            ->document($this->buyerId);
    }

    private function createHiddenReview(): void
    {
        $reference = $this->reviewReference();

        $now = new DateTimeImmutable();

        $reference->create([
            'eventId' => $this->eventId,
            'userId' => $this->buyerId,
            'sellerId' => $this->sellerId,
            'authorName' => 'Comprador DEMO',
            'rating' => 4,
            'comment' =>
                'Resena para verificar restauraciones concurrentes.',
            'status' => 'hidden',
            'createdAt' => new Timestamp(
                $now->modify('-3 days')
            ),
            'updatedAt' => new Timestamp(
                $now->modify('-1 day')
            ),
        ]);

        $this->documents[] = $reference;
    }

    private function createInitialAudit(): void
    {
        $audit = app(AuditLogger::class)->prepare(
            'hidden',
            'reviews',
            $this->eventId . ':' . $this->buyerId,
            $this->adminIds[0],
            'admin',
            ['status']
        );

        $this->assertNotNull($audit);

        $audit['createdAt'] = new Timestamp(
            new DateTimeImmutable('-1 day')
        );

        $reference = $this->firestore
            ->collection('audit_logs')
            ->newDocument();

        $reference->create($audit);

        $this->initialAuditId = $reference->id();
    }

    private function readAudits(): array
    {
        $audits = [];

        $documents = $this->firestore
            ->collection('audit_logs')
            ->where(
                'resourceId',
                '=',
                $this->eventId . ':' . $this->buyerId
            )
            ->documents();

        foreach ($documents as $document) {
            if ($document->exists()) {
                $audits[$document->id()] =
                    $document->data();
            }
        }

        return $audits;
    }

    private function createWorker(
        string $adminId,
        InputStream $input
    ): Process {
        $process = new Process(
            [
                PHP_BINARY,
                base_path(
                    'tests/Support/ReviewRestoreConcurrencyWorker.php'
                ),
                $adminId,
                $this->eventId,
                $this->buyerId,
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

        $process->setInput($input);

        return $process;
    }

    public function test_concurrent_restorations_create_only_one_audit(): void
    {
        $before = $this->reviewReference()
            ->snapshot()
            ->data();

        $previousAudits = $this->readAudits();

        $this->assertCount(
            1,
            $previousAudits
        );

        $inputs = [
            new InputStream(),
            new InputStream(),
        ];

        $processes = [
            $this->createWorker(
                $this->adminIds[0],
                $inputs[0]
            ),
            $this->createWorker(
                $this->adminIds[1],
                $inputs[1]
            ),
        ];

        try {
            foreach ($processes as $process) {
                $process->start();
            }

            // Confirmar que ambos procesos estan preparados.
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

                $this->assertTrue(
                    $ready,
                    'Proceso no preparado: ' .
                    $process->getErrorOutput()
                );
            }

            // Liberar ambas operaciones de restauracion.
            foreach ($inputs as $input) {
                $input->write("START\n");

                $input->close();
            }

            $results = [];

            foreach ($processes as $process) {
                $process->wait();

                $this->assertTrue(
                    $process->isSuccessful(),
                    $process->getErrorOutput() .
                    $process->getOutput()
                );

                $output = str_replace(
                    "\r\n",
                    "\n",
                    $process->getOutput()
                );

                $output = trim(
                    str_replace(
                        "READY\n",
                        '',
                        $output
                    )
                );

                $results[] = json_decode(
                    $output,
                    true,
                    512,
                    JSON_THROW_ON_ERROR
                );
            }

            $statuses = array_column(
                $results,
                'httpStatus'
            );

            sort($statuses);

            // Solo una restauracion puede completarse.
            $this->assertSame(
                [200, 409],
                $statuses,
                json_encode(
                    $results,
                    JSON_PRETTY_PRINT
                )
            );

            $successful = array_values(
                array_filter(
                    $results,
                    static fn (array $result): bool =>
                        $result['httpStatus'] === 200
                )
            );

            $this->assertCount(
                1,
                $successful
            );

            $winningAdmin =
                $successful[0]['adminId'];

            $this->assertSame(
                'published',
                $successful[0]['body']['review']['status']
            );

            $after = $this->reviewReference()
                ->snapshot()
                ->data();

            $this->assertSame(
                'published',
                $after['status']
            );

            foreach ([
                'eventId',
                'userId',
                'sellerId',
                'rating',
                'comment',
            ] as $field) {
                $this->assertSame(
                    $before[$field],
                    $after[$field]
                );
            }

            $this->assertEquals(
                $before['createdAt'],
                $after['createdAt']
            );

            $audits = $this->readAudits();

            // Una auditoria anterior y una restauracion.
            $this->assertCount(2, $audits);

            $this->assertArrayHasKey(
                $this->initialAuditId,
                $audits
            );

            $this->assertEquals(
                $previousAudits[$this->initialAuditId],
                $audits[$this->initialAuditId]
            );

            $restored = array_values(
                array_filter(
                    $audits,
                    static fn (array $audit): bool =>
                        ($audit['action'] ?? null)
                            === 'restored'
                )
            );

            $this->assertCount(1, $restored);

            $audit = $restored[0];

            $this->assertSame(
                $winningAdmin,
                $audit['actorId']
            );

            $this->assertSame(
                'admin',
                $audit['actorRole']
            );

            $this->assertSame(
                'reviews',
                $audit['resourceType']
            );

            $this->assertSame(
                ['status'],
                $audit['changedFields']
            );

            $this->assertSame(
                'success',
                $audit['result']
            );

            $this->assertInstanceOf(
                Timestamp::class,
                $audit['createdAt']
            );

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

    protected function tearDown(): void
    {
        try {
            if (
                $this->firestore !== null &&
                isset($this->prefix) &&
                app()->environment('testing') &&
                getenv('FIRESTORE_EMULATOR_HOST')
                    === '127.0.0.1:8080' &&
                getenv('GOOGLE_CLOUD_PROJECT')
                    === 'demo-bluepass-hu04'
            ) {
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
                            $document
                                ->reference()
                                ->delete();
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
}