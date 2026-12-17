<?php

declare(strict_types=1);

namespace App\Services;

use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;

final class FirestoreProtectedTransactionRunner
{
    public static function run(
        FirestoreClient $firestore,
        callable $callback,
        array $options = []
    ): mixed {
        $guard = app(
            FirestoreAtomicTransactionGuard::class
        );

        $protectedCallback = static function (
            Transaction $transaction
        ) use ($guard, $callback): mixed {
            $guard->protect($transaction);

            return $callback($transaction);
        };

        if (func_num_args() === 2) {
            return $firestore->runTransaction(
                $protectedCallback
            );
        }

        return $firestore->runTransaction(
            $protectedCallback,
            $options
        );
    }
}