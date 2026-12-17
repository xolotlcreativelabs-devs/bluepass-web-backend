<?php

namespace Tests\Feature;

use App\Services\CommercialInventoryPresenter;
use DomainException;
use Tests\TestCase;

class CommercialInventoryPresenterTest extends TestCase
{
    private function inventory(): array
    {
        return [
            'schemaVersion' => 1,
            'source' => 'seat_map',
            'mapRevision' => 1,
            'capacity' => 110,
            'sold' => 25,
            'reserved' => 8,
            'generalCapacity' => 100,
            'generalSold' => 20,
            'generalReserved' => 6,
            'numberedCapacity' => 10,
            'numberedSold' => 5,
            'numberedReserved' => 2,
        ];
    }

    public function test_legacy_inventory_remains_compatible(): void
    {
        $service = new CommercialInventoryPresenter();

        $this->assertSame([], $service->format([
            'capacity' => 100,
            'sold' => 20,
            'reserved' => 10,
        ]));
    }

    public function test_commercial_inventory_exposes_partitions(): void
    {
        $service = new CommercialInventoryPresenter();

        $result = $service->format($this->inventory());

        $this->assertSame(74, $result['generalAvailable']);
        $this->assertSame(3, $result['numberedAvailable']);
        $this->assertSame(100, $result['generalCapacity']);
        $this->assertSame(10, $result['numberedCapacity']);
        $this->assertSame(20, $result['generalSold']);
        $this->assertSame(5, $result['numberedSold']);
        $this->assertSame(6, $result['generalReserved']);
        $this->assertSame(2, $result['numberedReserved']);
    }

    public function test_inventory_rejects_partition_overflow(): void
    {
        $inventory = $this->inventory();

        $inventory['numberedReserved'] = 6;

        $this->expectException(DomainException::class);

        (new CommercialInventoryPresenter())->format(
            $inventory
        );
    }

    public function test_inventory_rejects_mismatched_totals(): void
    {
        $inventory = $this->inventory();

        $inventory['sold'] = 26;

        $this->expectException(DomainException::class);

        (new CommercialInventoryPresenter())->format(
            $inventory
        );
    }

    public function test_inventory_rejects_negative_counters(): void
    {
        $inventory = $this->inventory();

        $inventory['generalSold'] = -1;

        $this->expectException(DomainException::class);

        (new CommercialInventoryPresenter())->format(
            $inventory
        );
    }

    public function test_inventory_rejects_missing_counters(): void
    {
        $inventory = $this->inventory();

        unset($inventory['numberedSold']);

        $this->expectException(DomainException::class);

        (new CommercialInventoryPresenter())->format(
            $inventory
        );
    }

    public function test_inventory_rejects_invalid_revision(): void
    {
        $inventory = $this->inventory();

        $inventory['mapRevision'] = 0;

        $this->expectException(DomainException::class);

        (new CommercialInventoryPresenter())->format(
            $inventory
        );
    }
}