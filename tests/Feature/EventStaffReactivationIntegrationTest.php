<?php

namespace Tests\Feature;

use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Kreait\Firebase\Auth\UserRecord;
use Kreait\Firebase\Contract\Auth;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\UnencryptedToken;
use Mockery;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class EventStaffReactivationIntegrationTest extends TestCase
{
    private FirestoreClient $firestore;

    private array $documents = [];

    private array $adminIds = [];

    private string $sellerId;

    private string $staffId;

    private string $eventId;

    protected function setUp(): void
    {
        parent::setUp();

        // Impedir conexiones con Firebase real.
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

        $this->app->instance(
            FirestoreClient::class,
            $this->firestore
        );

        $this->app->instance(
            Auth::class,
            Mockery::mock(Auth::class)
        );

        $this->adminIds = [
            $this->createUser('admin'),
            $this->createUser('admin'),
        ];

        $this->sellerId = $this->createUser('seller');

        $this->staffId = $this->createUser('staff');

        $this->eventId = $this->createEvent();

        $this->createAssignment();
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->firestore)) {
                foreach ($this->adminIds as $adminId) {
                    $audits = $this->firestore
                        ->collection('audit_logs')
                        ->where('actorId', '=', $adminId)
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

    private function createUser(
        string $role
    ): string {
        $id = 'reactivation-integration-user-' .
            bin2hex(random_bytes(8));

        $reference = $this->firestore
            ->collection('users')
            ->document($id);

        $this->documents[] = $reference;

        $now = new Timestamp(
            new DateTimeImmutable()
        );

        $reference->create([
            'name' => 'Usuario de integracion',
            'email' => $id . '@example.com',
            'authSubject' => $id,
            'role' => $role,
            'status' => 'active',
            'createdAt' => $now,
            'updatedAt' => $now,
        ]);

        return $id;
    }

    private function createEvent(): string
    {
        $id = 'reactivation-integration-event-' .
            bin2hex(random_bytes(8));

        $reference = $this->firestore
            ->collection('events')
            ->document($id);

        $this->documents[] = $reference;

        $now = new DateTimeImmutable();

        $reference->create([
            'sellerId' => $this->sellerId,
            'name' => 'Evento de integracion',
            'description' => 'Evento temporal de pruebas.',
            'category' => 'Musica',
            'venue' => 'Recinto de prueba',
            'status' => 'published',
            'visibility' => 'public',
            'timezone' => 'America/Mexico_City',
            'date' => new Timestamp(
                $now->modify('-1 hour')
            ),
            'endAt' => new Timestamp(
                $now->modify('+3 hours')
            ),
            'createdAt' => new Timestamp($now),
            'updatedAt' => new Timestamp($now),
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
        $reference = $this->assignmentReference();

        $this->documents[] = $reference;

        $now = new DateTimeImmutable();

        $reference->create([
            'eventId' => $this->eventId,
            'sellerId' => $this->sellerId,
            'staffId' => $this->staffId,
            'assignedBy' => $this->adminIds[0],
            'status' => 'inactive',
            'createdAt' => new Timestamp(
                $now->modify('-2 days')
            ),
            'updatedAt' => new Timestamp(
                $now->modify('-1 day')
            ),
            'revokedBy' => $this->adminIds[0],
            'revokedAt' => new Timestamp(
                $now->modify('-1 day')
            ),
        ]);
    }

    private function authenticate(
        string $uid
    ): void {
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
            'createdAt' => '2026-11-12T12:00:00Z',
        ]);

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->with(
                'reactivation-integration-test-token',
                false
            )
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(Auth::class, $auth);

        $this->withToken(
            'reactivation-integration-test-token'
        );
    }

    private function reactivateUrl(): string
    {
        return "/api/events/{$this->eventId}/staff/" .
            "{$this->staffId}/reactivate";
    }

    private function revokeUrl(): string
    {
        return "/api/events/{$this->eventId}/staff/" .
            "{$this->staffId}/revoke";
    }

    private function countsUrl(): string
    {
        return "/api/staff/events/{$this->eventId}/access-counts";
    }

    private function validateUrl(): string
    {
        return "/api/staff/events/{$this->eventId}/validate-qr";
    }

    private function readAudits(): array
    {
        $audits = [];

        foreach ($this->adminIds as $adminId) {
            $documents = $this->firestore
                ->collection('audit_logs')
                ->where('actorId', '=', $adminId)
                ->documents();

            foreach ($documents as $document) {
                if ($document->exists()) {
                    $audits[] = $document->data();
                }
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
                    'tests/Support/EventStaffReactivationWorker.php'
                ),
                $adminId,
                $this->eventId,
                $this->staffId,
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

        return $process;
    }

    public function test_concurrent_reactivations_create_only_one_audit(): void
    {
        $firstInput = new InputStream();

        $secondInput = new InputStream();

        $inputs = [
            $firstInput,
            $secondInput,
        ];

        $processes = [
            $this->createWorker(
                $this->adminIds[0],
                $firstInput
            ),
            $this->createWorker(
                $this->adminIds[1],
                $secondInput
            ),
        ];

        try {
            foreach ($processes as $process) {
                $process->start();
            }

            // Esperar hasta que ambos procesos esten preparados.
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
                    'El proceso no estuvo preparado.'
                );
            }

            // Liberar ambos procesos para realizar la operacion.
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

            $this->assertSame(
                [200, 200],
                array_column($results, 'httpStatus')
            );

            $changes = array_filter(
                $results,
                static fn (array $result): bool =>
                    ($result['body']['changed'] ?? null)
                        === true
            );

            $this->assertCount(1, $changes);

            $assignment = $this->assignmentReference()
                ->snapshot()
                ->data();

            $this->assertSame(
                'active',
                $assignment['status']
            );

            $this->assertInstanceOf(
                Timestamp::class,
                $assignment['reactivatedAt']
            );

            $audits = $this->readAudits();

            $this->assertCount(1, $audits);

            $this->assertSame(
                'reactivated',
                $audits[0]['action']
            );

            $this->assertSame(
                $assignment['reactivatedBy'],
                $audits[0]['actorId']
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

    public function test_reactivation_restores_qr_authorization(): void
    {
        $this->authenticate(
            $this->staffId
        );

        // La asignacion inactiva impide consultar accesos.
        $this->getJson(
            $this->countsUrl()
        )->assertStatus(403);

        // Tampoco permite enviar solicitudes de validacion QR.
        $this->postJson(
            $this->validateUrl(),
            [
                'qrValue' => 'invalid-test-qr',
            ]
        )->assertStatus(403);

        // Reactivar mediante un administrador.
        $this->authenticate(
            $this->adminIds[0]
        );

        $this->patchJson(
            $this->reactivateUrl()
        )->assertStatus(200)
            ->assertJsonPath('changed', true);

        // El personal vuelve a estar autorizado.
        $this->authenticate(
            $this->staffId
        );

        $this->getJson(
            $this->countsUrl()
        )->assertStatus(200);

        // Ahora el servidor puede evaluar el QR.
        // Un QR invalido nunca debe confirmar un acceso.
        $this->postJson(
            $this->validateUrl(),
            [
                'qrValue' => 'invalid-test-qr',
            ]
        )->assertStatus(422)
            ->assertJsonPath('accepted', false)
            ->assertJsonPath('reason', 'INVALID_QR');
    }

    public function test_revocation_after_reactivation_blocks_qr_again(): void
    {
        $this->authenticate(
            $this->adminIds[0]
        );

        $this->patchJson(
            $this->reactivateUrl()
        )->assertStatus(200);

        $this->authenticate(
            $this->staffId
        );

        $this->getJson(
            $this->countsUrl()
        )->assertStatus(200);

        // Revocar nuevamente la asignacion.
        $this->authenticate(
            $this->adminIds[1]
        );

        $this->patchJson(
            $this->revokeUrl()
        )->assertStatus(200)
            ->assertJsonPath('changed', true);

        $this->authenticate(
            $this->staffId
        );

        $this->getJson(
            $this->countsUrl()
        )->assertStatus(403);

        $this->postJson(
            $this->validateUrl(),
            [
                'qrValue' => 'invalid-test-qr',
            ]
        )->assertStatus(403);

        $assignment = $this->assignmentReference()
            ->snapshot()
            ->data();

        $this->assertSame(
            'inactive',
            $assignment['status']
        );

        $audits = $this->readAudits();

        $this->assertCount(2, $audits);

        $actions = array_column(
            $audits,
            'action'
        );

        $this->assertContains(
            'reactivated',
            $actions
        );

        $this->assertContains(
            'revoked',
            $actions
        );
    }
}