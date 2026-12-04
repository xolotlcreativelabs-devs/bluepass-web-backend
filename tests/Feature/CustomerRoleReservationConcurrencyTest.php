<?php

namespace Tests\Feature;

use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class CustomerRoleReservationConcurrencyTest extends TestCase
{
    private FirestoreClient $firestore;

    private array $documents = [];

    private string $adminId;

    private string $customerId;

    private string $sellerId;

    private string $eventId;

    protected function setUp(): void
    {
        parent::setUp();

        // Ejecutar exclusivamente en Firestore Emulator.
        if (
            getenv('FIRESTORE_EMULATOR_HOST')
                !== '127.0.0.1:8080' ||
            getenv('GOOGLE_CLOUD_PROJECT')
                !== 'demo-bluepass-hu04'
        ) {
            $this->fail(
                'Estas pruebas requieren Firestore Emulator.'
            );
        }

        $this->firestore = new FirestoreClient([
            'projectId' => 'demo-bluepass-hu04',
            'transport' => 'rest',
        ]);

        $this->adminId = $this->createUser('admin');

        $this->customerId = $this->createUser('customer');

        $this->sellerId = $this->createUser('seller');

        $this->eventId = 'role-reservation-event-' .
            bin2hex(random_bytes(8));

        $now = new DateTimeImmutable();

        $event = $this->firestore
            ->collection('events')
            ->document($this->eventId);

        $this->documents[] = $event;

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

        $types = [
            'vip' => [
                'capacity' => 2,
                'price' => 1500,
            ],
            'general' => [
                'capacity' => 3,
                'price' => 500,
            ],
        ];

        foreach ($types as $typeId => $data) {
            $reference = $event
                ->collection('ticketTypes')
                ->document($typeId);

            $this->documents[] = $reference;

            $reference->create([
                'name' => $typeId,
                'status' => 'active',
                'price' => $data['price'],
                'currency' => 'MXN',
                'capacity' => $data['capacity'],
                'sold' => 0,
                'reserved' => 0,
                'saleStartAt' => new Timestamp(
                    $now->modify('-1 hour')
                ),
                'saleEndAt' => new Timestamp(
                    $now->modify('+5 days')
                ),
                'createdAt' => new Timestamp($now),
                'updatedAt' => new Timestamp($now),
            ]);
        }
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->firestore)) {

                // Eliminar reservas creadas por esta prueba.
                if (isset($this->eventId)) {
                    $reservations = $this->firestore
                        ->collection('events')
                        ->document($this->eventId)
                        ->collection('reservations')
                        ->documents();

                    foreach ($reservations as $reservation) {
                        if ($reservation->exists()) {
                            $reservation
                                ->reference()
                                ->delete();
                        }
                    }
                }

                // Eliminar auditorias del administrador de prueba.
                if (isset($this->adminId)) {
                    $audits = $this->firestore
                        ->collection('audit_logs')
                        ->where(
                            'actorId',
                            '=',
                            $this->adminId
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
        $id = 'role-reservation-user-' .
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

    /**
     * Preparar el proceso de reserva.
     */
    private function reservationWorker(): Process
    {
        $process = new Process(
            [
                PHP_BINARY,
                base_path(
                    'tests/Support/MultiTicketReservationConcurrencyWorker.php'
                ),
                $this->eventId,
                $this->customerId,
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

        return $process;
    }

    /**
     * Preparar el proceso administrativo.
     */
    private function roleWorker(
        string $role
    ): Process {
        $process = new Process(
            [
                PHP_BINARY,
                base_path(
                    'tests/Support/AdminManagementConcurrencyWorker.php'
                ),
                'changeRole',
                $this->adminId,
                $this->customerId,
                $role,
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

        return $process;
    }

    /**
     * Leer el resultado de un proceso.
     */
    private function readProcess(
        Process $process
    ): array {
        $process->wait();

        $this->assertTrue(
            $process->isSuccessful(),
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

        return $result;
    }

    private function runTogether(
        string $role
    ): array {
        $reservation = $this->reservationWorker();

        $roleChange = $this->roleWorker($role);

        try {
            // Iniciar ambos procesos antes de esperarlos.
            $reservation->start();

            $roleChange->start();

            return [
                'reservation' =>
                    $this->readProcess($reservation),

                'roleChange' =>
                    $this->readProcess($roleChange),
            ];
        } finally {
            foreach ([
                $reservation,
                $roleChange,
            ] as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
        }
    }

    private function readCustomer(): array
    {
        return $this->firestore
            ->collection('users')
            ->document($this->customerId)
            ->snapshot()
            ->data();
    }

    private function readReservations(): array
    {
        $documents = $this->firestore
            ->collection('events')
            ->document($this->eventId)
            ->collection('reservations')
            ->documents();

        $reservations = [];

        foreach ($documents as $document) {
            if ($document->exists()) {
                $reservations[$document->id()] =
                    $document->data();
            }
        }

        return $reservations;
    }

    private function readAudits(): array
    {
        $documents = $this->firestore
            ->collection('audit_logs')
            ->where(
                'actorId',
                '=',
                $this->adminId
            )
            ->documents();

        $audits = [];

        foreach ($documents as $document) {
            if ($document->exists()) {
                $audits[] = $document->data();
            }
        }

        return $audits;
    }

    /**
     * Verificar la consistencia del inventario.
     */
    private function assertInventory(
        int $vipReserved,
        int $generalReserved
    ): void {
        $expected = [
            'vip' => [
                'capacity' => 2,
                'reserved' => $vipReserved,
            ],
            'general' => [
                'capacity' => 3,
                'reserved' => $generalReserved,
            ],
        ];

        foreach ($expected as $typeId => $values) {
            $snapshot = $this->firestore
                ->collection('events')
                ->document($this->eventId)
                ->collection('ticketTypes')
                ->document($typeId)
                ->snapshot();

            $this->assertTrue(
                $snapshot->exists()
            );

            $data = $snapshot->data();

            $this->assertSame(
                $values['capacity'],
                $data['capacity']
            );

            $this->assertSame(
                $values['reserved'],
                $data['reserved']
            );

            $this->assertSame(
                0,
                $data['sold']
            );

            $this->assertLessThanOrEqual(
                $data['capacity'],
                $data['sold'] + $data['reserved']
            );
        }
    }

    /**
     * Verificar una reserva completada.
     */
    private function assertReservationWon(
        array $reservation,
        array $roleChange
    ): void {
        $this->assertSame(
            201,
            $reservation['code']
        );

        $this->assertTrue(
            $reservation['success']
        );

        $this->assertSame(
            409,
            $roleChange['httpStatus']
        );

        $this->assertSame(
            'customer_has_associated_resources',
            $roleChange['body']['reason'] ?? null
        );

        $this->assertSame(
            'customer',
            $this->readCustomer()['role']
        );

        $reservations = $this->readReservations();

        $this->assertCount(1, $reservations);

        $reservationId = $reservation['reservationId'];

        $this->assertIsString($reservationId);

        $this->assertArrayHasKey(
            $reservationId,
            $reservations
        );

        $data = $reservations[$reservationId];

        $this->assertSame(
            $this->customerId,
            $data['userId']
        );

        $this->assertSame(
            'active',
            $data['status']
        );

        $this->assertSame(
            5,
            $data['quantity']
        );

        $this->assertCount(
            2,
            $data['items']
        );

        $this->assertInventory(2, 3);

        $this->assertCount(
            0,
            $this->readAudits()
        );
    }

    /**
     * Verificar un cambio de rol completado.
     */
    private function assertRoleChangeWon(
        string $role,
        array $reservation,
        array $roleChange
    ): void {
        $this->assertSame(
            403,
            $reservation['code']
        );

        $this->assertFalse(
            $reservation['success']
        );

        $this->assertSame(
            200,
            $roleChange['httpStatus']
        );

        $this->assertTrue(
            $roleChange['body']['changed']
        );

        $this->assertSame(
            $role,
            $this->readCustomer()['role']
        );

        $this->assertCount(
            0,
            $this->readReservations()
        );

        $this->assertInventory(0, 0);

        $audits = $this->readAudits();

        $this->assertCount(1, $audits);

        $this->assertSame(
            'updated',
            $audits[0]['action']
        );

        $this->assertSame(
            'users',
            $audits[0]['resourceType']
        );

        $this->assertSame(
            $this->customerId,
            $audits[0]['resourceId']
        );

        $this->assertSame(
            'customer',
            $audits[0]['previousValue']
        );

        $this->assertSame(
            $role,
            $audits[0]['newValue']
        );

        $this->assertSame(
            ['role'],
            $audits[0]['changedFields']
        );
    }

    /**
     * Verificar que las operaciones concurrentes
     * no produzcan resultados incompatibles.
     */
    private function assertConcurrentOperations(
        string $role
    ): void {
        $results = $this->runTogether($role);

        $reservation = $results['reservation'];

        $roleChange = $results['roleChange'];

        $diagnostic = json_encode(
            $results,
            JSON_PRETTY_PRINT |
            JSON_UNESCAPED_UNICODE |
            JSON_THROW_ON_ERROR
        );

        $this->assertNull(
            $reservation['errorClass'] ?? null,
            $diagnostic
        );

        $reservationWon =
            ($reservation['code'] ?? null) === 201;

        $roleChangeWon =
            ($roleChange['httpStatus'] ?? null) === 200 &&
            ($roleChange['body']['changed'] ?? null)
                === true;

        $this->assertTrue(
            $reservationWon !== $roleChangeWon,
            'Solo una operacion puede completarse. ' .
            $diagnostic
        );

        if ($reservationWon) {
            $this->assertReservationWon(
                $reservation,
                $roleChange
            );

            return;
        }

        $this->assertRoleChangeWon(
            $role,
            $reservation,
            $roleChange
        );
    }

    public function test_reservation_and_seller_role_change_are_consistent(): void
    {
        $this->assertConcurrentOperations(
            'seller'
        );
    }

    public function test_reservation_and_staff_role_change_are_consistent(): void
    {
        $this->assertConcurrentOperations(
            'staff'
        );
    }

    /**
     * Verificar primero una reserva completada.
     */
    public function test_completed_reservation_blocks_role_change(): void
    {
        $reservation = $this->reservationWorker();

        $reservation->start();

        $reservationResult =
            $this->readProcess($reservation);

        $this->assertSame(
            201,
            $reservationResult['code']
        );

        $roleChange = $this->roleWorker('seller');

        $roleChange->start();

        $roleResult = $this->readProcess(
            $roleChange
        );

        $this->assertReservationWon(
            $reservationResult,
            $roleResult
        );
    }

    /**
     * Verificar primero un cambio de rol completado.
     */
    public function test_completed_role_change_blocks_reservation(): void
    {
        $roleChange = $this->roleWorker('staff');

        $roleChange->start();

        $roleResult = $this->readProcess(
            $roleChange
        );

        $this->assertSame(
            200,
            $roleResult['httpStatus']
        );

        $reservation = $this->reservationWorker();

        $reservation->start();

        $reservationResult =
            $this->readProcess($reservation);

        $this->assertRoleChangeWon(
            'staff',
            $reservationResult,
            $roleResult
        );
    }
}