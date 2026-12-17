<?php

namespace App\Services;

use Google\Cloud\Core\Exception\AbortedException;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use InvalidArgumentException;

class FirestoreTransactionService
{
    private const MAX_ATTEMPTS = 4;

    private const BASE_DELAY = 100000;

    public function run(
        FirestoreClient $firestore,
        callable $callback,
        int $maxAttempts = self::MAX_ATTEMPTS
    ): mixed {
        if ($maxAttempts < 1 || $maxAttempts > 5) {
            throw new InvalidArgumentException(
                'Cantidad de intentos no valida.'
            );
        }

        $guard = new FirestoreAtomicTransactionGuard();

        for ($attempt = 1; ; $attempt++) {
            try {
                return $firestore->runTransaction(
                    function (Transaction $transaction) use (
                        $guard,
                        $callback
                    ): mixed {
                        $guard->protect($transaction);

                        return $callback($transaction);
                    },
                    [
                        'maxRetries' => 1,
                    ]
                );

            } catch (AbortedException $exception) {
                if ($attempt >= $maxAttempts) {
                    throw $exception;
                }

                $delay = self::BASE_DELAY *
                    (2 ** ($attempt - 1));

                $jitter = random_int(
                    0,
                    self::BASE_DELAY
                );

                usleep($delay + $jitter);
            }
        }
    }
}