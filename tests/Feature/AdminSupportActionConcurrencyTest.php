<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\AdminSupportActionController;
use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AdminSupportActionConcurrencyTest extends TestCase
{
    private FirestoreClient $firestore;

    private array $documents = [];

    private array $supportIds = [];

    private array $barriers = [];

    private array $adminIds = [];

    private string $customerId;

    protected function setUp(): void
    {
        parent::setUp();

        if (
            getenv('FIRESTORE_EMULATOR_HOST')
                !== '127.0.0.1:8080' ||
            getenv('GOOGLE_CLOUD_PROJECT')
                !== 'demo-bluepass-hu04' ||
            !app()->environment('testing')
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

        $this->adminIds = [
            $this->createUser('admin'),
            $this->createUser('admin'),
        ];

        $this->customerId = $this->createUser(
            'customer'
        );
    }

    private function createUser(
        string $role
    ): string {
        $id = 'hu15-concurrency-' .
            $role . '-' .
            bin2hex(random_bytes(8));

        $reference = $this->firestore
            ->collection('users')
            ->document($id);

        $this->documents[] = $reference;

        $now = new Timestamp(
            new DateTimeImmutable()
        );

        $reference->create([
            'name' => 'Usuario de concurrencia HU15',
            'email' => $id . '@example.com',
            'authSubject' => $id,
            'role' => $role,
            'status' => 'active',
            'createdAt' => $now,
            'updatedAt' => $now,
        ]);

        return $id;
    }

    private function createOrder(): string
    {
        $id = 'hu15-concurrency-order-' .
            bin2hex(random_bytes(8));

        $reference = $this->firestore
            ->collection('orders')
            ->document($id);

        $this->documents[] = $reference;

        $reference->create([
            'userId' => $this->customerId,
            'status' => 'paid',
            'total' => 10000,
            'currency' => 'MXN',
        ]);

        return $id;
    }

    private function createSupportRequest(
        string $status = 'in_progress',
        ?string $orderId = null
    ): string {
        $id = 'hu15-concurrency-support-' .
            bin2hex(random_bytes(8));

        $this->supportIds[] = $id;

        $now = new Timestamp(
            new DateTimeImmutable()
        );

        $data = [
            'userId' => $this->customerId,
            'category' => 'tickets',
            'description' =>
                'Incidencia temporal de concurrencia.',
            'orderId' => $orderId,
            'status' => $status,
            'createdAt' => $now,
            'updatedAt' => $now,
        ];

        if (in_array(
            $status,
            ['resolved', 'closed'],
            true
        )) {
            $data['resolution'] =
                'Resolucion previa de prueba.';

            $data['resolvedBy'] =
                $this->adminIds[0];

            $data['resolvedAt'] = $now;
        }

        if ($status === 'closed') {
            $data['closedBy'] =
                $this->adminIds[0];

            $data['closedAt'] = $now;
        }

        $this->supportReference($id)
            ->create($data);

        return $id;
    }

    private function supportReference(
        string $id
    ) {
        return $this->firestore
            ->collection('support_requests')
            ->document($id);
    }

    private function supportData(
        string $id
    ): array {
        return $this->supportReference($id)
            ->snapshot()
            ->data();
    }

    private function createBarrier(): string
    {
        $directory = sys_get_temp_dir() .
            DIRECTORY_SEPARATOR .
            'bluepass-hu15-' .
            bin2hex(random_bytes(8));

        if (!mkdir($directory, 0700)) {
            throw new RuntimeException(
                'No fue posible crear la sincronizacion.'
            );
        }

        $this->barriers[] = $directory;

        return $directory;
    }

    private function worker(
        string $adminId,
        string $supportId,
        string $status,
        string $note,
        string $barrier,
        string $number
    ): Process {
        $process = new Process(
            [
                PHP_BINARY,
                base_path(
                    'tests/Support/AdminSupportActionConcurrencyWorker.php'
                ),
                $adminId,
                $supportId,
                $status,
                $note,
                $barrier,
                $number,
            ],
            base_path(),
            [
                'APP_ENV' => 'testing',
                'FIRESTORE_EMULATOR_HOST' =>
                    '127.0.0.1:8080',
                'GOOGLE_CLOUD_PROJECT' =>
                    'demo-bluepass-hu04',
                'MAIL_MAILER' => 'array',
                'BLUEPASS_PURCHASE_EMAILS_ENABLED' =>
                    'false',
                'BLUEPASS_PURCHASE_EMAIL_AUTOMATION_ENABLED' =>
                    'false',
            ]
        );

        $process->setTimeout(90);

        return $process;
    }

    private function runTogether(
        string $id,
        string $firstStatus,
        string $secondStatus,
        string $firstNote =
            'Observacion del primer administrador.',
        string $secondNote =
            'Observacion del segundo administrador.'
    ): array {
        $barrier = $this->createBarrier();

        $processes = [
            $this->worker(
                $this->adminIds[0],
                $id,
                $firstStatus,
                $firstNote,
                $barrier,
                '1'
            ),
            $this->worker(
                $this->adminIds[1],
                $id,
                $secondStatus,
                $secondNote,
                $barrier,
                '2'
            ),
        ];

        try {
            foreach ($processes as $process) {
                $process->start();
            }

            $deadline = microtime(true) + 30;

            $firstReady = $barrier .
                DIRECTORY_SEPARATOR .
                'ready-1';

            $secondReady = $barrier .
                DIRECTORY_SEPARATOR .
                'ready-2';

            // Esperar que ambos procesos esten listos.
            while (true) {
                clearstatcache(true, $firstReady);

                clearstatcache(true, $secondReady);

                if (
                    is_file($firstReady) &&
                    is_file($secondReady)
                ) {
                    break;
                }

                foreach ($processes as $process) {
                    if (!$process->isRunning()) {
                        $this->fail(
                            'Un proceso termino antes de iniciar: ' .
                            $process->getErrorOutput() .
                            $process->getOutput()
                        );
                    }
                }

                if (
                    microtime(true) >= $deadline
                ) {
                    $this->fail(
                        'Los procesos no se sincronizaron.'
                    );
                }

                usleep(10000);
            }

            // Liberar ambos procesos.
            $this->assertNotFalse(
                file_put_contents(
                    $barrier .
                        DIRECTORY_SEPARATOR .
                        'start',
                    'start'
                )
            );

            $results = [];

            foreach ($processes as $process) {
                $process->wait();

                $this->assertTrue(
                    $process->isSuccessful(),
                    'Error del proceso: ' .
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

    private function assertStatuses(
        array $expected,
        array $results
    ): void {
        $actual = array_column(
            $results,
            'httpStatus'
        );

        sort($actual);

        sort($expected);

        $this->assertSame(
            $expected,
            $actual,
            json_encode(
                $results,
                JSON_PRETTY_PRINT |
                JSON_UNESCAPED_UNICODE
            )
        );
    }

    private function readActions(
        string $id
    ): array {
        $actions = [];

        $documents = $this->supportReference($id)
            ->collection('actions')
            ->documents();

        foreach ($documents as $document) {
            if ($document->exists()) {
                $actions[$document->id()] =
                    $document->data();
            }
        }

        return $actions;
    }

    private function readAudits(
        string $id
    ): array {
        $audits = [];

        $documents = $this->firestore
            ->collection('audit_logs')
            ->where('resourceId', '=', $id)
            ->documents();

        foreach ($documents as $document) {
            if ($document->exists()) {
                $audits[$document->id()] =
                    $document->data();
            }
        }

        return $audits;
    }

    /**
     * Verificar correspondencia entre historial y auditoria.
     */
    private function assertMatchingAudits(
        string $id,
        int $expectedCount
    ): void {
        $actions = $this->readActions($id);

        $audits = $this->readAudits($id);

        $this->assertCount(
            $expectedCount,
            $actions
        );

        $this->assertCount(
            $expectedCount,
            $audits
        );

        $this->assertEqualsCanonicalizing(
            array_keys($actions),
            array_keys($audits)
        );

        foreach ($actions as $actionId => $action) {
            $audit = $audits[$actionId];

            $this->assertSame(
                $id,
                $action['supportRequestId']
            );

            $this->assertSame(
                $id,
                $audit['resourceId']
            );

            $this->assertSame(
                'support_requests',
                $audit['resourceType']
            );

            $this->assertSame(
                $actionId,
                $audit['supportActionId']
            );

            $this->assertSame(
                $action['actorId'],
                $audit['actorId']
            );

            $this->assertSame(
                $action['previousStatus'],
                $audit['previousStatus']
            );

            $this->assertSame(
                $action['status'],
                $audit['status']
            );

            $this->assertInstanceOf(
                Timestamp::class,
                $action['createdAt']
            );

            $this->assertInstanceOf(
                Timestamp::class,
                $audit['createdAt']
            );

            $this->assertEquals(
                $action['createdAt'],
                $audit['createdAt']
            );

            $this->assertArrayNotHasKey(
                'note',
                $audit
            );
        }
    }

    /**
     * Una sola resolucion debe ser aceptada.
     */
    public function test_concurrent_resolutions_allow_only_one(): void
    {
        $orderId = $this->createOrder();

        $id = $this->createSupportRequest(
            'in_progress',
            $orderId
        );

        $before = $this->supportData($id);

        $orderReference = $this->firestore
            ->collection('orders')
            ->document($orderId);

        $orderBefore = $orderReference
            ->snapshot()
            ->data();

        $results = $this->runTogether(
            $id,
            'resolved',
            'resolved',
            'Resolucion del primer administrador.',
            'Resolucion del segundo administrador.'
        );

        $this->assertStatuses(
            [201, 409],
            $results
        );

        $accepted = array_values(
            array_filter(
                $results,
                static fn (array $result): bool =>
                    $result['httpStatus'] === 201
            )
        )[0];

        $after = $this->supportData($id);

        $this->assertSame(
            'resolved',
            $after['status']
        );

        $this->assertSame(
            $accepted['adminId'],
            $after['resolvedBy']
        );

        $this->assertSame(
            $accepted['body']['action']['note'],
            $after['resolution']
        );

        $this->assertInstanceOf(
            Timestamp::class,
            $after['resolvedAt']
        );

        foreach ([
            'userId',
            'orderId',
            'category',
            'description',
            'createdAt',
        ] as $field) {
            $this->assertEquals(
                $before[$field],
                $after[$field]
            );
        }

        $this->assertEquals(
            $orderBefore,
            $orderReference->snapshot()->data()
        );

        $this->assertMatchingAudits(
            $id,
            1
        );
    }

    /**
     * Las dos observaciones deben conservarse.
     */
    public function test_concurrent_notes_are_preserved(): void
    {
        $id = $this->createSupportRequest();

        $firstNote =
            'Observacion del primer administrador.';

        $secondNote =
            'Observacion del segundo administrador.';

        $results = $this->runTogether(
            $id,
            'in_progress',
            'in_progress',
            $firstNote,
            $secondNote
        );

        $this->assertStatuses(
            [201, 201],
            $results
        );

        $actions = $this->readActions($id);

        $this->assertCount(2, $actions);

        $this->assertEqualsCanonicalizing(
            [$firstNote, $secondNote],
            array_column($actions, 'note')
        );

        $this->assertEqualsCanonicalizing(
            $this->adminIds,
            array_column($actions, 'actorId')
        );

        $this->assertSame(
            'in_progress',
            $this->supportData($id)['status']
        );

        foreach ($actions as $action) {
            $this->assertSame(
                'in_progress',
                $action['previousStatus']
            );

            $this->assertSame(
                'in_progress',
                $action['status']
            );
        }

        $this->assertMatchingAudits(
            $id,
            2
        );
    }

    /**
     * Impedir cierres duplicados.
     */
    public function test_concurrent_closures_allow_only_one(): void
    {
        $id = $this->createSupportRequest(
            'resolved'
        );

        $before = $this->supportData($id);

        $results = $this->runTogether(
            $id,
            'closed',
            'closed'
        );

        $this->assertStatuses(
            [201, 409],
            $results
        );

        $accepted = array_values(
            array_filter(
                $results,
                static fn (array $result): bool =>
                    $result['httpStatus'] === 201
            )
        )[0];

        $after = $this->supportData($id);

        $this->assertSame(
            'closed',
            $after['status']
        );

        $this->assertSame(
            $accepted['adminId'],
            $after['closedBy']
        );

        $this->assertInstanceOf(
            Timestamp::class,
            $after['closedAt']
        );

        $this->assertSame(
            $before['resolution'],
            $after['resolution']
        );

        $this->assertEquals(
            $before['resolvedAt'],
            $after['resolvedAt']
        );

        $this->assertMatchingAudits(
            $id,
            1
        );
    }

    /**
     * Una incidencia cerrada no se modifica.
     */
    public function test_concurrent_actions_on_closed_incident_are_rejected(): void
    {
        $id = $this->createSupportRequest(
            'closed'
        );

        $before = $this->supportData($id);

        $results = $this->runTogether(
            $id,
            'in_progress',
            'resolved'
        );

        $this->assertStatuses(
            [409, 409],
            $results
        );

        $this->assertEquals(
            $before,
            $this->supportData($id)
        );

        $this->assertMatchingAudits(
            $id,
            0
        );
    }

    /**
     * Firestore no debe guardar escrituras parciales
     * cuando una transaccion no puede completarse.
     */
    public function test_failed_transaction_does_not_persist_partial_writes(): void
    {
        $id = $this->createSupportRequest();

        $reference = $this->supportReference($id);

        $before = $reference->snapshot()->data();

        $actionReference = $reference
            ->collection('actions')
            ->newDocument();

        $auditReference = $this->firestore
            ->collection('audit_logs')
            ->document($actionReference->id());

        // Crear una colision controlada.
        $auditReference->create([
            'resourceId' => $id,
            'testMarker' => 'existing-audit',
        ]);

        $auditBefore = $auditReference
            ->snapshot()
            ->data();

        $exception = null;

        try {
            $this->firestore->runTransaction(
                function (Transaction $transaction) use (
                    $reference,
                    $actionReference,
                    $auditReference,
                    $id
                ): void {
                    $transaction->snapshot(
                        $reference
                    );

                    $transaction->update(
                        $reference,
                        [
                            [
                                'path' => 'status',
                                'value' => 'resolved',
                            ],
                        ]
                    );

                    $transaction->create(
                        $actionReference,
                        [
                            'supportRequestId' => $id,
                            'note' =>
                                'Accion que no debe persistir.',
                        ]
                    );

                    // Este documento ya existe.
                    // La transaccion completa debe fallar.
                    $transaction->create(
                        $auditReference,
                        [
                            'resourceId' => $id,
                            'testMarker' => 'unexpected',
                        ]
                    );
                },
                [
                    'maxRetries' => 1,
                ]
            );

        } catch (\Throwable $error) {
            $exception = $error;
        }

        $this->assertNotNull(
            $exception,
            'La transaccion debio fallar.'
        );

        $this->assertEquals(
            $before,
            $reference->snapshot()->data()
        );

        $this->assertFalse(
            $actionReference
                ->snapshot()
                ->exists()
        );

        $this->assertEquals(
            $auditBefore,
            $auditReference->snapshot()->data()
        );
    }

    /**
     * El controlador debe verificar el permiso nuevamente
     * aunque la solicitud ya tenga atributos administrativos.
     */
    public function test_stale_admin_permissions_are_rejected(): void
    {
        $id = $this->createSupportRequest(
            'pending'
        );

        $adminId = $this->adminIds[0];

        $reference = $this->firestore
            ->collection('users')
            ->document($adminId);

        $profile = $reference
            ->snapshot()
            ->data();

        $request = Request::create(
            '/api/admin/support/requests/' .
                $id . '/actions',
            'POST',
            [
                'status' => 'in_progress',
                'note' =>
                    'Se solicita iniciar la atencion.',
            ]
        );

        $request->attributes->set(
            'firebase_uid',
            $adminId
        );

        $request->attributes->set(
            'firebase_role',
            'admin'
        );

        $request->attributes->set(
            'firebase_profile',
            $profile
        );

        // El permiso cambia despues de autenticar.
        $reference->update([
            [
                'path' => 'status',
                'value' => 'suspended',
            ],
        ]);

        $before = $this->supportData($id);

        $response = (
            new AdminSupportActionController()
        )->store(
            $request,
            $id,
            $this->firestore
        );

        $this->assertSame(
            403,
            $response->getStatusCode()
        );

        $this->assertEquals(
            $before,
            $this->supportData($id)
        );

        $this->assertMatchingAudits(
            $id,
            0
        );
    }

    /**
     * Eliminar solamente los documentos temporales.
     */
    protected function tearDown(): void
    {
        try {
            if (isset($this->firestore)) {
                foreach (
                    $this->supportIds as $id
                ) {
                    $reference =
                        $this->supportReference($id);

                    $actions = $reference
                        ->collection('actions')
                        ->documents();

                    foreach ($actions as $action) {
                        if ($action->exists()) {
                            $action->reference()
                                ->delete();
                        }
                    }

                    $audits = $this->firestore
                        ->collection('audit_logs')
                        ->where(
                            'resourceId',
                            '=',
                            $id
                        )
                        ->documents();

                    foreach ($audits as $audit) {
                        if ($audit->exists()) {
                            $audit->reference()
                                ->delete();
                        }
                    }

                    $reference->delete();
                }

                foreach (
                    array_reverse($this->documents)
                    as $document
                ) {
                    $document->delete();
                }
            }

        } finally {
            try {
                foreach (
                    $this->barriers as $directory
                ) {
                    foreach ([
                        'ready-1',
                        'ready-2',
                        'start',
                    ] as $filename) {
                        $file = $directory .
                            DIRECTORY_SEPARATOR .
                            $filename;

                        if (is_file($file)) {
                            unlink($file);
                        }
                    }

                    if (is_dir($directory)) {
                        rmdir($directory);
                    }
                }
            } finally {
                parent::tearDown();
            }
        }
    }
}