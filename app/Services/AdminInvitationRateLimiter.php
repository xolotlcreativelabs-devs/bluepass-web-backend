<?php

declare(strict_types=1);

namespace App\Services;

use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use Google\Cloud\Firestore\FieldValue;
use InvalidArgumentException;
use RuntimeException;

final class AdminInvitationRateLimiter
{
    public static function inspect(
        FirestoreClient $firestore,
        Transaction $transaction,
        string $adminId,
        string $email,
        int $now
    ): array {
        if (
            preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $adminId) !== 1 ||
            !filter_var($email, FILTER_VALIDATE_EMAIL)
        ) {
            throw new InvalidArgumentException('Identidad invalida.');
        }

        $email = strtolower(trim($email));

        $config = config('bluepass_admin_invitations.rate_limits');

        $rules = [
            [
                'key' => 'admin:' . $adminId,
                'windows' => [
                    $config['administrator']['short_window'],
                    $config['administrator']['daily_window'],
                ],
            ],
            [
                'key' => 'recipient:' . $email,
                'windows' => [
                    [
                        'max_attempts' => 1,
                        'seconds' => $config['recipient']['resend_seconds'],
                    ],
                ],
            ],
            [
                'key' => 'global',
                'windows' => [
                    $config['global'],
                ],
            ],
        ];

        $updates = [];
        $retryAfter = 0;
        $blockedLimit = null;

        foreach ($rules as $rule) {
            $reference = $firestore
                ->collection('adminInvitationRateLimits')
                ->document(hash('sha256', $rule['key']));

            $snapshot = $transaction->snapshot($reference);

            $history = $snapshot->exists()
                ? ($snapshot->data()['attempts'] ?? null)
                : [];

            if (!is_array($history)) {
                throw new RuntimeException('Historial de limites invalido.');
            }

            foreach ($history as $timestamp) {
                if (!is_int($timestamp)) {
                    throw new RuntimeException('Marca temporal invalida.');
                }
            }

            $maxWindow = max(array_column(
                $rule['windows'],
                'seconds'
            ));

            $history = array_values(array_filter(
                $history,
                static fn (int $timestamp): bool =>
                    $timestamp > $now - $maxWindow
            ));

            sort($history, SORT_NUMERIC);

            foreach ($rule['windows'] as $window) {
                $seconds = (int) $window['seconds'];
                $limit = (int) $window['max_attempts'];

                if ($seconds < 1 || $limit < 1) {
                    throw new RuntimeException('Limite invalido.');
                }

                $recent = array_values(array_filter(
                    $history,
                    static fn (int $timestamp): bool =>
                        $timestamp > $now - $seconds
                ));

                if (count($recent) >= $limit) {
                    $index = count($recent) - $limit;

                    $wait = max(
                        1,
                        $recent[$index] + $seconds - $now
                    );

                    if ($wait > $retryAfter) {
                        $retryAfter = $wait;
                        $blockedLimit = $limit;
                    }
                }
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
                'retryAfter' => $retryAfter,
                'limit' => $blockedLimit,
                'remaining' => 0,
                'updates' => [],
            ];
        }

        return [
            'allowed' => true,
            'retryAfter' => 0,
            'updates' => $updates,
        ];
    }

    public static function consume(
        Transaction $transaction,
        array $decision
    ): void {
        if (($decision['allowed'] ?? false) !== true) {
            throw new RuntimeException('Invitacion bloqueada.');
        }

        foreach ($decision['updates'] as $update) {
            $transaction->set(
                $update['reference'],
                [
                    'attempts' => $update['attempts'],
                    'updatedAt' => FieldValue::serverTimestamp(),
                ]
            );
        }
    }
}