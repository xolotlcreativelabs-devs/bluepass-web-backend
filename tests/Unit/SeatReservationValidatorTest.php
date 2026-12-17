<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\SeatReservationValidator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class SeatReservationValidatorTest extends TestCase
{
    private function seat(string $key): string
    {
        return 'seat_' . hash('sha256', $key);
    }

    public function test_numbered_selection_is_normalized(): void
    {
        $result = (new SeatReservationValidator())
            ->normalize([
                [
                    'ticketTypeId' => 'vip',
                    'quantity' => 2,
                    'seatIds' => [
                        $this->seat('A1'),
                        $this->seat('A2'),
                    ],
                ],
            ]);

        $this->assertSame(2, $result['quantity']);
        $this->assertSame(2, $result['numberedQuantity']);
        $this->assertSame(0, $result['generalQuantity']);
    }

    public function test_mixed_selection_is_normalized(): void
    {
        $result = (new SeatReservationValidator())
            ->normalize([
                [
                    'ticketTypeId' => 'vip',
                    'quantity' => 3,
                    'seatIds' => [
                        $this->seat('A1'),
                    ],
                ],
            ]);

        $this->assertSame(1, $result['numberedQuantity']);
        $this->assertSame(2, $result['generalQuantity']);
    }

    public function test_general_selection_is_supported(): void
    {
        $result = (new SeatReservationValidator())
            ->normalize([
                [
                    'ticketTypeId' => 'general',
                    'quantity' => 3,
                ],
            ]);

        $this->assertSame(3, $result['generalQuantity']);
        $this->assertSame(0, $result['numberedQuantity']);
    }

    public function test_duplicate_seats_are_rejected(): void
    {
        $this->expectException(
            InvalidArgumentException::class
        );

        (new SeatReservationValidator())->normalize([
            [
                'ticketTypeId' => 'vip',
                'quantity' => 2,
                'seatIds' => [
                    $this->seat('A1'),
                    $this->seat('A1'),
                ],
            ],
        ]);
    }

    public function test_duplicate_seats_across_types_are_rejected(): void
    {
        $this->expectException(
            InvalidArgumentException::class
        );

        (new SeatReservationValidator())->normalize([
            [
                'ticketTypeId' => 'vip',
                'quantity' => 1,
                'seatIds' => [$this->seat('A1')],
            ],
            [
                'ticketTypeId' => 'general',
                'quantity' => 1,
                'seatIds' => [$this->seat('A1')],
            ],
        ]);
    }

    public function test_excessive_quantity_is_rejected(): void
    {
        $this->expectException(
            InvalidArgumentException::class
        );

        (new SeatReservationValidator())->normalize([
            [
                'ticketTypeId' => 'vip',
                'quantity' => 6,
            ],
            [
                'ticketTypeId' => 'general',
                'quantity' => 5,
            ],
        ]);
    }

    public function test_client_price_is_rejected(): void
    {
        $this->expectException(
            InvalidArgumentException::class
        );

        (new SeatReservationValidator())->normalize([
            [
                'ticketTypeId' => 'vip',
                'quantity' => 1,
                'price' => 1,
            ],
        ]);
    }

    public function test_invalid_seat_id_is_rejected(): void
    {
        $this->expectException(
            InvalidArgumentException::class
        );

        (new SeatReservationValidator())->normalize([
            [
                'ticketTypeId' => 'vip',
                'quantity' => 1,
                'seatIds' => ['invalid'],
            ],
        ]);
    }

    public function test_seats_cannot_exceed_quantity(): void
    {
        $this->expectException(
            InvalidArgumentException::class
        );

        (new SeatReservationValidator())->normalize([
            [
                'ticketTypeId' => 'vip',
                'quantity' => 1,
                'seatIds' => [
                    $this->seat('A1'),
                    $this->seat('A2'),
                ],
            ],
        ]);
    }

    public function test_duplicate_ticket_types_are_rejected(): void
    {
        $this->expectException(
            InvalidArgumentException::class
        );

        (new SeatReservationValidator())->normalize([
            [
                'ticketTypeId' => 'vip',
                'quantity' => 1,
            ],
            [
                'ticketTypeId' => 'vip',
                'quantity' => 1,
            ],
        ]);
    }
}