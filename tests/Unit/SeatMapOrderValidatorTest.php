<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\SeatMapOrderValidator;
use App\Services\SeatReservationValidator;
use DateTimeImmutable;
use DomainException;
use PHPUnit\Framework\TestCase;

class SeatMapOrderValidatorTest extends TestCase
{
    private function validator(): SeatMapOrderValidator
    {
        return new SeatMapOrderValidator(
            new SeatReservationValidator()
        );
    }

    private function seatId(): string
    {
        return 'seat_' . hash('sha256', 'vip:A:1');
    }

    private function reservation(): array
    {
        return [
            'schemaVersion' => 1,
            'source' => 'seat_map',
            'eventId' => 'event-one',
            'userId' => 'customer-one',
            'sellerId' => 'seller-one',
            'mapRevision' => 1,
            'status' => 'active',
            'currency' => 'MXN',
            'quantity' => 2,
            'generalQuantity' => 1,
            'numberedQuantity' => 1,
            'expiresAt' => new DateTimeImmutable(
                '+10 minutes'
            ),
            'items' => [
                [
                    'ticketTypeId' => 'vip',
                    'quantity' => 2,
                    'generalQuantity' => 1,
                    'seatIds' => [$this->seatId()],
                    'unitPrice' => 15000,
                    'currency' => 'MXN',
                ],
            ],
        ];
    }

    private function input(): array
    {
        return [
            'items' => [
                [
                    'ticketTypeId' => 'vip',
                    'quantity' => 2,
                    'seatIds' => [$this->seatId()],
                ],
            ],
        ];
    }

    private function validate(
        array $reservation,
        ?array $input = null,
        string $uid = 'customer-one'
    ): array {
        return $this->validator()->validate(
            $reservation,
            $uid,
            'event-one',
            $input ?? $this->input(),
            new DateTimeImmutable()
        );
    }

    public function test_valid_commercial_order_selection(): void
    {
        $result = $this->validate(
            $this->reservation()
        );

        $this->assertSame(2, $result['quantity']);
        $this->assertSame(1, $result['generalQuantity']);
        $this->assertSame(1, $result['numberedQuantity']);

        $this->assertSame(
            15000,
            $result['items'][0]['unitPrice']
        );

        $this->assertSame(
            [$this->seatId()],
            $result['items'][0]['seatIds']
        );
    }

    public function test_order_uses_reserved_price(): void
    {
        $reservation = $this->reservation();

        $reservation['items'][0]['unitPrice'] = 35000;

        $result = $this->validate($reservation);

        $this->assertSame(
            35000,
            $result['items'][0]['unitPrice']
        );
    }

    public function test_client_cannot_change_seat(): void
    {
        $input = $this->input();

        $input['items'][0]['seatIds'] = [
            'seat_' . hash('sha256', 'vip:A:2'),
        ];

        $this->expectException(DomainException::class);

        $this->validate(
            $this->reservation(),
            $input
        );
    }

    public function test_client_cannot_change_quantity(): void
    {
        $input = $this->input();

        $input['items'][0]['quantity'] = 3;

        $this->expectException(DomainException::class);

        $this->validate(
            $this->reservation(),
            $input
        );
    }

    public function test_client_cannot_change_ticket_type(): void
    {
        $input = $this->input();

        $input['items'][0]['ticketTypeId'] = 'general';

        $this->expectException(DomainException::class);

        $this->validate(
            $this->reservation(),
            $input
        );
    }

    public function test_client_cannot_supply_price(): void
    {
        $input = $this->input();

        $input['items'][0]['price'] = 1;

        $this->expectException(DomainException::class);

        $this->validate(
            $this->reservation(),
            $input
        );
    }

    public function test_foreign_reservation_is_rejected(): void
    {
        $this->expectException(DomainException::class);

        $this->validate(
            $this->reservation(),
            null,
            'customer-other'
        );
    }

    public function test_expired_reservation_is_rejected(): void
    {
        $reservation = $this->reservation();

        $reservation['expiresAt'] =
            new DateTimeImmutable('-1 second');

        $this->expectException(DomainException::class);

        $this->validate($reservation);
    }

    public function test_cancelled_reservation_is_rejected(): void
    {
        $reservation = $this->reservation();

        $reservation['status'] = 'cancelled';

        $this->expectException(DomainException::class);

        $this->validate($reservation);
    }

    public function test_invalid_reserved_totals_are_rejected(): void
    {
        $reservation = $this->reservation();

        $reservation['generalQuantity'] = 2;

        $this->expectException(DomainException::class);

        $this->validate($reservation);
    }

    public function test_invalid_reserved_price_is_rejected(): void
    {
        $reservation = $this->reservation();

        $reservation['items'][0]['unitPrice'] = -1;

        $this->expectException(DomainException::class);

        $this->validate($reservation);
    }

    public function test_traditional_reservation_is_rejected(): void
    {
        $reservation = $this->reservation();

        unset($reservation['source']);

        $this->expectException(DomainException::class);

        $this->validate($reservation);
    }
}