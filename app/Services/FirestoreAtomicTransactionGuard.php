<?php

declare(strict_types=1);

namespace App\Services;

use Google\Cloud\Firestore\BulkWriter;
use Google\Cloud\Firestore\Transaction;
use ReflectionProperty;
use RuntimeException;

class FirestoreAtomicTransactionGuard
{
    /**
     * Prevent premature non-atomic batch writes.
     *
     * Compatibility guard for the installed Firestore PHP SDK.
     * No vendor files or authentication settings are modified.
     */
    public function protect(Transaction $transaction): void
    {
        $writer = $transaction->writer();

        if (!$writer instanceof BulkWriter) {
            throw new RuntimeException(
                'Unsupported Firestore transaction writer.'
            );
        }

        if (!$writer->isEmpty()) {
            throw new RuntimeException(
                'Atomic transaction protection must run before writes.'
            );
        }

        if (!property_exists($writer, 'greedilySend')) {
            throw new RuntimeException(
                'Firestore SDK compatibility must be reviewed.'
            );
        }

        $property = new ReflectionProperty(
            BulkWriter::class,
            'greedilySend'
        );

        if (
            !$property->isPrivate() ||
            (string) $property->getType() !== 'bool'
        ) {
            throw new RuntimeException(
                'Unexpected Firestore writer configuration.'
            );
        }

        $property->setValue($writer, false);

        if ($property->getValue($writer) !== false) {
            throw new RuntimeException(
                'Unable to guarantee atomic transaction buffering.'
            );
        }
    }
}