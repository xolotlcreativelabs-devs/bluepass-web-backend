<?php

declare(strict_types=1);

namespace App\Services;

use Google\Cloud\Firestore\FieldPath;
use Google\Cloud\Firestore\Filter;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

final class SellerStaffAssignmentQueryService
{
    private const GROUP_SIZE = 20;

    /**
     * Consultar asignaciones sin modificar documentos.
     *
     * @return iterable
     */
    public function read(
        FirestoreClient $firestore,
        array $eventIds,
        int $maxAssignments
    ): iterable {
        if ($maxAssignments < 0) {
            throw new RuntimeException(
                'Invalid staff assignment limit.'
            );
        }

        $eventIds = array_values(
            array_unique($eventIds)
        );

        foreach ($eventIds as $eventId) {
            if (
                !is_string($eventId) ||
                preg_match(
                    '/\A[A-Za-z0-9_-]{1,128}\z/',
                    $eventId
                ) !== 1
            ) {
                throw new RuntimeException(
                    'Invalid staff event identifier.'
                );
            }
        }

        $remaining = $maxAssignments;

        foreach (
            array_chunk(
                $eventIds,
                self::GROUP_SIZE
            ) as $group
        ) {
            $documents = null;

            if (count($group) > 1) {
                try {
                    $documents = $this->readGrouped(
                        $firestore,
                        $group,
                        $remaining + 1
                    );
                } catch (Throwable $exception) {
                    Log::warning(
                        'BluePass: lectura agrupada de personal no disponible.',
                        [
                            'eventCount' => count($group),
                            'exception' => get_class($exception),
                        ]
                    );
                }
            }

            if ($documents === null) {
                $documents = $this->readIndividual(
                    $firestore,
                    $group,
                    $remaining + 1
                );
            }

            foreach ($documents as $document) {
                if (!$document->exists()) {
                    continue;
                }

                $remaining--;

                yield $document;

                if ($remaining < 0) {
                    return;
                }
            }
        }
    }

    private function readGrouped(
        FirestoreClient $firestore,
        array $eventIds,
        int $limit
    ): array {
        $ranges = [];

        foreach ($eventIds as $eventId) {
            $ranges[] = Filter::and([
                Filter::field(
                    FieldPath::documentId(),
                    '>',
                    $firestore->document(
                        "events/{$eventId}"
                    )
                ),
                Filter::field(
                    FieldPath::documentId(),
                    '<',
                    $firestore->document(
                        "events/{$eventId}/staffAssignments0/boundary"
                    )
                ),
            ]);
        }

        $documents = $firestore
            ->collectionGroup('staffAssignments')
            ->where(Filter::or($ranges))
            ->select([
                'eventId',
                'sellerId',
                'staffId',
                'status',
                'assignedBy',
            ])
            ->limit($limit)
            ->documents();

        $result = [];
        $seen = [];
        $allowed = array_fill_keys(
            $eventIds,
            true
        );

        foreach ($documents as $document) {
            if (!$document->exists()) {
                continue;
            }

            $path = $document->reference()->path();
            $parts = explode('/', $path);

            if (
                count($parts) !== 4 ||
                $parts[0] !== 'events' ||
                $parts[2] !== 'staffAssignments' ||
                !isset($allowed[$parts[1]]) ||
                isset($seen[$path])
            ) {
                throw new RuntimeException(
                    'Invalid grouped staff assignment path.'
                );
            }

            $seen[$path] = true;
            $result[] = $document;
        }

        return $result;
    }

    private function readIndividual(
        FirestoreClient $firestore,
        array $eventIds,
        int $limit
    ): iterable {
        $count = 0;

        foreach ($eventIds as $eventId) {
            $documents = $firestore
                ->collection('events')
                ->document($eventId)
                ->collection('staffAssignments')
                ->limit($limit - $count)
                ->documents();

            foreach ($documents as $document) {
                if (!$document->exists()) {
                    continue;
                }

                $count++;

                yield $document;

                if ($count >= $limit) {
                    return;
                }
            }
        }
    }
}
