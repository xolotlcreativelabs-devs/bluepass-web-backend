<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CommercialSeatMapEnvironment;
use Google\Cloud\Firestore\FirestoreClient;
use Tests\TestCase;

class CommercialSeatMapEnvironmentTest extends TestCase
{
    public function test_disabled_commercial_flags(): void
    {
        config()->set('seat_maps.customer_api_enabled', false);
        config()->set('seat_maps.publication_enabled', false);

        $firestore = $this->createMock(FirestoreClient::class);

        $firestore->expects($this->never())
            ->method('collection');

        $this->assertFalse(
            CommercialSeatMapEnvironment::customerApiEnabled($firestore)
        );

        $this->assertFalse(
            CommercialSeatMapEnvironment::publicationEnabled($firestore)
        );
    }

    public function test_invalid_emulator_host(): void
    {
        $previous = getenv('FIRESTORE_EMULATOR_HOST');

        $firestore = $this->createMock(FirestoreClient::class);

        $firestore->expects($this->never())
            ->method('collection');

        try {
            putenv('FIRESTORE_EMULATOR_HOST=127.0.0.1:9999');

            $this->assertFalse(
                CommercialSeatMapEnvironment::isSafe($firestore)
            );

        } finally {
            putenv(
                $previous === false
                    ? 'FIRESTORE_EMULATOR_HOST'
                    : 'FIRESTORE_EMULATOR_HOST=' . $previous
            );
        }
    }

    public function test_invalid_project(): void
    {
        $previous = getenv('GOOGLE_CLOUD_PROJECT');

        $firestore = $this->createMock(FirestoreClient::class);

        $firestore->expects($this->never())
            ->method('collection');

        try {
            putenv('GOOGLE_CLOUD_PROJECT=invalid-project');

            $this->assertFalse(
                CommercialSeatMapEnvironment::isSafe($firestore)
            );

        } finally {
            putenv(
                $previous === false
                    ? 'GOOGLE_CLOUD_PROJECT'
                    : 'GOOGLE_CLOUD_PROJECT=' . $previous
            );
        }
    }

    public function test_production_is_rejected(): void
    {
        $previous = app()->environment();

        $firestore = $this->createMock(FirestoreClient::class);

        $firestore->expects($this->never())
            ->method('collection');

        try {
            app()->instance('env', 'production');

            $this->assertFalse(
                CommercialSeatMapEnvironment::isSafe($firestore)
            );

        } finally {
            app()->instance('env', $previous);
        }
    }

    public function test_emulator_allows_enabled_features(): void
    {
        if (
            getenv('FIRESTORE_EMULATOR_HOST') !== '127.0.0.1:8080' ||
            getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-bluepass-hu04'
        ) {
            $this->markTestSkipped('Safe emulator required.');
        }

        $firestore = app(FirestoreClient::class);

        $this->assertTrue(
            CommercialSeatMapEnvironment::isSafe($firestore)
        );

        config()->set('seat_maps.customer_api_enabled', true);
        config()->set('seat_maps.publication_enabled', true);

        $this->assertTrue(
            CommercialSeatMapEnvironment::customerApiEnabled($firestore)
        );

        $this->assertTrue(
            CommercialSeatMapEnvironment::publicationEnabled($firestore)
        );
    }
}