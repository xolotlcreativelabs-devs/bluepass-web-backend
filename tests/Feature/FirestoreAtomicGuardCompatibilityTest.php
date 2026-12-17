<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\FirestoreAtomicTransactionGuard;
use App\Services\FirestoreProtectedTransactionRunner;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use Mockery;
use Tests\Support\TestingFirestoreAtomicTransactionGuard;
use Tests\TestCase;

class FirestoreAtomicGuardCompatibilityTest extends TestCase
{
    public function test_test_guard_supports_mock_transactions(): void
    {
        $guard = app(
            FirestoreAtomicTransactionGuard::class
        );

        $this->assertInstanceOf(
            TestingFirestoreAtomicTransactionGuard::class,
            $guard
        );

        $transaction = Mockery::mock(
            Transaction::class
        );

        $transaction->shouldNotReceive('writer');

        $guard->protect($transaction);

        $this->assertTrue(true);
    }

    public function test_runner_preserves_single_argument_contract(): void
    {
        $firestore = Mockery::mock(
            FirestoreClient::class
        );

        $transaction = Mockery::mock(
            Transaction::class
        );

        $transaction->shouldNotReceive('writer');

        $firestore->shouldReceive('runTransaction')
            ->once()
            ->with(Mockery::type('callable'))
            ->andReturnUsing(
                fn ($callback) => $callback($transaction)
            );

        $result = FirestoreProtectedTransactionRunner::run(
            $firestore,
            function (Transaction $received) use (
                $transaction
            ): string {
                $this->assertSame(
                    $transaction,
                    $received
                );

                return 'success';
            }
        );

        $this->assertSame('success', $result);
    }

    public function test_runner_preserves_transaction_options(): void
    {
        $firestore = Mockery::mock(
            FirestoreClient::class
        );

        $transaction = Mockery::mock(
            Transaction::class
        );

        $options = ['maxRetries' => 2];

        $firestore->shouldReceive('runTransaction')
            ->once()
            ->with(
                Mockery::type('callable'),
                $options
            )
            ->andReturnUsing(
                fn ($callback, $options) =>
                    $callback($transaction)
            );

        $result = FirestoreProtectedTransactionRunner::run(
            $firestore,
            static fn (Transaction $tx): int => 42,
            $options
        );

        $this->assertSame(42, $result);
    }
}