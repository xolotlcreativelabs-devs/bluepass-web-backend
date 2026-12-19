<?php

namespace Tests\Support;

use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\CollectionReference;
use Google\Cloud\Firestore\DocumentReference;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use Mockery;

trait MocksSellerNotifications
{
    protected function mockSellerNotification(
        FirestoreClient $firestore,
        Transaction $transaction,
        DocumentReference $auditDocument,
        string $sellerId,
        string $status
    ): void {
        $notifyAdmin = in_array(
            $status,
            ['published', 'cancelled'],
            true
        );

        $auditDocument->shouldReceive('id')
            ->times($notifyAdmin ? 2 : 1)
            ->andReturn('audit-prueba');

        if ($notifyAdmin) {
            $this->mockAdminEventNotification(
                $firestore,
                $transaction,
                $status
            );
        }

        $collection = Mockery::mock(CollectionReference::class);
        $owner = Mockery::mock(DocumentReference::class);
        $items = Mockery::mock(CollectionReference::class);
        $notification = Mockery::mock(DocumentReference::class);

        $firestore->shouldReceive('collection')
            ->once()
            ->with('seller_notifications')
            ->andReturn($collection);

        $collection->shouldReceive('document')
            ->once()
            ->with($sellerId)
            ->andReturn($owner);

        $owner->shouldReceive('collection')
            ->once()
            ->with('items')
            ->andReturn($items);

        $id = hash(
            'sha256',
            'event_' . $status . ':audit-prueba'
        );

        $items->shouldReceive('document')
            ->once()
            ->with($id)
            ->andReturn($notification);

        $titles = [
            'published' => 'Evento publicado',
            'unpublished' => 'Evento despublicado',
            'cancelled' => 'Evento cancelado',
        ];

        $transaction->shouldReceive('create')
            ->once()
            ->with(
                $notification,
                Mockery::on(function ($data) use (
                    $sellerId,
                    $status,
                    $titles
                ) {
                    return is_array($data)
                        && ($data['userId'] ?? null) === $sellerId
                        && ($data['type'] ?? null) === 'event_' . $status
                        && ($data['title'] ?? null) === $titles[$status]
                        && !empty($data['titleEn'])
                        && !empty($data['message'])
                        && !empty($data['messageEn'])
                        && ($data['channel'] ?? null) === 'in_app'
                        && ($data['status'] ?? null) === 'unread'
                        && ($data['references']['eventId'] ?? null) === 'evento-prueba'
                        && ($data['createdAt'] ?? null) instanceof Timestamp
                        && array_key_exists('readAt', $data)
                        && $data['readAt'] === null;
                })
            );
    }

    protected function mockAdminEventNotification(
        FirestoreClient $firestore,
        Transaction $transaction,
        string $status
    ): void {
        $users = Mockery::mock(CollectionReference::class);

        $roleQuery = Mockery::mock(
            \Google\Cloud\Firestore\Query::class
        );

        $activeQuery = Mockery::mock(
            \Google\Cloud\Firestore\Query::class
        );

        $admin = Mockery::mock(
            \Google\Cloud\Firestore\DocumentSnapshot::class
        );

        $firestore->shouldReceive('collection')
            ->once()
            ->with('users')
            ->andReturn($users);

        $users->shouldReceive('where')
            ->once()
            ->with('role', '=', 'admin')
            ->andReturn($roleQuery);

        $roleQuery->shouldReceive('where')
            ->once()
            ->with('status', '=', 'active')
            ->andReturn($activeQuery);

        $admin->shouldReceive('exists')
            ->once()
            ->andReturn(true);

        $admin->shouldReceive('id')
            ->once()
            ->andReturn('admin-notification-test');

        $admin->shouldReceive('data')
            ->once()
            ->andReturn([
                'role' => 'admin',
                'status' => 'active',
                'authSubject' => 'admin-notification-test',
            ]);

        $transaction->shouldReceive('runQuery')
            ->once()
            ->with($activeQuery)
            ->andReturn(
                new \Google\Cloud\Firestore\QuerySnapshot(
                    $activeQuery,
                    [$admin]
                )
            );

        $collection = Mockery::mock(CollectionReference::class);
        $owner = Mockery::mock(DocumentReference::class);
        $items = Mockery::mock(CollectionReference::class);
        $notification = Mockery::mock(DocumentReference::class);

        $firestore->shouldReceive('collection')
            ->once()
            ->with('admin_notifications')
            ->andReturn($collection);

        $collection->shouldReceive('document')
            ->once()
            ->with('admin-notification-test')
            ->andReturn($owner);

        $owner->shouldReceive('collection')
            ->once()
            ->with('items')
            ->andReturn($items);

        $type = 'event_' . $status;

        $items->shouldReceive('document')
            ->once()
            ->with(hash('sha256', $type . ':audit-prueba'))
            ->andReturn($notification);

        $transaction->shouldReceive('create')
            ->once()
            ->with(
                $notification,
                Mockery::on(function ($data) use ($type) {
                    return is_array($data)
                        && ($data['userId'] ?? null)
                            === 'admin-notification-test'
                        && ($data['type'] ?? null) === $type
                        && ($data['status'] ?? null) === 'unread'
                        && ($data['channel'] ?? null) === 'in_app'
                        && ($data['references']['eventId'] ?? null)
                            === 'evento-prueba'
                        && !empty($data['title'])
                        && !empty($data['message'])
                        && ($data['createdAt'] ?? null) instanceof Timestamp
                        && array_key_exists('readAt', $data)
                        && $data['readAt'] === null;
                })
            );
    }
}