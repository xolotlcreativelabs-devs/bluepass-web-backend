<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\EventLocationFormatter;
use PHPUnit\Framework\TestCase;

final class EventLocationFormatterTest extends TestCase
{
    public function test_formats_valid_location(): void
    {
        $this->assertSame([
            'address' => 'Auditorio BluePass',
            'placeId' => 'test-place-id',
        ], EventLocationFormatter::format([
            'address' => ' Auditorio BluePass ',
            'placeId' => ' test-place-id ',
        ]));
    }

    public function test_accepts_address_without_place_id(): void
    {
        $this->assertSame([
            'address' => 'Auditorio BluePass',
            'placeId' => null,
        ], EventLocationFormatter::format([
            'address' => 'Auditorio BluePass',
        ]));
    }

    public function test_accepts_place_id_without_address(): void
    {
        $this->assertSame([
            'address' => null,
            'placeId' => 'test-place-id',
        ], EventLocationFormatter::format([
            'placeId' => 'test-place-id',
        ]));
    }

    public function test_supports_legacy_events(): void
    {
        $this->assertNull(
            EventLocationFormatter::format(null)
        );

        $this->assertNull(
            EventLocationFormatter::format([])
        );
    }

    public function test_rejects_invalid_location_values(): void
    {
        $this->assertNull(
            EventLocationFormatter::format('invalid')
        );

        $this->assertNull(
            EventLocationFormatter::format([
                'address' => [],
                'placeId' => 123,
            ])
        );

        $this->assertNull(
            EventLocationFormatter::format([
                'address' => '   ',
                'placeId' => '',
            ])
        );
    }

    public function test_rejects_excessive_lengths(): void
    {
        $this->assertNull(
            EventLocationFormatter::format([
                'address' => str_repeat('a', 501),
                'placeId' => str_repeat('b', 513),
            ])
        );
    }

    public function test_does_not_expose_unknown_fields(): void
    {
        $this->assertSame([
            'address' => 'Auditorio BluePass',
            'placeId' => null,
        ], EventLocationFormatter::format([
            'address' => 'Auditorio BluePass',
            'internalData' => 'private',
            'sellerId' => 'seller-test',
        ]));
    }
}