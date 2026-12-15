<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\FirestoreBatchReadService;
use Google\Cloud\Firestore\DocumentReference;
use Google\Cloud\Firestore\DocumentSnapshot;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use InvalidArgumentException;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class FirestoreBatchReadServiceTest extends TestCase
{
    public function test_empty_references_do_not_request_firestore(): void
    {
        $transaction = Mockery::mock(Transaction::class);

        $transaction->shouldNotReceive('documents');

        $result = (new FirestoreBatchReadService())
            ->transaction($transaction, []);

        $this->assertSame([], $result);
    }

    public function test_documents_are_mapped_by_path_not_order(): void
    {
        $user = $this->reference('users/buyer');

        $event = $this->reference('events/event');

        $userSnapshot = $this->snapshot($user);

        $eventSnapshot = $this->snapshot($event);

        $transaction = Mockery::mock(Transaction::class);

        $transaction->shouldReceive('documents')
            ->once()
            ->with([$user, $event])
            ->andReturn([
                $eventSnapshot,
                $userSnapshot,
            ]);

        $result = (new FirestoreBatchReadService())
            ->transaction($transaction, [
                'user' => $user,
                'event' => $event,
            ]);

        $this->assertSame(
            $userSnapshot,
            $result['user']
        );

        $this->assertSame(
            $eventSnapshot,
            $result['event']
        );
    }

    public function test_duplicate_references_are_requested_once(): void
    {
        $reference = $this->reference('users/buyer');

        $snapshot = $this->snapshot($reference);

        $transaction = Mockery::mock(Transaction::class);

        $transaction->shouldReceive('documents')
            ->once()
            ->with([$reference])
            ->andReturn([$snapshot]);

        $result = (new FirestoreBatchReadService())
            ->transaction($transaction, [
                'first' => $reference,
                'second' => $reference,
            ]);

        $this->assertSame(
            $snapshot,
            $result['first']
        );

        $this->assertSame(
            $snapshot,
            $result['second']
        );
    }

    public function test_missing_document_snapshot_is_preserved(): void
    {
        $reference = $this->reference('users/missing');

        $snapshot = $this->snapshot($reference, false);

        $transaction = Mockery::mock(Transaction::class);

        $transaction->shouldReceive('documents')
            ->once()
            ->andReturn([$snapshot]);

        $result = (new FirestoreBatchReadService())
            ->transaction($transaction, [
                'user' => $reference,
            ]);

        $this->assertFalse(
            $result['user']->exists()
        );
    }

    public function test_incomplete_response_is_rejected(): void
    {
        $reference = $this->reference('users/buyer');

        $transaction = Mockery::mock(Transaction::class);

        $transaction->shouldReceive('documents')
            ->once()
            ->andReturn([]);

        $this->expectException(RuntimeException::class);

        (new FirestoreBatchReadService())
            ->transaction($transaction, [
                'user' => $reference,
            ]);
    }

    public function test_unrequested_document_is_rejected(): void
    {
        $reference = $this->reference('users/buyer');

        $unexpected = $this->reference('users/another');

        $snapshot = $this->snapshot($unexpected);

        $transaction = Mockery::mock(Transaction::class);

        $transaction->shouldReceive('documents')
            ->once()
            ->andReturn([$snapshot]);

        $this->expectException(RuntimeException::class);

        (new FirestoreBatchReadService())
            ->transaction($transaction, [
                'user' => $reference,
            ]);
    }

    public function test_invalid_reference_is_rejected(): void
    {
        $transaction = Mockery::mock(Transaction::class);

        $transaction->shouldNotReceive('documents');

        $this->expectException(
            InvalidArgumentException::class
        );

        (new FirestoreBatchReadService())
            ->transaction($transaction, [
                'invalid' => 'users/buyer',
            ]);
    }

    public function test_document_limit_is_enforced(): void
    {
        $transaction = Mockery::mock(Transaction::class);

        $transaction->shouldNotReceive('documents');

        $this->expectException(
            InvalidArgumentException::class
        );

        (new FirestoreBatchReadService())
            ->transaction(
                $transaction,
                array_fill(0, 101, null)
            );
    }

    public function test_non_transactional_reads_are_supported(): void
    {
        $reference = $this->reference('orders/order');

        $snapshot = $this->snapshot($reference);

        $firestore = Mockery::mock(
            FirestoreClient::class
        );

        $firestore->shouldReceive('documents')
            ->once()
            ->with([$reference])
            ->andReturn([$snapshot]);

        $result = (new FirestoreBatchReadService())
            ->query($firestore, [
                'order' => $reference,
            ]);

        $this->assertSame(
            $snapshot,
            $result['order']
        );
    }

    public function test_firestore_errors_are_not_suppressed(): void
    {
        $reference = $this->reference('users/buyer');

        $transaction = Mockery::mock(Transaction::class);

        $transaction->shouldReceive('documents')
            ->once()
            ->andThrow(
                new RuntimeException('Firestore unavailable')
            );

        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage(
            'Firestore unavailable'
        );

        (new FirestoreBatchReadService())
            ->transaction($transaction, [
                'user' => $reference,
            ]);
    }

    private function reference(
        string $path
    ): DocumentReference {
        $reference = Mockery::mock(
            DocumentReference::class
        );

        $reference->shouldReceive('path')
            ->andReturn($path);

        return $reference;
    }

    private function snapshot(
        DocumentReference $reference,
        bool $exists = true
    ): DocumentSnapshot {
        $snapshot = Mockery::mock(
            DocumentSnapshot::class
        );

        $snapshot->shouldReceive('reference')
            ->andReturn($reference);

        $snapshot->shouldReceive('exists')
            ->andReturn($exists);

        return $snapshot;
    }
}