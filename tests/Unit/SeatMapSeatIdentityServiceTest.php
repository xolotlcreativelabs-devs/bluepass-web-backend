<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\SeatMapSeatIdentityService;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SeatMapSeatIdentityServiceTest extends TestCase
{
    private function document(): array
    {
        return [
            'elements' => [
                [
                    'id' => 'vip-left',
                    'kind' => 'numbered',
                    'name' => 'VIP',
                    'rows' => 5,
                    'columns' => 10,
                ],
                [
                    'id' => 'vip-right',
                    'kind' => 'numbered',
                    'name' => 'VIP',
                    'rows' => 5,
                    'columns' => 10,
                ],
                [
                    'id' => 'general',
                    'kind' => 'general',
                    'capacity' => 500,
                ],
            ],
        ];
    }

    private function links(): array
    {
        return [
            [
                'categoryId' => 'vip',
                'ticketTypeId' => 'map_vip',
                'elementIds' => [
                    'vip-left',
                    'vip-right',
                ],
            ],
            [
                'categoryId' => 'general',
                'ticketTypeId' => 'map_general',
                'elementIds' => ['general'],
            ],
        ];
    }

    public function test_generates_only_numbered_seats(): void
    {
        $seats = app(
            SeatMapSeatIdentityService::class
        )->generate(
            $this->document(),
            $this->links()
        );

        $this->assertCount(100, $seats);
    }

    public function test_seat_identifiers_are_unique(): void
    {
        $seats = app(
            SeatMapSeatIdentityService::class
        )->generate(
            $this->document(),
            $this->links()
        );

        $this->assertCount(
            100,
            array_unique(
                array_column($seats, 'id')
            )
        );
    }

    public function test_identifiers_are_deterministic(): void
    {
        $service = app(SeatMapSeatIdentityService::class);

        $this->assertSame(
            $service->generate(
                $this->document(),
                $this->links()
            ),
            $service->generate(
                $this->document(),
                $this->links()
            )
        );
    }

    public function test_seats_preserve_ticket_association(): void
    {
        $seats = app(
            SeatMapSeatIdentityService::class
        )->generate(
            $this->document(),
            $this->links()
        );

        foreach ($seats as $seat) {
            $this->assertSame(
                'map_vip',
                $seat['ticketTypeId']
            );
        }
    }

    public function test_seat_key_matches_frontend_convention(): void
    {
        $seats = app(
            SeatMapSeatIdentityService::class
        )->generate(
            $this->document(),
            $this->links()
        );

        $this->assertSame(
            'vip-left:A:1',
            $seats[0]['seatKey']
        );

        $this->assertSame(
            'vip-left:E:10',
            $seats[49]['seatKey']
        );
    }

    public function test_rows_after_z_are_supported(): void
    {
        $document = [
            'elements' => [
                [
                    'id' => 'vip-left',
                    'kind' => 'numbered',
                    'rows' => 30,
                    'columns' => 1,
                ],
            ],
        ];

        $seats = app(
            SeatMapSeatIdentityService::class
        )->generate(
            $document,
            $this->links()
        );

        $this->assertSame('Z', $seats[25]['row']);
        $this->assertSame('AA', $seats[26]['row']);
        $this->assertSame('AD', $seats[29]['row']);
    }

    public function test_missing_ticket_association_is_rejected(): void
    {
        $this->expectException(
            ValidationException::class
        );

        app(
            SeatMapSeatIdentityService::class
        )->generate(
            $this->document(),
            []
        );
    }

    public function test_duplicate_association_is_rejected(): void
    {
        $links = $this->links();

        $links[] = $links[0];

        $this->expectException(
            ValidationException::class
        );

        app(
            SeatMapSeatIdentityService::class
        )->generate(
            $this->document(),
            $links
        );
    }

    public function test_invalid_number_of_rows_is_rejected(): void
    {
        $document = $this->document();

        $document['elements'][0]['rows'] = 31;

        $this->expectException(
            ValidationException::class
        );

        app(
            SeatMapSeatIdentityService::class
        )->generate(
            $document,
            $this->links()
        );
    }

    public function test_duplicate_elements_are_rejected(): void
    {
        $document = $this->document();

        $document['elements'][] =
            $document['elements'][0];

        $this->expectException(
            ValidationException::class
        );

        app(
            SeatMapSeatIdentityService::class
        )->generate(
            $document,
            $this->links()
        );
    }
}