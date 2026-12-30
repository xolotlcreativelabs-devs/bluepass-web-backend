<?php

declare(strict_types=1);

namespace App\Services;

use Google\Cloud\Firestore\FirestoreClient;

final class CommercialSeatMapEnvironment
{
    public static function isSafe(
        FirestoreClient $firestore
    ): bool {
        return app()->environment('testing') &&
            getenv('FIRESTORE_EMULATOR_HOST') ===
                '127.0.0.1:8080' &&
            getenv('GOOGLE_CLOUD_PROJECT') ===
                'demo-bluepass-hu04' &&
            $firestore
                ->collection('events')
                ->document('environment-check')
                ->name() ===
                'projects/demo-bluepass-hu04/databases/(default)/documents/events/environment-check';
    }

    private static function isIntegrationEnvironment(
        FirestoreClient $firestore
    ): bool {
        if (!app()->environment('local')) {
            return false;
        }

        $emulatorHost = getenv('FIRESTORE_EMULATOR_HOST');

        if ($emulatorHost !== false && $emulatorHost !== '') {
            return false;
        }

        return $firestore
            ->collection('events')
            ->document('environment-check')
            ->name() ===
            'projects/servidor-prueba-e2bba/databases/(default)/documents/events/environment-check';
    }

    private static function allowsCustomerIntegration(
        FirestoreClient $firestore
    ): bool {
        return self::isSafe($firestore) ||
            self::isIntegrationEnvironment($firestore);
    }

    public static function customerApiEnabled(
        FirestoreClient $firestore
    ): bool {
        return config(
            'seat_maps.customer_api_enabled',
            false
        ) === true &&
            self::allowsCustomerIntegration($firestore);
    }

    public static function publicationEnabled(
        FirestoreClient $firestore
    ): bool {
        return config(
            'seat_maps.publication_enabled',
            false
        ) === true &&
            self::allowsCustomerIntegration($firestore);
    }
}
