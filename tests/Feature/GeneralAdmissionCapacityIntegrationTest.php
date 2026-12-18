<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\EventTicketManagementController;
use App\Http\Controllers\Api\SellerTicketTypeUpdateController;
use App\Services\EventAccessSetupService;
use App\Services\EventPublicationValidator;
use App\Services\FirestoreProtectedTransactionRunner;
use DateTimeImmutable;
use DateTimeZone;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use Illuminate\Http\Request;
use Tests\TestCase;

class GeneralAdmissionCapacityIntegrationTest extends TestCase
{
    public function test_general_admission_capacity_and_ticket_updates(): void
    {
        if (
            !app()->environment('testing') ||
            getenv('FIRESTORE_EMULATOR_HOST') !== '127.0.0.1:8080' ||
            getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-bluepass-hu04'
        ) {
            $this->markTestSkipped(
                'Esta prueba requiere el emulador local de BluePass.'
            );
        }

        $firestore = app(FirestoreClient::class);

        $suffix = bin2hex(random_bytes(8));

        $sellerId = 'capacity_seller_' . $suffix;
        $eventId = 'capacity_event_' . $suffix;

        $sellerRef = $firestore
            ->collection('users')
            ->document($sellerId);

        $foreignId = 'foreign_seller_' . $suffix;

        $foreignRef = $firestore
            ->collection('users')
            ->document($foreignId);

        $eventRef = $firestore
            ->collection('events')
            ->document($eventId);

        $zone = new DateTimeZone('America/Mexico_City');

        $now = new DateTimeImmutable('now', $zone);

        $eventStart = $now->modify('+7 days');

        $event = [
            'sellerId' => $sellerId,
            'status' => 'draft',
            'name' => 'Evento de prueba de capacidad',
            'description' => 'Evento temporal de pruebas automatizadas.',
            'category' => 'Musica',
            'venue' => 'Recinto de prueba',
            'imageUrl' => 'https://example.test/cover.png',
            'timezone' => 'America/Mexico_City',
            'date' => new Timestamp($eventStart),
            'endAt' => new Timestamp(
                $eventStart->modify('+3 hours')
            ),
        ];

        try {

            $sellerRef->set([
                'authSubject' => $sellerId,
                'role' => 'seller',
                'status' => 'active',
            ]);

            $foreignRef->set([
                'authSubject' => $foreignId,
                'role' => 'seller',
                'status' => 'active',
            ]);

            $eventRef->set($event);

            $setupService = app(EventAccessSetupService::class);

            $setup = $setupService->save(
                $firestore,
                $sellerId,
                $eventId,
                [
                    'revision' => 0,
                    'mode' => 'general',
                    'layout' => 'none',
                    'mapRevision' => null,
                    'capacityLimit' => 100,
                ]
            );

            $this->assertSame(200, $setup['code']);
            $this->assertSame(
                100,
                $setup['setup']['capacityLimit']
            );

            $restored = $setupService->show(
                $firestore,
                $sellerId,
                $eventId
            );

            $this->assertSame(
                100,
                $restored['setup']['capacityLimit']
            );

            $create = function (
                string $name,
                int $capacity
            ) use (
                $firestore,
                $sellerId,
                $eventId,
                $now
            ) {
                $request = Request::create(
                    '/api/events/' . $eventId . '/ticket-types',
                    'POST',
                    [
                        'name' => $name,
                        'category' => 'general',
                        'price' => 10000,
                        'capacity' => $capacity,
                        'saleStartAt' =>
                            $now->modify('-1 hour')->format(DATE_ATOM),
                        'saleEndAt' =>
                            $now->modify('+3 days')->format(DATE_ATOM),
                    ]
                );

                $request->attributes->set(
                    'firebase_uid',
                    $sellerId
                );

                $request->attributes->set(
                    'firebase_role',
                    'seller'
                );

                return app(
                    EventTicketManagementController::class
                )->store(
                    $request,
                    $eventId,
                    $firestore
                );
            };

            $update = function (
                string $ticketId,
                array $changes,
                ?string $actorId = null,
                string $actorRole = 'seller'
            ) use (
                $firestore,
                $sellerId,
                $eventId
            ) {
                $request = Request::create(
                    '/api/events/' . $eventId .
                        '/ticket-types/' . $ticketId,
                    'PATCH',
                    $changes
                );

                $request->attributes->set(
                    'firebase_uid',
                    $actorId ?? $sellerId
                );

                $request->attributes->set(
                    'firebase_role',
                    $actorRole
                );

                return app(
                    SellerTicketTypeUpdateController::class
                )->update(
                    $request,
                    $eventId,
                    $ticketId,
                    $firestore
                );
            };

            // Crear 70 lugares.
            $first = $create('General', 70);

            $this->assertSame(
                201,
                $first->getStatusCode(),
                $first->getContent()
            );

            $firstId = $first->getData(true)['ticketType']['id'];

            // La capacidad incompleta impide publicar.
            $review = FirestoreProtectedTransactionRunner::run(
                $firestore,
                function (Transaction $transaction) use (
                    $eventRef,
                    $event
                ) {
                    return app(
                        EventPublicationValidator::class
                    )->validate(
                        $transaction,
                        $eventRef,
                        $event
                    );
                }
            );

            $this->assertFalse($review['valid']);
            $this->assertArrayHasKey(
                'capacityLimit',
                $review['errors']
            );

            // Rechazar 40 lugares adicionales.
            $exceeded = $create('Excedente', 40);

            $this->assertSame(
                422,
                $exceeded->getStatusCode(),
                $exceeded->getContent()
            );

            // Completar exactamente los 100 lugares.
            $second = $create('VIP', 30);

            $this->assertSame(
                201,
                $second->getStatusCode(),
                $second->getContent()
            );

            $secondId = $second->getData(true)['ticketType']['id'];

            // No permitir un boleto adicional.
            $extra = $create('Adicional', 1);

            $this->assertSame(
                422,
                $extra->getStatusCode(),
                $extra->getContent()
            );

            // No aumentar un cupo por encima del limite.
            $increase = $update(
                $secondId,
                ['capacity' => 31]
            );

            $this->assertSame(
                422,
                $increase->getStatusCode(),
                $increase->getContent()
            );

            // Modificar precios y periodos de un borrador.
            $edited = $update(
                $firstId,
                [
                    'price' => 15000,
                    'saleStartAt' =>
                        $now->modify('-30 minutes')->format(DATE_ATOM),
                    'saleEndAt' =>
                        $now->modify('+4 days')->format(DATE_ATOM),
                ]
            );

            $this->assertSame(
                200,
                $edited->getStatusCode(),
                $edited->getContent()
            );

            $ticketRef = $eventRef
                ->collection('ticketTypes')
                ->document($firstId);

            $stored = $ticketRef->snapshot()->data();

            $this->assertSame(15000, $stored['price']);
            $this->assertSame(70, $stored['capacity']);

            // Actualizacion autorizada del cupo.
            $reduced = $update(
                $firstId,
                ['capacity' => 69]
            );

            $this->assertSame(
                200,
                $reduced->getStatusCode(),
                $reduced->getContent()
            );

            $updated = $ticketRef->snapshot()->data();

            $this->assertSame(69, $updated['capacity']);
            $this->assertSame(0, $updated['reserved']);
            $this->assertSame(0, $updated['sold']);

            // Un vendedor ajeno no puede modificar el inventario.
            $foreign = $update(
                $firstId,
                ['capacity' => 68],
                $foreignId
            );

            $this->assertSame(404, $foreign->getStatusCode());

            // Un comprador tampoco tiene permisos.
            $customer = $update(
                $firstId,
                ['capacity' => 68],
                $sellerId,
                'customer'
            );

            $this->assertSame(403, $customer->getStatusCode());

            $this->assertSame(
                69,
                $ticketRef->snapshot()->data()['capacity']
            );

            // Restaurar el cupo original.
            $restoredCapacity = $update(
                $firstId,
                ['capacity' => 70]
            );

            $this->assertSame(
                200,
                $restoredCapacity->getStatusCode()
            );

            // Rechazar un cierre posterior al evento.
            $invalid = $update(
                $firstId,
                [
                    'saleStartAt' =>
                        $now->format(DATE_ATOM),
                    'saleEndAt' =>
                        $now->modify('+10 days')->format(DATE_ATOM),
                ]
            );

            $this->assertSame(
                422,
                $invalid->getStatusCode()
            );

            // Simular una reserva exclusivamente en el emulador.
            $ticketRef->update([
                [
                    'path' => 'reserved',
                    'value' => 1,
                ],
            ]);

            $protected = $update(
                $firstId,
                ['price' => 20000]
            );

            $this->assertSame(
                409,
                $protected->getStatusCode()
            );

            $this->assertSame(
                15000,
                $ticketRef->snapshot()->data()['price']
            );

        } finally {

            foreach (
                $eventRef->collection('ticketTypes')->documents()
                as $snapshot
            ) {
                $snapshot->reference()->delete();
            }

            $eventRef
                ->collection('setup')
                ->document('draft')
                ->delete();

            foreach (
                $firestore
                    ->collection('audit_logs')
                    ->where('eventId', '=', $eventId)
                    ->documents()
                as $snapshot
            ) {
                $snapshot->reference()->delete();
            }

            $eventRef->delete();
            $sellerRef->delete();
            $foreignRef->delete();
        }
    }
}