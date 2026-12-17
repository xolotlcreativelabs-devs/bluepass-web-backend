<?php

// BLUEPASS_SUSPENSION_TARGET

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DomainException;
use Google\Cloud\Firestore\DocumentReference;
use Google\Cloud\Firestore\Transaction;

final class EventCommercialPublicationCoordinator
{
    public function __construct(
        private readonly SeatMapPublicationService $publication
    ) {
    }

    public function prepare(
        Transaction $tx,
        DocumentReference $eventRef,
        array $event,
        string $newStatus,
        DateTimeImmutable $now
    ): ?array {
        if ($newStatus === 'published') {
            if (
                config(
                    'seat_maps.publication_enabled',
                    false
                ) !== true
            ) {
                return null;
            }

            return [
                'operation' => 'publication',
                'data' => $this->publication
                    ->preparePublication(
                        $tx,
                        $eventRef,
                        $event,
                        $now
                    ),
            ];
        }

        if (
            in_array(
                $newStatus,
                ['unpublished', 'cancelled'],
                true
            )
        ) {
            return [
                'operation' => 'suspension',
                'data' => $this->publication
                    ->prepareSuspension(
                        $tx,
                        $eventRef,
                        $event,
                $newStatus
            ),
            ];
        }

        throw new DomainException(
            'Invalid commercial status transition.',
            409
        );
    }

    public function apply(
        Transaction $tx,
        array $prepared,
        DateTimeImmutable $now
    ): void {
        if ($prepared['operation'] === 'publication') {
            $this->publication->applyPublication(
                $tx,
                $prepared['data'],
                $now
            );

            return;
        }

        if ($prepared['operation'] === 'suspension') {
            $this->publication->applySuspension(
                $tx,
                $prepared['data'],
                $now
            );

            return;
        }

        throw new DomainException(
            'Invalid commercial publication operation.',
            409
        );
    }
}