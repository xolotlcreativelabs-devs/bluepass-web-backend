<?php

namespace Tests\Feature;

use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\CollectionReference;
use Google\Cloud\Firestore\DocumentReference;
use Google\Cloud\Firestore\DocumentSnapshot;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use Kreait\Firebase\Auth\UserRecord;
use Kreait\Firebase\Contract\Auth;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\UnencryptedToken;
use Mockery;
use Tests\TestCase;

class EventStatusControllerTest extends TestCase
{
    use \Tests\Support\MocksCommercialPublication;
    use \Tests\Support\MocksSellerNotifications;
    /**
     * Publicar un evento que está en borrador.
     */
    public function test_seller_can_publish_draft_event(): void
    {
        $this->mockSeller();
        $this->mockEvent('draft', 'published');

        $this->withToken('token-ficticio')
            ->patchJson('/api/events/evento-prueba/status', [
                'status' => 'published',
            ])
            ->assertStatus(200)
            ->assertJsonPath(
                'message',
                'Evento publicado correctamente.'
            )
            ->assertJsonPath('event.id', 'evento-prueba')
            ->assertJsonPath('event.status', 'published');
    }

    /**
     * Despublicar un evento publicado.
     */
    public function test_seller_can_unpublish_event(): void
    {
        $this->mockSeller();
        $this->mockEvent('published', 'unpublished');

        $this->withToken('token-ficticio')
            ->patchJson('/api/events/evento-prueba/status', [
                'status' => 'unpublished',
            ])
            ->assertStatus(200)
            ->assertJsonPath(
                'message',
                'Evento despublicado correctamente.'
            )
            ->assertJsonPath('event.status', 'unpublished');
    }

    /**
     * Permitir despublicar aunque falten las fechas.
     */
    public function test_seller_can_unpublish_event_without_dates(): void
    {
        $this->mockSeller();
        $this->mockEvent('published', 'unpublished', false);

        $this->withToken('token-ficticio')
            ->patchJson('/api/events/evento-prueba/status', [
                'status' => 'unpublished',
            ])
            ->assertStatus(200)
            ->assertJsonPath(
                'message',
                'Evento despublicado correctamente.'
            )
            ->assertJsonPath('event.status', 'unpublished');
    }

    /**
     * Volver a publicar un evento despublicado.
     */
    public function test_seller_can_republish_event(): void
    {
        $this->mockSeller();
        $this->mockEvent('unpublished', 'published');

        $this->withToken('token-ficticio')
            ->patchJson('/api/events/evento-prueba/status', [
                'status' => 'published',
            ])
            ->assertStatus(200)
            ->assertJsonPath('event.status', 'published');
    }

    /**
     * Impedir publicar dos veces un evento.
     */
    public function test_event_rejects_same_status(): void
    {
        $this->mockSeller();
        $this->mockEvent('published', null);

        $this->withToken('token-ficticio')
            ->patchJson('/api/events/evento-prueba/status', [
                'status' => 'published',
            ])
            ->assertStatus(409)
            ->assertJsonPath(
                'message',
                'El evento ya tiene ese estado.'
            );
    }

    /**
     * Impedir despublicar un borrador.
     */
    public function test_draft_cannot_be_unpublished(): void
    {
        $this->mockSeller();
        $this->mockEvent('draft', null);

        $this->withToken('token-ficticio')
            ->patchJson('/api/events/evento-prueba/status', [
                'status' => 'unpublished',
            ])
            ->assertStatus(422)
            ->assertJsonPath(
                'message',
                'No se permite este cambio de estado.'
            );
    }

    /**
     * Rechazar solicitudes sin autenticación.
     */
    public function test_status_requires_authentication(): void
    {
        $this->patchJson(
            '/api/events/evento-prueba/status',
            ['status' => 'published']
        )->assertStatus(401);
    }

    /**
     * Simular autenticación de un vendedor activo.
     */
    private function mockSeller(): void
    {
        $uid = 'firebase-uid-prueba';

        $token = Mockery::mock(UnencryptedToken::class);

        $token->shouldReceive('claims')
            ->once()
            ->andReturn(new DataSet([
                'sub' => $uid,
                'auth_time' => time() - 60,
            ], ''));

        $user = UserRecord::fromResponseData([
            'localId' => $uid,
            'email' => 'vendedor@ejemplo.com',
            'emailVerified' => true,
            'disabled' => false,
            'createdAt' => '2026-11-12T12:00:00Z',
        ]);

        $auth = Mockery::mock(Auth::class);

        $auth->shouldReceive('verifyIdToken')
            ->once()
            ->with('token-ficticio', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->once()
            ->with($uid)
            ->andReturn($user);

        $this->app->instance(Auth::class, $auth);

        $profileSnapshot = Mockery::mock(
            DocumentSnapshot::class
        );

        $profileSnapshot->shouldReceive('exists')
            ->once()
            ->andReturn(true);

        $profileSnapshot->shouldReceive('data')
            ->once()
            ->andReturn([
                'name' => 'Vendedor de prueba',
                'email' => 'vendedor@ejemplo.com',
                'role' => 'seller',
                'status' => 'active',
                'authSubject' => $uid,
            ]);

        $userDocument = Mockery::mock(
            DocumentReference::class
        );

        $userDocument->shouldReceive('snapshot')
            ->once()
            ->andReturn($profileSnapshot);

        $users = Mockery::mock(
            CollectionReference::class
        );

        $users->shouldReceive('document')
            ->once()
            ->with($uid)
            ->andReturn($userDocument);

        $firestore = Mockery::mock(
            FirestoreClient::class
        );

        $firestore->shouldReceive('collection')
            ->once()
            ->with('users')
            ->andReturn($users);

        $this->app->instance(
            FirestoreClient::class,
            $firestore
        );
    }

    /**
     * Simular un evento y su transacción de cambio de estado.
     */
    private function mockEvent(
        string $currentStatus,
        ?string $newStatus,
        bool $withDates = true
    ): void {
        $firestore = $this->app->make(
            FirestoreClient::class
        );

        // Incluir fechas y zona horaria válidas.
        $event = [
            'sellerId' => 'firebase-uid-prueba',
            'status' => $currentStatus,
            'name' => 'Evento de prueba',
            'description' => 'Descripción completa del evento.',
            'category' => 'Música',
            'venue' => 'Auditorio de prueba',
            'imageUrl' => 'https://example.com/event-cover.png',
            'timezone' => 'America/Mexico_City',
            'date' => new Timestamp(
                new DateTimeImmutable('2026-12-10T18:00:00-06:00')
            ),
            'endAt' => new Timestamp(
                new DateTimeImmutable('2026-12-10T22:00:00-06:00')
            ),
        ];

        if (!$withDates) {
            $event['date'] = null;
            $event['endAt'] = null;
        }

        $snapshot = Mockery::mock(
            DocumentSnapshot::class
        );

        $snapshot->shouldReceive('exists')
            ->once()
            ->andReturn(true);

        $snapshot->shouldReceive('data')
            ->once()
            ->andReturn($event);

        $document = Mockery::mock(
            DocumentReference::class
        );

        // El ID se utiliza en auditoría y en la respuesta.
        if ($newStatus !== null) {
            $document->shouldReceive('id')
                ->times(in_array($newStatus, ['published', 'cancelled'], true) ? 4 : 3)
                ->andReturn('evento-prueba');
        }

        // Las escrituras deben realizarse dentro de la transacción.
        $document->shouldNotReceive('update');

        $events = Mockery::mock(
            CollectionReference::class
        );

        $events->shouldReceive('document')
            ->once()
            ->with('evento-prueba')
            ->andReturn($document);

        $firestore->shouldReceive('collection')
            ->once()
            ->with('events')
            ->andReturn($events);

        $transaction = Mockery::mock(
            Transaction::class
        );

        if (
            in_array(
                $newStatus,
                ['unpublished', 'cancelled'],
                true
            )
        ) {
            $this->mockMissingCommercialInventory(
                $document,
                $transaction
            );
        }

        if ($newStatus === 'published') {
            $this->mockCommercialPublicationDocuments(
                $document,
                $transaction
            );

            $ticketTypes = Mockery::mock(
                CollectionReference::class
            );

            $query = Mockery::mock(
                \Google\Cloud\Firestore\Query::class
            );

            $ticketSnapshot = Mockery::mock(
                DocumentSnapshot::class
            );

            $ticketSnapshot->shouldReceive('exists')
                ->once()
                ->andReturn(true);

            $ticketSnapshot->shouldReceive('data')
                ->once()
                ->andReturn([
                    'status' => 'active',
                    'capacity' => 100,
                    'sold' => 0,
                    'reserved' => 0,
                ]);

            $document->shouldReceive('collection')
                ->once()
                ->with('ticketTypes')
                ->andReturn($ticketTypes);

            $ticketTypes->shouldReceive('where')
                ->once()
                ->with('status', '=', 'active')
                ->andReturn($query);

            $transaction->shouldReceive('runQuery')
                ->once()
                ->with($query)
                ->andReturn(
                    new \Google\Cloud\Firestore\QuerySnapshot(
                        $query,
                        [$ticketSnapshot]
                    )
                );
        }

        $transaction->shouldReceive('snapshot')
            ->once()
            ->with($document)
            ->andReturn($snapshot);

        if ($newStatus !== null) {
            // Preparar el documento del historial.
            $auditDocument = Mockery::mock(
                DocumentReference::class
            );

            $auditCollection = Mockery::mock(
                CollectionReference::class
            );

            $this->mockSellerNotification(
                $firestore,
                $transaction,
                $auditDocument,
                'firebase-uid-prueba',
                $newStatus
            );

            $auditCollection->shouldReceive('newDocument')
                ->once()
                ->andReturn($auditDocument);

            $firestore->shouldReceive('collection')
                ->once()
                ->with('audit_logs')
                ->andReturn($auditCollection);

            // Comprobar el estado y la fecha de modificación.
            $transaction->shouldReceive('update')
                ->once()
                ->with(
                    $document,
                    Mockery::on(
                        function ($updates) use ($newStatus) {
                            if (!is_array($updates)) {
                                return false;
                            }

                            $fields = [];

                            foreach ($updates as $update) {
                                if (
                                    !is_array($update) ||
                                    !isset($update['path']) ||
                                    !array_key_exists('value', $update)
                                ) {
                                    return false;
                                }

                                $fields[$update['path']] = $update['value'];
                            }

                            return count($fields) === 2
                                && ($fields['status'] ?? null) === $newStatus
                                && isset($fields['updatedAt']);
                        }
                    )
                );

            // Verificar la auditoría dentro de la transacción.
            $transaction->shouldReceive('create')
                ->once()
                ->with(
                    $auditDocument,
                    Mockery::on(
                        function ($data) use ($newStatus) {
                            if (!is_array($data)) {
                                return false;
                            }

                            return count($data) === 9
                                && ($data['result'] ?? null) === 'success'
                                && ($data['schemaVersion'] ?? null) === 1
                                && ($data['action'] ?? null) === $newStatus
                                && ($data['resourceType'] ?? null) === 'events'
                                && ($data['resourceId'] ?? null)
                                    === 'evento-prueba'
                                && ($data['actorId'] ?? null)
                                    === 'firebase-uid-prueba'
                                && ($data['actorRole'] ?? null) === 'seller'
                                && ($data['changedFields'] ?? null)
                                    === ['status']
                                && isset($data['createdAt']);
                        }
                    )
                );

        } else {
            // No registrar cambios ni auditoría cuando se rechaza.
            $transaction->shouldNotReceive('update');
            $transaction->shouldNotReceive('create');

            $firestore->shouldNotReceive('collection')
                ->with('audit_logs');

            $firestore->shouldNotReceive('collection')
                ->with('seller_notifications');
        }

        $firestore->shouldReceive('runTransaction')
            ->once()
            ->with(Mockery::type('callable'))
            ->andReturnUsing(
                function ($callback) use ($transaction) {
                    return $callback($transaction);
                }
            );
    }
}
