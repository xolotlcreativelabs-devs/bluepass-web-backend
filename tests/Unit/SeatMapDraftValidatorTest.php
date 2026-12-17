<?php

namespace Tests\Unit;

use App\Services\SeatMapDraftValidator;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SeatMapDraftValidatorTest extends TestCase
{
    private function document(): array
    {
        return [
            'revision' => 0,
            'document' => [
                'width' => 1200,
                'height' => 900,
                'elements' => [
                    [
                        'id' => 'stage-1',
                        'kind' => 'stage',
                        'name' => 'Escenario',
                        'x' => 100,
                        'y' => 50,
                        'rotation' => 0,
                        'color' => '#041451',
                        'width' => 500,
                        'height' => 120,
                    ],
                ],
            ],
        ];
    }

    public function test_valid_draft_is_accepted(): void
    {
        $input = $this->document();

        $result = (new SeatMapDraftValidator())
            ->validate($input);

        $this->assertSame($input, $result);
    }

    public function test_empty_draft_is_accepted(): void
    {
        $input = $this->document();
        $input['document']['elements'] = [];

        $result = (new SeatMapDraftValidator())
            ->validate($input);

        $this->assertSame(
            [],
            $result['document']['elements']
        );
    }

    public function test_duplicate_ids_are_rejected(): void
    {
        $input = $this->document();

        $input['document']['elements'][] =
            $input['document']['elements'][0];

        $this->expectException(
            ValidationException::class
        );

        (new SeatMapDraftValidator())->validate($input);
    }

    public function test_invalid_dimensions_are_rejected(): void
    {
        $input = $this->document();
        $input['document']['width'] = -100;

        $this->expectException(
            ValidationException::class
        );

        (new SeatMapDraftValidator())->validate($input);
    }

    public function test_invalid_revision_is_rejected(): void
    {
        $input = $this->document();
        $input['revision'] = -1;

        $this->expectException(
            ValidationException::class
        );

        (new SeatMapDraftValidator())->validate($input);
    }

    public function test_unauthorized_fields_are_rejected(): void
    {
        $input = $this->document();
        $input['sellerId'] = 'another-seller';

        $this->expectException(
            ValidationException::class
        );

        (new SeatMapDraftValidator())->validate($input);
    }

    public function test_nested_element_data_is_rejected(): void
    {
        $input = $this->document();

        $input['document']['elements'][0]['unexpected'] = [
            'privateData' => true,
        ];

        $this->expectException(
            ValidationException::class
        );

        (new SeatMapDraftValidator())->validate($input);
    }

    public function test_excessive_seat_count_is_rejected(): void
    {
        $input = $this->document();
        $input['document']['elements'] = [];

        for ($i = 0; $i < 9; $i++) {
            $element = $this->document()
                ['document']['elements'][0];

            $element['id'] = 'section-' . $i;
            $element['kind'] = 'numbered';
            $element['rows'] = 30;
            $element['columns'] = 40;

            $input['document']['elements'][] = $element;
        }

        $this->expectException(
            ValidationException::class
        );

        (new SeatMapDraftValidator())->validate($input);
    }
}