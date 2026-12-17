<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Services\FirestoreAtomicTransactionGuard;
use Google\Cloud\Firestore\Transaction;
use Mockery\MockInterface;

final class TestingFirestoreAtomicTransactionGuard
    extends FirestoreAtomicTransactionGuard
{
    public function protect(Transaction $transaction): void
    {
        // Mock transactions do not contain a real SDK writer.
        // Their read/write behavior is verified by Mockery.

        if ($transaction instanceof MockInterface) {
            return;
        }

        // Real emulator transactions must always retain
        // the actual atomicity protection.

        parent::protect($transaction);
    }
}