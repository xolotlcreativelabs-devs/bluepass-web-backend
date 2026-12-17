<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\SeatMapCapacityService;
use DomainException;
use PHPUnit\Framework\TestCase;

class SeatMapCapacityServiceTest extends TestCase
{
    private function ticket(): array
    {
        return [
            'capacity' => 300,
            'generalCapacity' => 200,
            'numberedCapacity' => 100,
            'sold' => 0,
            'reserved' => 0,
        ];
    }

    public function test_prepared_counters_start_at_zero(): void
    {
        $result = (new SeatMapCapacityService())
            ->counters($this->ticket());

        $this->assertSame(0, $result['generalSold']);
        $this->assertSame(0, $result['numberedSold']);
        $this->assertSame(0, $result['generalReserved']);
        $this->assertSame(0, $result['numberedReserved']);
    }

    public function test_general_inventory_can_be_reserved(): void
    {
        $result = (new SeatMapCapacityService())
            ->reserve($this->ticket(), 3, 0);

        $this->assertSame(3, $result['generalReserved']);
        $this->assertSame(0, $result['numberedReserved']);
        $this->assertSame(3, $result['reserved']);
    }

    public function test_numbered_inventory_can_be_reserved(): void
    {
        $result = (new SeatMapCapacityService())
            ->reserve($this->ticket(), 0, 4);

        $this->assertSame(4, $result['numberedReserved']);
        $this->assertSame(4, $result['reserved']);
        $this->assertSame(0, $result['generalReserved']);
    }

    public function test_mixed_inventory_can_be_reserved(): void
    {
        $result = (new SeatMapCapacityService())
            ->reserve($this->ticket(), 3, 4);

        $this->assertSame(7, $result['reserved']);
        $this->assertSame(3, $result['generalReserved']);
        $this->assertSame(4, $result['numberedReserved']);
    }

    public function test_release_restores_both_capacities(): void
    {
        $service = new SeatMapCapacityService();

        $ticket = array_merge(
            $this->ticket(),
            $service->reserve($this->ticket(), 3, 4)
        );

        $result = $service->release($ticket, 3, 4);

        $this->assertSame(0, $result['reserved']);
        $this->assertSame(0, $result['generalReserved']);
        $this->assertSame(0, $result['numberedReserved']);
    }

    public function test_sale_converts_reserved_to_sold(): void
    {
        $service = new SeatMapCapacityService();

        $ticket = array_merge(
            $this->ticket(),
            $service->reserve($this->ticket(), 2, 3)
        );

        $result = $service->sell($ticket, 2, 3);

        $this->assertSame(0, $result['reserved']);
        $this->assertSame(5, $result['sold']);
        $this->assertSame(2, $result['generalSold']);
        $this->assertSame(3, $result['numberedSold']);
    }

    public function test_general_capacity_cannot_consume_numbered(): void
    {
        $ticket = $this->ticket();

        $ticket['capacity'] = 102;
        $ticket['generalCapacity'] = 2;

        $this->expectException(DomainException::class);

        (new SeatMapCapacityService())
            ->reserve($ticket, 3, 0);
    }

    public function test_numbered_capacity_cannot_consume_general(): void
    {
        $ticket = $this->ticket();

        $ticket['capacity'] = 202;
        $ticket['numberedCapacity'] = 2;

        $this->expectException(DomainException::class);

        (new SeatMapCapacityService())
            ->reserve($ticket, 0, 3);
    }

    public function test_inconsistent_capacity_is_rejected(): void
    {
        $ticket = $this->ticket();

        $ticket['capacity'] = 301;

        $this->expectException(DomainException::class);

        (new SeatMapCapacityService())->counters($ticket);
    }

    public function test_missing_counters_with_sales_are_rejected(): void
    {
        $ticket = $this->ticket();

        $ticket['sold'] = 1;

        $this->expectException(DomainException::class);

        (new SeatMapCapacityService())->counters($ticket);
    }

    public function test_unreserved_inventory_cannot_be_sold(): void
    {
        $this->expectException(DomainException::class);

        (new SeatMapCapacityService())
            ->sell($this->ticket(), 0, 1);
    }

    public function test_inventory_cannot_be_released_twice(): void
    {
        $this->expectException(DomainException::class);

        (new SeatMapCapacityService())
            ->release($this->ticket(), 0, 1);
    }

    public function test_negative_quantities_are_rejected(): void
    {
        $this->expectException(DomainException::class);

        (new SeatMapCapacityService())
            ->reserve($this->ticket(), -1, 2);
    }

    public function test_quantity_limit_is_enforced(): void
    {
        $this->expectException(DomainException::class);

        (new SeatMapCapacityService())
            ->reserve($this->ticket(), 6, 5);
    }
}