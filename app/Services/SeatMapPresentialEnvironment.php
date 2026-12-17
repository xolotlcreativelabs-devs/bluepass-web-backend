<?php

declare(strict_types=1);

namespace App\Services;

use Google\Cloud\Firestore\FirestoreClient;

final class SeatMapPresentialEnvironment
{
    public static function isEnabled(
        FirestoreClient $firestore
    ): bool {
        return config(
            'seat_maps.presential_enabled',
            false
        ) === true &&
            CommercialSeatMapEnvironment::isSafe(
                $firestore
            ) &&
            PresentialSalesEnvironment::isEnabled() &&
            PresentialSalesEnvironment::isSimulation();
    }
}