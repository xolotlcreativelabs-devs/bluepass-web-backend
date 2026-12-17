<?php

declare(strict_types=1);

namespace Tests\Support;

use Google\Cloud\Firestore\CollectionReference;
use Google\Cloud\Firestore\DocumentReference;
use Google\Cloud\Firestore\DocumentSnapshot;
use Google\Cloud\Firestore\Transaction;
use Mockery;

trait MocksCommercialPublication
{
    protected function mockMissingCommercialInventory(
        DocumentReference $eventDocument,
        Transaction $transaction
    ): void {
        $collection = Mockery::mock(
            CollectionReference::class
        );

        $reference = Mockery::mock(
            DocumentReference::class
        );

        $snapshot = Mockery::mock(
            DocumentSnapshot::class
        );

        $eventDocument->shouldReceive('collection')
            ->once()
            ->with('accessInventory')
            ->andReturn($collection);

        $collection->shouldReceive('document')
            ->once()
            ->with('current')
            ->andReturn($reference);

        $transaction->shouldReceive('snapshot')
            ->once()
            ->with($reference)
            ->andReturn($snapshot);

        $snapshot->shouldReceive('exists')
            ->once()
            ->andReturn(false);

        $snapshot->shouldNotReceive('data');
    }

    protected function mockCommercialPublicationDocuments(
        DocumentReference $eventDocument,
        Transaction $transaction,
        ?array $inventory = null,
        ?array $setup = null,
        ?array $configuration = null
    ): void {
        $documents = [
            [
                'collection' => 'accessInventory',
                'document' => 'current',
                'data' => $inventory,
            ],
            [
                'collection' => 'setup',
                'document' => 'draft',
                'data' => $setup,
            ],
            [
                'collection' => 'accessConfigurations',
                'document' => 'draft',
                'data' => $configuration,
            ],
        ];

        foreach ($documents as $definition) {
            $collection = Mockery::mock(
                CollectionReference::class
            );

            $reference = Mockery::mock(
                DocumentReference::class
            );

            $snapshot = Mockery::mock(
                DocumentSnapshot::class
            );

            $eventDocument->shouldReceive('collection')
                ->once()
                ->with($definition['collection'])
                ->andReturn($collection);

            $collection->shouldReceive('document')
                ->once()
                ->with($definition['document'])
                ->andReturn($reference);

            $transaction->shouldReceive('snapshot')
                ->once()
                ->with($reference)
                ->andReturn($snapshot);

            $snapshot->shouldReceive('exists')
                ->andReturn(
                    $definition['data'] !== null
                );

            if ($definition['data'] !== null) {
                $snapshot->shouldReceive('data')
                    ->andReturn($definition['data']);
            }
        }
    }
}