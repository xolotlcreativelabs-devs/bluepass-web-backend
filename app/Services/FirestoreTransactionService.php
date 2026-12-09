<?php

namespace App\Services;

use Google\Cloud\Core\Exception\AbortedException;
use Google\Cloud\Firestore\FirestoreClient;
use InvalidArgumentException;

class FirestoreTransactionService
{
    private const MAX_ATTEMPTS = 4;

    private const BASE_DELAY = 100000;

    /**
     * Ejecutar una transaccion con reintentos controlados.
     */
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

        for ($attempt = 1; ; $attempt++) {
            try {
                return $firestore->runTransaction(
                    $callback,
                    [
                        'maxRetries' => 1,
                    ]
                );
            } catch (AbortedException $exception) {
                // No ocultar el error si se agotan los intentos.
                if ($attempt >= $maxAttempts) {
                    throw $exception;
                }

                // Incrementar la espera entre intentos.
                $delay = self::BASE_DELAY *
                    (2 ** ($attempt - 1));

                // Evitar que dos procesos reintenten
                // exactamente al mismo tiempo.
                $jitter = random_int(
                    0,
                    self::BASE_DELAY
                );

                usleep($delay + $jitter);
            }
        }
    }
}