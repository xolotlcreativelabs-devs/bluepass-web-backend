<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\SeatMapSalePeriodValidator;
use DateTimeImmutable;
use DateTimeZone;
use Google\Cloud\Core\Timestamp;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SeatMapSalePeriodValidatorTest extends TestCase
{
    private function service(): SeatMapSalePeriodValidator
    {
        return app(SeatMapSalePeriodValidator::class);
    }

    private function date(string $modifier): string
    {
        return (new DateTimeImmutable(
            'now',
            new DateTimeZone('America/Mexico_City')
        ))
            ->modify($modifier)
            ->format(DATE_ATOM);
    }

    private function event(): array
    {
        return [
            'timezone' => 'America/Mexico_City',

            'date' => $this->date('+30 days'),
        ];
    }

    public function test_optional_period_is_accepted_for_draft(): void
    {
        $result = $this->service()->validate(
            null,
            null,
            []
        );

        $this->assertNull(
            $result['saleStartAt']
        );

        $this->assertNull(
            $result['saleEndAt']
        );
    }

    public function test_valid_period_is_accepted(): void
    {
        $start = $this->date('+1 day');

        $end = $this->date('+20 days');

        $result = $this->service()->validate(
            $start,
            $end,
            $this->event()
        );

        $this->assertSame(
            $start,
            $result['saleStartAt']
        );

        $this->assertSame(
            $end,
            $result['saleEndAt']
        );
    }

    public function test_missing_start_is_rejected(): void
    {
        $this->expectException(
            ValidationException::class
        );

        $this->service()->validate(
            null,
            $this->date('+20 days'),
            $this->event()
        );
    }

    public function test_missing_end_is_rejected(): void
    {
        $this->expectException(
            ValidationException::class
        );

        $this->service()->validate(
            $this->date('+1 day'),
            null,
            $this->event()
        );
    }

    public function test_reversed_period_is_rejected(): void
    {
        $this->expectException(
            ValidationException::class
        );

        $this->service()->validate(
            $this->date('+20 days'),
            $this->date('+1 day'),
            $this->event()
        );
    }

    public function test_equal_dates_are_rejected(): void
    {
        $date = $this->date('+10 days');

        $this->expectException(
            ValidationException::class
        );

        $this->service()->validate(
            $date,
            $date,
            $this->event()
        );
    }

    public function test_sales_after_event_start_are_rejected(): void
    {
        $this->expectException(
            ValidationException::class
        );

        $this->service()->validate(
            $this->date('+10 days'),
            $this->date('+40 days'),
            $this->event()
        );
    }

    public function test_expired_sales_are_rejected(): void
    {
        $this->expectException(
            ValidationException::class
        );

        $this->service()->validate(
            $this->date('-10 days'),
            $this->date('-1 day'),
            $this->event()
        );
    }

    public function test_sales_already_started_are_accepted(): void
    {
        $start = $this->date('-1 day');

        $result = $this->service()->validate(
            $start,
            $this->date('+20 days'),
            $this->event()
        );

        $this->assertSame(
            $start,
            $result['saleStartAt']
        );
    }

    public function test_invalid_date_format_is_rejected(): void
    {
        $this->expectException(
            ValidationException::class
        );

        $this->service()->validate(
            'not-a-date',
            $this->date('+20 days'),
            $this->event()
        );
    }

    public function test_invalid_calendar_date_is_rejected(): void
    {
        $this->expectException(
            ValidationException::class
        );

        $this->service()->validate(
            '2099-02-31T12:00:00-06:00',
            $this->date('+20 days'),
            $this->event()
        );
    }

    public function test_missing_timezone_is_rejected(): void
    {
        $event = $this->event();

        unset($event['timezone']);

        $this->expectException(
            ValidationException::class
        );

        $this->service()->validate(
            $this->date('+1 day'),
            $this->date('+20 days'),
            $event
        );
    }

    public function test_wrong_offset_is_rejected(): void
    {
        $start = substr(
            $this->date('+1 day'),
            0,
            -6
        ) . '+09:00';

        $this->expectException(
            ValidationException::class
        );

        $this->service()->validate(
            $start,
            $this->date('+20 days'),
            $this->event()
        );
    }

    public function test_firestore_timestamp_is_supported(): void
    {
        $event = $this->event();

        $event['date'] = new Timestamp(
            new DateTimeImmutable(
                $event['date']
            )
        );

        $result = $this->service()->validate(
            $this->date('+1 day'),
            $this->date('+20 days'),
            $event
        );

        $this->assertNotNull(
            $result['saleEndAt']
        );
    }

    public function test_missing_event_date_is_rejected(): void
    {
        $event = $this->event();

        unset($event['date']);

        $this->expectException(
            ValidationException::class
        );

        $this->service()->validate(
            $this->date('+1 day'),
            $this->date('+20 days'),
            $event
        );
    }
}