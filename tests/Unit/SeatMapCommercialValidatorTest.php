<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\SeatMapAccessAllocationService;
use App\Services\SeatMapCommercialValidator;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SeatMapCommercialValidatorTest extends TestCase
{
    private function document(): array
    {
        return [
            'width' => 1200,
            'height' => 900,
            'elements' => [
                [
                    'id' => 'vip-left',
                    'kind' => 'numbered',
                    'accessCategory' => 'vip',
                    'rows' => 10,
                    'columns' => 10,
                ],
                [
                    'id' => 'vip-right',
                    'kind' => 'numbered',
                    'accessCategory' => 'vip',
                    'rows' => 10,
                    'columns' => 10,
                ],
                [
                    'id' => 'general-zone',
                    'kind' => 'general',
                    'accessCategory' => 'general',
                    'capacity' => 500,
                ],
                [
                    'id' => 'preferente-zone',
                    'kind' => 'general',
                    'accessCategory' => 'preferente',
                    'capacity' => 150,
                ],
                [
                    'id' => 'stage',
                    'kind' => 'stage',
                ],
            ],
        ];
    }

    private function input(): array
    {
        return [
            'revision' => 0,
            'mapRevision' => 1,
            'mode' => 'mixed',
            'prices' => [
                [
                    'categoryId' => 'vip',
                    'price' => 120000,
                    'description' => 'Acceso VIP',
                ],
                [
                    'categoryId' => 'general',
                    'price' => 35000,
                ],
                [
                    'categoryId' => 'preferente',
                    'price' => 70000,
                ],
            ],
        ];
    }

    private function validator(): SeatMapCommercialValidator
    {
        return app(SeatMapCommercialValidator::class);
    }

    public function test_groups_equal_categories(): void
    {
        $result = app(
            SeatMapAccessAllocationService::class
        )->calculate($this->document());

        $this->assertCount(3, $result['allocations']);

        $this->assertSame(
            200,
            $result['allocations'][0]['capacity']
        );

        $this->assertSame(850, $result['total']);
    }

    public function test_calculates_numbered_capacity(): void
    {
        $result = app(
            SeatMapAccessAllocationService::class
        )->calculate($this->document());

        $this->assertSame(200, $result['numbered']);

        $this->assertSame(650, $result['general']);
    }

    public function test_accepts_valid_mixed_configuration(): void
    {
        $result = $this->validator()->validate(
            $this->input(),
            $this->document()
        );

        $this->assertSame('mixed', $result['mode']);

        $this->assertSame(
            850,
            $result['capacity']['total']
        );

        $this->assertCount(3, $result['categories']);
    }

    public function test_preserves_integer_prices(): void
    {
        $result = $this->validator()->validate(
            $this->input(),
            $this->document()
        );

        $this->assertSame(
            120000,
            $result['categories'][0]['price']
        );

        $this->assertSame(
            'MXN',
            $result['currency']
        );
    }

    public function test_accepts_free_access(): void
    {
        $input = $this->input();

        $input['prices'][0]['price'] = 0;

        $result = $this->validator()->validate(
            $input,
            $this->document()
        );

        $this->assertSame(
            0,
            $result['categories'][0]['price']
        );
    }

    public function test_rejects_negative_price(): void
    {
        $input = $this->input();

        $input['prices'][0]['price'] = -1;

        $this->expectException(
            ValidationException::class
        );

        $this->validator()->validate(
            $input,
            $this->document()
        );
    }

    public function test_rejects_missing_category_price(): void
    {
        $input = $this->input();

        array_pop($input['prices']);

        $this->expectException(
            ValidationException::class
        );

        $this->validator()->validate(
            $input,
            $this->document()
        );
    }

    public function test_rejects_unknown_category(): void
    {
        $input = $this->input();

        $input['prices'][] = [
            'categoryId' => 'unknown',
            'price' => 100,
        ];

        $this->expectException(
            ValidationException::class
        );

        $this->validator()->validate(
            $input,
            $this->document()
        );
    }

    public function test_rejects_duplicate_category(): void
    {
        $input = $this->input();

        $input['prices'][] = $input['prices'][0];

        $this->expectException(
            ValidationException::class
        );

        $this->validator()->validate(
            $input,
            $this->document()
        );
    }

    public function test_rejects_client_supplied_capacity(): void
    {
        $input = $this->input();

        $input['prices'][0]['capacity'] = 9999;

        $this->expectException(
            ValidationException::class
        );

        $this->validator()->validate(
            $input,
            $this->document()
        );
    }

    public function test_rejects_inconsistent_mode(): void
    {
        $input = $this->input();

        $input['mode'] = 'numbered';

        $this->expectException(
            ValidationException::class
        );

        $this->validator()->validate(
            $input,
            $this->document()
        );
    }

    public function test_rejects_unassigned_zone(): void
    {
        $document = $this->document();

        unset(
            $document['elements'][0]['accessCategory']
        );

        $this->expectException(
            ValidationException::class
        );

        $this->validator()->validate(
            $this->input(),
            $document
        );
    }

    public function test_rejects_duplicate_element_ids(): void
    {
        $document = $this->document();

        $document['elements'][1]['id'] =
            $document['elements'][0]['id'];

        $this->expectException(
            ValidationException::class
        );

        $this->validator()->validate(
            $this->input(),
            $document
        );
    }

    public function test_rejects_invalid_numbered_distribution(): void
    {
        $document = $this->document();

        $document['elements'][0]['rows'] = 1000;

        $this->expectException(
            ValidationException::class
        );

        $this->validator()->validate(
            $this->input(),
            $document
        );
    }

    public function test_rejects_invalid_general_capacity(): void
    {
        $document = $this->document();

        $document['elements'][2]['capacity'] = -100;

        $this->expectException(
            ValidationException::class
        );

        $this->validator()->validate(
            $this->input(),
            $document
        );
    }

    public function test_groups_custom_category_names(): void
    {
        $document = [
            'elements' => [
                [
                    'id' => 'custom-left',
                    'kind' => 'general',
                    'capacity' => 100,
                    'accessCategory' => 'custom',
                    'accessName' => 'Balcon',
                ],
                [
                    'id' => 'custom-right',
                    'kind' => 'general',
                    'capacity' => 50,
                    'accessCategory' => 'custom',
                    'accessName' => 'BALCON',
                ],
            ],
        ];

        $result = app(
            SeatMapAccessAllocationService::class
        )->calculate($document);

        $this->assertCount(
            1,
            $result['allocations']
        );

        $this->assertSame(
            150,
            $result['allocations'][0]['capacity']
        );

        $this->assertSame(
            'custom:balcon',
            $result['allocations'][0]['categoryId']
        );
    }
}