<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\EventPublicationValidator;
use Google\Cloud\Firestore\DocumentReference;
use Google\Cloud\Firestore\Transaction;
use Mockery;
use Tests\Support\MocksCommercialPublication;
use Tests\TestCase;

class EventCommercialPublicationGuardTest extends TestCase
{
    use MocksCommercialPublication;

    private function validateBlockedPublication(
        ?array $inventory,
        ?array $setup,
        ?array $configuration
    ): void {
        $eventDocument = Mockery::mock(
            DocumentReference::class
        );

        $transaction = Mockery::mock(
            Transaction::class
        );

        $this->mockCommercialPublicationDocuments(
            $eventDocument,
            $transaction,
            $inventory,
            $setup,
            $configuration
        );

        $transaction->shouldNotReceive('update');
        $transaction->shouldNotReceive('create');
        $transaction->shouldNotReceive('runQuery');

        $result = app(
            EventPublicationValidator::class
        )->validate(
            $transaction,
            $eventDocument,
            []
        );

        $this->assertFalse($result['valid']);

        $this->assertArrayHasKey(
            'accessInventory',
            $result['errors']
        );
    }

    public function test_numbered_event_requires_commercial_activation(): void
    {
        $this->validateBlockedPublication(
            null,
            ['mode' => 'numbered'],
            null
        );
    }

    public function test_zoned_event_requires_commercial_activation(): void
    {
        $this->validateBlockedPublication(
            null,
            ['mode' => 'zones'],
            null
        );
    }

    public function test_mixed_event_requires_commercial_activation(): void
    {
        $this->validateBlockedPublication(
            null,
            ['mode' => 'mixed'],
            null
        );
    }

    public function test_prepared_inventory_cannot_use_legacy_publication(): void
    {
        $this->validateBlockedPublication(
            [
                'status' => 'prepared',
                'salesEnabled' => false,
            ],
            ['mode' => 'numbered'],
            null
        );
    }

    public function test_generated_inventory_cannot_use_legacy_publication(): void
    {
        $this->validateBlockedPublication(
            [
                'status' => 'ready',
                'seatsGenerated' => true,
                'salesEnabled' => false,
            ],
            ['mode' => 'mixed'],
            null
        );
    }

    public function test_orphan_configuration_blocks_publication(): void
    {
        $this->validateBlockedPublication(
            null,
            null,
            ['revision' => 1]
        );
    }
}