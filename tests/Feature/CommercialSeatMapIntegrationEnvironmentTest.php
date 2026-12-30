<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CommercialSeatMapEnvironment;
use Google\Cloud\Firestore\CollectionReference;
use Google\Cloud\Firestore\DocumentReference;
use Google\Cloud\Firestore\FirestoreClient;
use Tests\TestCase;

class CommercialSeatMapIntegrationEnvironmentTest extends TestCase
{
    private string|false $previousEmulatorHost;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousEmulatorHost = getenv(
            'FIRESTORE_EMULATOR_HOST'
        );

        putenv('FIRESTORE_EMULATOR_HOST');

        app()->instance('env', 'local');

        config()->set(
            'seat_maps.customer_api_enabled',
            true
        );

        config()->set(
            'seat_maps.publication_enabled',
            true
        );
    }

    protected function tearDown(): void
    {
        putenv(
            $this->previousEmulatorHost === false
                ? 'FIRESTORE_EMULATOR_HOST'
                : 'FIRESTORE_EMULATOR_HOST=' .
                    $this->previousEmulatorHost
        );

        parent::tearDown();
    }

    private function firestore(
        string $project
    ): FirestoreClient {
        $firestore = $this->createMock(
            FirestoreClient::class
        );

        $collection = $this->createMock(
            CollectionReference::class
        );

        $document = $this->createMock(
            DocumentReference::class
        );

        $firestore->method('collection')
            ->with('events')
            ->willReturn($collection);

        $collection->method('document')
            ->with('environment-check')
            ->willReturn($document);

        $document->method('name')
            ->willReturn(
                "projects/{$project}/databases/(default)/documents/events/environment-check"
            );

        return $firestore;
    }

    public function test_authorized_integration_project(): void
    {
        $firestore = $this->firestore(
            'servidor-prueba-e2bba'
        );

        $this->assertTrue(
            CommercialSeatMapEnvironment::customerApiEnabled(
                $firestore
            )
        );

        $this->assertTrue(
            CommercialSeatMapEnvironment::publicationEnabled(
                $firestore
            )
        );
    }

    public function test_other_project_is_rejected(): void
    {
        $firestore = $this->firestore(
            'another-project'
        );

        $this->assertFalse(
            CommercialSeatMapEnvironment::customerApiEnabled(
                $firestore
            )
        );

        $this->assertFalse(
            CommercialSeatMapEnvironment::publicationEnabled(
                $firestore
            )
        );
    }

    public function test_production_remains_blocked(): void
    {
        app()->instance('env', 'production');

        $firestore = $this->createMock(
            FirestoreClient::class
        );

        $firestore->expects($this->never())
            ->method('collection');

        $this->assertFalse(
            CommercialSeatMapEnvironment::customerApiEnabled(
                $firestore
            )
        );

        $this->assertFalse(
            CommercialSeatMapEnvironment::publicationEnabled(
                $firestore
            )
        );
    }

    public function test_disabled_flags_remain_blocked(): void
    {
        config()->set(
            'seat_maps.customer_api_enabled',
            false
        );

        config()->set(
            'seat_maps.publication_enabled',
            false
        );

        $firestore = $this->createMock(
            FirestoreClient::class
        );

        $firestore->expects($this->never())
            ->method('collection');

        $this->assertFalse(
            CommercialSeatMapEnvironment::customerApiEnabled(
                $firestore
            )
        );

        $this->assertFalse(
            CommercialSeatMapEnvironment::publicationEnabled(
                $firestore
            )
        );
    }

    public function test_presential_environment_remains_restricted(): void
    {
        $firestore = $this->createMock(
            FirestoreClient::class
        );

        $firestore->expects($this->never())
            ->method('collection');

        $this->assertFalse(
            CommercialSeatMapEnvironment::isSafe(
                $firestore
            )
        );
    }

    public function test_local_emulator_is_not_authorized(): void
    {
        putenv(
            'FIRESTORE_EMULATOR_HOST=127.0.0.1:8080'
        );

        $firestore = $this->createMock(
            FirestoreClient::class
        );

        $firestore->expects($this->never())
            ->method('collection');

        $this->assertFalse(
            CommercialSeatMapEnvironment::customerApiEnabled(
                $firestore
            )
        );

        $this->assertFalse(
            CommercialSeatMapEnvironment::publicationEnabled(
                $firestore
            )
        );
    }

    public function test_flags_are_independent(): void
    {
        $firestore = $this->firestore(
            'servidor-prueba-e2bba'
        );

        config()->set(
            'seat_maps.customer_api_enabled',
            false
        );

        $this->assertFalse(
            CommercialSeatMapEnvironment::customerApiEnabled(
                $firestore
            )
        );

        $this->assertTrue(
            CommercialSeatMapEnvironment::publicationEnabled(
                $firestore
            )
        );

        config()->set(
            'seat_maps.customer_api_enabled',
            true
        );

        config()->set(
            'seat_maps.publication_enabled',
            false
        );

        $this->assertTrue(
            CommercialSeatMapEnvironment::customerApiEnabled(
                $firestore
            )
        );

        $this->assertFalse(
            CommercialSeatMapEnvironment::publicationEnabled(
                $firestore
            )
        );
    }
}
