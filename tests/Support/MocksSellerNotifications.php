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
        $auditDocument->shouldReceive('id')
            ->once()
            ->andReturn('audit-prueba');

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
}