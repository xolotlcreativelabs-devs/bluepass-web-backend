<?php

declare(strict_types=1);

namespace App\Services;

use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use Google\Cloud\Firestore\FieldValue;
use RuntimeException;

final class AdminInvitationValidationLimiter
{
    public function __construct(
        private FirestoreClient $firestore
    ) {}

    public function consume(
        string $ip,
        mixed $token
    ): array {
        return FirestoreProtectedTransactionRunner::run(
            $this->firestore,
            function (Transaction $transaction) use ($ip, $token): array {
                $now = time();

                $max = (int) config(
                    'bluepass_admin_invitations.rate_limits.validation.max_attempts',
                    5
                );

                $seconds = (int) config(
                    'bluepass_admin_invitations.rate_limits.validation.seconds',
                    900
                );

                if ($max < 1 || $seconds < 1) {
                    throw new RuntimeException('Configuracion invalida.');
                }

                $keys = ['validation:ip:' . $ip];

                if (AdminInvitationSecurity::validToken($token)) {
                    $id = AdminInvitationSecurity::tokenHash($token);

                    $invitation = $transaction->snapshot(
                        $this->firestore
                            ->collection('adminInvitations')
                            ->document($id)
                    );

                    if ($invitation->exists()) {
                        $keys[] = 'validation:invitation:' . $id;
                    }
                }

                $updates = [];
                $retryAfter = 0;

                foreach ($keys as $key) {
                    $reference = $this->firestore
                        ->collection('adminInvitationRateLimits')
                        ->document(hash('sha256', $key));

                    $snapshot = $transaction->snapshot($reference);

                    $history = $snapshot->exists()
                        ? ($snapshot->data()['attempts'] ?? null)
                        : [];

                    if (!is_array($history)) {
                        throw new RuntimeException('Historial invalido.');
                    }

                    foreach ($history as $timestamp) {
                        if (!is_int($timestamp)) {
                            throw new RuntimeException('Historial invalido.');
                        }
                    }

                    $history = array_values(array_filter(
                        $history,
                        static fn (int $timestamp): bool =>
                            $timestamp > $now - $seconds
                    ));

                    sort($history, SORT_NUMERIC);

                    if (count($history) >= $max) {
                        $index = count($history) - $max;

                        $retryAfter = max(
                            $retryAfter,
                            $history[$index] + $seconds - $now,
                            1
                        );
                    }

                    $history[] = $now;

                    $updates[] = [
                        'reference' => $reference,
                        'attempts' => $history,
                    ];
                }

                if ($retryAfter > 0) {
                    return [
                        'allowed' => false,
                        'limit' => $max,
                        'retryAfter' => $retryAfter,
                    ];
                }

                foreach ($updates as $update) {
                    $transaction->set(
                        $update['reference'],
                        [
                            'attempts' => $update['attempts'],
                            'updatedAt' => FieldValue::serverTimestamp(),
                        ]
                    );
                }

                return [
                    'allowed' => true,
                    'limit' => $max,
                    'retryAfter' => 0,
                ];
            }
        );
    }
}
