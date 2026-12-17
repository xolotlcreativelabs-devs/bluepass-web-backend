<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\FirestoreProtectedTransactionRunner;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use RuntimeException;
use Tests\TestCase;

class FirestoreProtectedTransactionRunnerTest extends TestCase
{
    private FirestoreClient $firestore;

    private array $references = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (
            getenv('FIRESTORE_EMULATOR_HOST') !==
                '127.0.0.1:8080' ||
            getenv('GOOGLE_CLOUD_PROJECT') !==
                'demo-bluepass-hu04'
        ) {
            $this->markTestSkipped(
                'Firestore test emulator required.'
            );
        }

        $this->firestore = app(FirestoreClient::class);

        $prefix = 'protected-' . bin2hex(random_bytes(12));

        for ($index = 0; $index < 40; $index++) {
            $this->references[] = $this->firestore
                ->collection('bluepass_atomic_tests')
                ->document($prefix . '-' . $index);
        }
    }

    public function test_protected_runner_commits_forty_writes(): void
    {
        $result = FirestoreProtectedTransactionRunner::run(
            $this->firestore,
            function (Transaction $transaction): array {
                foreach (
                    $this->references as $index => $reference
                ) {
                    $transaction->create(
                        $reference,
                        [
                            'position' => $index,
                            'status' => 'committed',
                        ]
                    );
                }

                return [
                    'success' => true,
                    'quantity' => count($this->references),
                ];
            },
            ['maxRetries' => 1]
        );

        $this->assertSame(
            [
                'success' => true,
                'quantity' => 40,
            ],
            $result
        );

        foreach (
            $this->references as $index => $reference
        ) {
            $snapshot = $reference->snapshot();

            $this->assertTrue($snapshot->exists());

            $this->assertSame(
                $index,
                $snapshot->data()['position']
            );
        }
    }

    public function test_protected_runner_rolls_back_forty_writes(): void
    {
        try {
            FirestoreProtectedTransactionRunner::run(
                $this->firestore,
                function (
                    Transaction $transaction
                ): void {
                    foreach (
                        $this->references as $reference
                    ) {
                        $transaction->create(
                            $reference,
                            [
                                'status' => 'rollback',
                            ]
                        );
                    }

                    throw new RuntimeException(
                        'Protected rollback.'
                    );
                }
            );

            $this->fail(
                'Transaction should have failed.'
            );

        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Protected rollback.',
                $exception->getMessage()
            );
        }

        foreach ($this->references as $reference) {
            $this->assertFalse(
                $reference->snapshot()->exists()
            );
        }
    }

    public function test_protected_runner_supports_read_only_transactions(): void
    {
        $reference = $this->references[0];

        $reference->set([
            'status' => 'original',
        ]);

        $result = FirestoreProtectedTransactionRunner::run(
            $this->firestore,
            static function (
                Transaction $transaction
            ) use ($reference): array {
                return $transaction
                    ->snapshot($reference)
                    ->data();
            }
        );

        $this->assertSame(
            'original',
            $result['status']
        );
    }

    public function test_protected_runner_rejects_partial_commit(): void
    {
        $existing = $this->references[39];

        $existing->set([
            'status' => 'original',
        ]);

        $failed = false;

        try {
            FirestoreProtectedTransactionRunner::run(
                $this->firestore,
                function (
                    Transaction $transaction
                ): void {
                    foreach (
                        $this->references as $reference
                    ) {
                        $transaction->create(
                            $reference,
                            [
                                'status' => 'new',
                            ]
                        );
                    }
                }
            );

        } catch (\Google\Cloud\Core\Exception\ServiceException $exception) {
            $failed = true;
        }

        $this->assertTrue($failed);

        foreach (
            array_slice($this->references, 0, 39)
            as $reference
        ) {
            $this->assertFalse(
                $reference->snapshot()->exists()
            );
        }

        $this->assertSame(
            'original',
            $existing->snapshot()->data()['status']
        );
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->references as $reference) {
                $reference->delete();
            }

        } finally {
            parent::tearDown();
        }
    }
}