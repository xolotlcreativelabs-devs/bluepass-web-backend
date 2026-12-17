<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\FirestoreTransactionService;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use RuntimeException;
use Tests\TestCase;

class FirestoreAtomicTransactionTest extends TestCase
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

        $prefix = 'atomic-' . bin2hex(random_bytes(12));

        for ($i = 0; $i < 30; $i++) {
            $this->references[] = $this->firestore
                ->collection('bluepass_atomic_tests')
                ->document($prefix . '-' . $i);
        }
    }

    public function test_atomic_transaction_commits_thirty_writes(): void
    {
        $result = app(
            FirestoreTransactionService::class
        )->run(
            $this->firestore,
            function (Transaction $transaction): int {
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

                return count($this->references);
            }
        );

        $this->assertSame(30, $result);

        foreach (
            $this->references as $index => $reference
        ) {
            $snapshot = $reference->snapshot();

            $this->assertTrue($snapshot->exists());

            $this->assertSame(
                $index,
                $snapshot->data()['position']
            );

            $this->assertSame(
                'committed',
                $snapshot->data()['status']
            );
        }
    }

    public function test_atomic_transaction_rolls_back_thirty_writes(): void
    {
        try {
            app(
                FirestoreTransactionService::class
            )->run(
                $this->firestore,
                function (Transaction $transaction): void {
                    foreach (
                        $this->references as $index => $reference
                    ) {
                        $transaction->create(
                            $reference,
                            [
                                'position' => $index,
                                'status' => 'must-not-exist',
                            ]
                        );
                    }

                    throw new RuntimeException(
                        'Intentional rollback.'
                    );
                }
            );

            $this->fail(
                'Transaction must have been rolled back.'
            );

        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Intentional rollback.',
                $exception->getMessage()
            );
        }

        foreach ($this->references as $reference) {
            $this->assertFalse(
                $reference->snapshot()->exists(),
                'A write escaped the transaction.'
            );
        }
    }

    public function test_atomic_transaction_rejects_partial_commit(): void
    {
        $existing = $this->references[29];

        $existing->set([
            'status' => 'original',
        ]);

        $failed = false;

        try {
            app(
                FirestoreTransactionService::class
            )->run(
                $this->firestore,
                function (Transaction $transaction): void {
                    foreach (
                        $this->references as $index => $reference
                    ) {
                        $transaction->create(
                            $reference,
                            [
                                'position' => $index,
                                'status' => 'new',
                            ]
                        );
                    }
                }
            );

        } catch (\Google\Cloud\Core\Exception\ServiceException $exception) {
            $failed = true;
        }

        $this->assertTrue(
            $failed,
            'Conflicting document creation must fail.'
        );

        foreach (
            array_slice($this->references, 0, 29)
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