<?php

namespace Tests\Feature;

use App\Services\ReportFilterService;
use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tests\TestCase;

class ReportFilterServiceTest extends TestCase
{
    private ReportFilterService $filters;

    protected function setUp(): void
    {
        parent::setUp();

        $this->filters = new ReportFilterService();
    }

    private function validate(
        array $params = [],
        array $statuses = [],
        bool $pagination = true
    ): array {
        $request = Request::create(
            '/api/test',
            'GET',
            $params
        );

        return $this->filters->validate(
            $request,
            $statuses,
            $pagination
        );
    }

    private function timestamp(string $date): Timestamp
    {
        return new Timestamp(
            new DateTimeImmutable($date)
        );
    }

    public function test_default_filters(): void
    {
        $filters = $this->validate();

        $this->assertNull($filters['eventId']);
        $this->assertNull($filters['from']);
        $this->assertNull($filters['to']);
        $this->assertNull($filters['status']);

        $this->assertSame(1, $filters['page']);
        $this->assertSame(20, $filters['limit']);

        $this->assertSame(
            'America/Mexico_City',
            $filters['timezone']
        );

        $this->assertFalse(
            $this->filters->hasPeriod($filters)
        );
    }

    public function test_valid_event_identifier(): void
    {
        $filters = $this->validate([
            'eventId' => 'evento-123_demo',
        ]);

        $this->assertSame(
            'evento-123_demo',
            $filters['eventId']
        );
    }

    public function test_invalid_event_identifier_is_rejected(): void
    {
        $this->expectException(
            InvalidArgumentException::class
        );

        $this->validate([
            'eventId' => 'evento/invalido',
        ]);
    }

    public function test_array_event_identifier_is_rejected(): void
    {
        $this->expectException(
            InvalidArgumentException::class
        );

        $this->validate([
            'eventId' => ['evento-1'],
        ]);
    }

    public function test_dates_are_converted_to_utc(): void
    {
        $filters = $this->validate([
            'from' => '2026-12-01',
            'to' => '2026-12-31',
        ]);

        $this->assertSame(
            '2026-12-01T06:00:00+00:00',
            $filters['fromAt']->format(DATE_ATOM)
        );

        $this->assertSame(
            '2027-01-01T06:00:00+00:00',
            $filters['toExclusive']->format(DATE_ATOM)
        );
    }

    public function test_single_day_period_is_allowed(): void
    {
        $filters = $this->validate([
            'from' => '2026-12-04',
            'to' => '2026-12-04',
        ]);

        $this->assertSame(
            '2026-12-04T06:00:00+00:00',
            $filters['fromAt']->format(DATE_ATOM)
        );

        $this->assertSame(
            '2026-12-05T06:00:00+00:00',
            $filters['toExclusive']->format(DATE_ATOM)
        );
    }

    public function test_only_start_date_is_allowed(): void
    {
        $filters = $this->validate([
            'from' => '2026-12-01',
        ]);

        $this->assertNotNull(
            $filters['fromAt']
        );

        $this->assertNull(
            $filters['toExclusive']
        );
    }

    public function test_only_end_date_is_allowed(): void
    {
        $filters = $this->validate([
            'to' => '2026-12-31',
        ]);

        $this->assertNull(
            $filters['fromAt']
        );

        $this->assertNotNull(
            $filters['toExclusive']
        );
    }

    public function test_reversed_period_is_rejected(): void
    {
        $this->expectException(
            InvalidArgumentException::class
        );

        $this->validate([
            'from' => '2026-12-31',
            'to' => '2026-12-01',
        ]);
    }

    public function test_nonexistent_date_is_rejected(): void
    {
        $this->expectException(
            InvalidArgumentException::class
        );

        $this->validate([
            'from' => '2026-02-30',
        ]);
    }

    public function test_invalid_date_format_is_rejected(): void
    {
        $this->expectException(
            InvalidArgumentException::class
        );

        $this->validate([
            'from' => '04/12/2026',
        ]);
    }

    public function test_leap_year_date_is_supported(): void
    {
        $filters = $this->validate([
            'from' => '2028-02-29',
        ]);

        $this->assertSame(
            '2028-02-29',
            $filters['from']
        );
    }

    public function test_non_leap_year_date_is_rejected(): void
    {
        $this->expectException(
            InvalidArgumentException::class
        );

        $this->validate([
            'from' => '2026-02-29',
        ]);
    }

    public function test_start_boundary_is_included(): void
    {
        $filters = $this->validate([
            'from' => '2026-12-04',
            'to' => '2026-12-04',
        ]);

        $this->assertTrue(
            $this->filters->matchesTimestamp(
                $this->timestamp(
                    '2026-12-04T06:00:00Z'
                ),
                $filters
            )
        );
    }

    public function test_timestamp_before_start_is_excluded(): void
    {
        $filters = $this->validate([
            'from' => '2026-12-04',
        ]);

        $this->assertFalse(
            $this->filters->matchesTimestamp(
                $this->timestamp(
                    '2026-12-04T05:59:59Z'
                ),
                $filters
            )
        );
    }

    public function test_last_second_of_period_is_included(): void
    {
        $filters = $this->validate([
            'to' => '2026-12-04',
        ]);

        $this->assertTrue(
            $this->filters->matchesTimestamp(
                $this->timestamp(
                    '2026-12-05T05:59:59Z'
                ),
                $filters
            )
        );
    }

    public function test_exclusive_end_boundary_is_rejected(): void
    {
        $filters = $this->validate([
            'to' => '2026-12-04',
        ]);

        $this->assertFalse(
            $this->filters->matchesTimestamp(
                $this->timestamp(
                    '2026-12-05T06:00:00Z'
                ),
                $filters
            )
        );
    }

    public function test_missing_timestamp_is_excluded_with_period(): void
    {
        $filters = $this->validate([
            'from' => '2026-12-01',
        ]);

        $this->assertFalse(
            $this->filters->matchesTimestamp(
                null,
                $filters
            )
        );
    }

    public function test_no_period_does_not_exclude_timestamp(): void
    {
        $filters = $this->validate();

        $this->assertTrue(
            $this->filters->matchesTimestamp(
                null,
                $filters
            )
        );
    }

    public function test_event_overlapping_period_is_included(): void
    {
        $filters = $this->validate([
            'from' => '2026-12-04',
            'to' => '2026-12-04',
        ]);

        $event = [
            'date' => $this->timestamp(
                '2026-12-03T20:00:00Z'
            ),
            'endAt' => $this->timestamp(
                '2026-12-04T12:00:00Z'
            ),
        ];

        $this->assertTrue(
            $this->filters->matchesEventPeriod(
                $event,
                $filters
            )
        );
    }

    public function test_event_covering_entire_period_is_included(): void
    {
        $filters = $this->validate([
            'from' => '2026-12-04',
            'to' => '2026-12-04',
        ]);

        $event = [
            'date' => $this->timestamp(
                '2026-12-01T12:00:00Z'
            ),
            'endAt' => $this->timestamp(
                '2026-12-10T12:00:00Z'
            ),
        ];

        $this->assertTrue(
            $this->filters->matchesEventPeriod(
                $event,
                $filters
            )
        );
    }

    public function test_event_outside_period_is_excluded(): void
    {
        $filters = $this->validate([
            'from' => '2026-12-04',
            'to' => '2026-12-04',
        ]);

        $event = [
            'date' => $this->timestamp(
                '2026-12-10T12:00:00Z'
            ),
            'endAt' => $this->timestamp(
                '2026-12-10T18:00:00Z'
            ),
        ];

        $this->assertFalse(
            $this->filters->matchesEventPeriod(
                $event,
                $filters
            )
        );
    }

    public function test_event_ending_at_start_boundary_is_excluded(): void
    {
        $filters = $this->validate([
            'from' => '2026-12-04',
        ]);

        $event = [
            'date' => $this->timestamp(
                '2026-12-03T20:00:00Z'
            ),
            'endAt' => $this->timestamp(
                '2026-12-04T06:00:00Z'
            ),
        ];

        $this->assertFalse(
            $this->filters->matchesEventPeriod(
                $event,
                $filters
            )
        );
    }

    public function test_event_with_invalid_dates_is_excluded(): void
    {
        $filters = $this->validate([
            'from' => '2026-12-01',
        ]);

        $this->assertFalse(
            $this->filters->matchesEventPeriod(
                [
                    'date' => null,
                    'endAt' => null,
                ],
                $filters
            )
        );
    }

    public function test_matching_event_identifier(): void
    {
        $filters = $this->validate([
            'eventId' => 'evento-1',
        ]);

        $this->assertTrue(
            $this->filters->matchesEventId(
                'evento-1',
                $filters
            )
        );

        $this->assertFalse(
            $this->filters->matchesEventId(
                'evento-2',
                $filters
            )
        );
    }

    public function test_valid_status_is_accepted(): void
    {
        $filters = $this->validate(
            ['status' => 'paid'],
            ['pending', 'paid']
        );

        $this->assertSame(
            'paid',
            $filters['status']
        );
    }

    public function test_invalid_status_is_rejected(): void
    {
        $this->expectException(
            InvalidArgumentException::class
        );

        $this->validate(
            ['status' => 'invalid'],
            ['pending', 'paid']
        );
    }

    public function test_unsupported_status_filter_is_rejected(): void
    {
        $this->expectException(
            InvalidArgumentException::class
        );

        $this->validate([
            'status' => 'paid',
        ]);
    }

    public function test_valid_pagination(): void
    {
        $filters = $this->validate([
            'page' => '2',
            'limit' => '50',
        ]);

        $this->assertSame(2, $filters['page']);

        $this->assertSame(50, $filters['limit']);
    }

    public function test_invalid_page_is_rejected(): void
    {
        $this->expectException(
            InvalidArgumentException::class
        );

        $this->validate([
            'page' => '0',
        ]);
    }

    public function test_invalid_limit_is_rejected(): void
    {
        $this->expectException(
            InvalidArgumentException::class
        );

        $this->validate([
            'limit' => '51',
        ]);
    }

    public function test_empty_page_is_rejected(): void
    {
        $this->expectException(
            InvalidArgumentException::class
        );

        $this->validate([
            'page' => '',
        ]);
    }

    public function test_unsupported_pagination_is_rejected(): void
    {
        $this->expectException(
            InvalidArgumentException::class
        );

        $this->validate(
            ['page' => '2'],
            [],
            false
        );
    }

    public function test_seller_scope_override_is_rejected(): void
    {
        $this->expectException(
            InvalidArgumentException::class
        );

        $this->validate([
            'sellerId' => 'otro-vendedor',
        ]);
    }

    public function test_unknown_parameter_is_rejected(): void
    {
        $this->expectException(
            InvalidArgumentException::class
        );

        $this->validate([
            'unknown' => 'value',
        ]);
    }

    public function test_empty_json_body_is_accepted(): void
    {
        foreach (['[]', '{}'] as $content) {
            $request = Request::create(
                '/api/test',
                'GET',
                [],
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                $content
            );

            $filters = $this->filters->validate(
                $request
            );

            $this->assertNull(
                $filters['eventId']
            );
        }
    }

    public function test_json_body_with_fields_is_rejected(): void
    {
        $request = Request::create(
            '/api/test',
            'GET',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            '{"sellerId":"otro-vendedor"}'
        );

        $this->expectException(
            InvalidArgumentException::class
        );

        $this->filters->validate($request);
    }

    public function test_malformed_json_is_rejected(): void
    {
        $request = Request::create(
            '/api/test',
            'GET',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            '{"invalid":'
        );

        $this->expectException(
            InvalidArgumentException::class
        );

        $this->filters->validate($request);
    }

    public function test_public_filters_exclude_internal_objects(): void
    {
        $filters = $this->validate(
            [
                'eventId' => 'evento-1',
                'from' => '2026-12-01',
                'to' => '2026-12-31',
                'status' => 'paid',
            ],
            ['paid']
        );

        $public = $this->filters->publicFilters(
            $filters,
            true
        );

        $this->assertSame([
            'eventId' => 'evento-1',
            'from' => '2026-12-01',
            'to' => '2026-12-31',
            'timezone' => 'America/Mexico_City',
            'status' => 'paid',
        ], $public);
    }
}