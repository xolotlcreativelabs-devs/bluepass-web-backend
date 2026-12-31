<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\EventAccessSetupService;
use App\Services\SeatMapCommercialService;
use App\Services\SeatMapInventoryGenerationService;
use DateTimeImmutable;
use DateTimeZone;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SeatMapInventoryGenerationTest extends TestCase
{
    private FirestoreClient $firestore;

    private SeatMapInventoryGenerationService $service;

    private string $uid;

    private string $eventId;

    private array $users = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (
            !app()->environment('testing') ||
            getenv('FIRESTORE_EMULATOR_HOST')
                !== '127.0.0.1:8080' ||
            getenv('GOOGLE_CLOUD_PROJECT')
                !== 'demo-bluepass-hu04'
        ) {
            $this->markTestSkipped(
                'Firestore Emulator requerido.'
            );
        }

        $this->firestore = app(
            FirestoreClient::class
        );

        if (
            $this->firestore
                ->collection('events')
                ->document('environment-check')
                ->name()
                !== 'projects/demo-bluepass-hu04/databases/(default)/documents/events/environment-check'
        ) {
            $this->markTestSkipped(
                'Proyecto de pruebas incorrecto.'
            );
        }

        $this->service = app(
            SeatMapInventoryGenerationService::class
        );

        $prefix = 'map-inventory-' . Str::uuid();

        $this->uid = $prefix . '-seller';

        $this->eventId = $prefix . '-event';

        $this->createUser($this->uid);

        $this->eventRef()->set([
            'sellerId' => $this->uid,

            'name' => 'Evento de inventario',

            'status' => 'draft',

            'timezone' => 'America/Mexico_City',

            'date' => new Timestamp(
                new DateTimeImmutable(
                    $this->date('+30 days')
                )
            ),
        ]);

        $elements = [
            [
                'id' => 'vip-left',

                'kind' => 'numbered',

                'name' => 'VIP izquierda',

                'accessCategory' => 'vip',

                'rows' => 10,

                'columns' => 10,
            ],

            [
                'id' => 'vip-right',

                'kind' => 'numbered',

                'name' => 'VIP derecha',

                'accessCategory' => 'vip',

                'rows' => 10,

                'columns' => 10,
            ],

            [
                'id' => 'general-zone',

                'kind' => 'general',

                'name' => 'General',

                'accessCategory' => 'general',

                'capacity' => 500,
            ],
        ];

        foreach ($elements as $index => &$element) {
            $element += [
                'x' => 100 + $index * 350,

                'y' => 200,

                'width' => 300,

                'height' => 200,

                'rotation' => 0,

                'color' => '#002e89',

                'ticketTypeId' => null,
            ];
        }

        unset($element);

        $this->eventRef()
            ->collection('seatMaps')
            ->document('draft')
            ->set([
                'schemaVersion' => 1,

                'eventId' => $this->eventId,

                'sellerId' => $this->uid,

                'status' => 'draft',

                'revision' => 1,

                'elementCount' => 3,

                'documentJson' => json_encode([
                    'width' => 1200,

                    'height' => 900,

                    'elements' => $elements,
                ], JSON_THROW_ON_ERROR),
            ]);

        $setup = app(
            EventAccessSetupService::class
        )->save(
            $this->firestore,
            $this->uid,
            $this->eventId,
            [
                'revision' => 0,

                'mode' => 'mixed',

                'layout' => 'map',

                'mapRevision' => 1,
            ]
        );

        $this->assertSame(
            200,
            $setup['code']
        );

        $commercial = app(
            SeatMapCommercialService::class
        )->save(
            $this->firestore,
            $this->uid,
            $this->eventId,
            [
                'revision' => 0,

                'mapRevision' => 1,

                'mode' => 'mixed',

                'prices' => [
                    [
                        'categoryId' => 'vip',

                        'price' => 120000,

                        'saleStartAt' =>
                            $this->date('+1 day'),

                        'saleEndAt' =>
                            $this->date('+20 days'),
                    ],
                    [
                        'categoryId' => 'general',

                        'price' => 35000,

                        'saleStartAt' =>
                            $this->date('+2 days'),

                        'saleEndAt' =>
                            $this->date('+25 days'),
                    ],
                ],
            ]
        );

        $this->assertSame(
            200,
            $commercial['code']
        );
    }

    private function date(
        string $modifier
    ): string {
        return (new DateTimeImmutable(
            'now',
            new DateTimeZone(
                'America/Mexico_City'
            )
        ))
            ->modify($modifier)
            ->format(DATE_ATOM);
    }

    private function createUser(
        string $uid,
        string $role = 'seller',
        string $status = 'active'
    ): void {
        $this->firestore
            ->collection('users')
            ->document($uid)
            ->set([
                'authSubject' => $uid,

                'role' => $role,

                'status' => $status,
            ]);

        $this->users[] = $uid;
    }

    private function eventRef()
    {
        return $this->firestore
            ->collection('events')
            ->document($this->eventId);
    }

    private function configRef()
    {
        return $this->eventRef()
            ->collection('accessConfigurations')
            ->document('draft');
    }

    private function manifestRef()
    {
        return $this->eventRef()
            ->collection('accessInventory')
            ->document('current');
    }

    private function payload(): array
    {
        return [
            'setupRevision' => 1,

            'mapRevision' => 1,

            'configurationRevision' => 1,
        ];
    }

    private function generate(
        ?array $input = null,
        ?string $uid = null
    ): array {
        return $this->service->generate(
            $this->firestore,
            $uid ?? $this->uid,
            $this->eventId,
            $input ?? $this->payload()
        );
    }

    private function ticketCount(): int
    {
        return iterator_count(
            $this->eventRef()
                ->collection('ticketTypes')
                ->documents()
        );
    }

    public function test_generated_sale_periods_can_be_updated(): void
    {
        $this->assertSame(200, $this->generate()['code']);

        $before = $this->configRef()->snapshot()->data();

        $prices = [];

        foreach ($before['categories'] as $category) {
            $prices[] = [
                'categoryId' => $category['categoryId'],
                'price' => $category['price'],
                'description' => $category['description'] ?? '',
                'saleStartAt' => $this->date('+3 days'),
                'saleEndAt' => $this->date('+28 days'),
            ];
        }

        $result = app(SeatMapCommercialService::class)->save(
            $this->firestore,
            $this->uid,
            $this->eventId,
            [
                'revision' => $before['revision'],
                'mapRevision' => $before['mapRevision'],
                'mode' => $before['mode'],
                'prices' => $prices,
            ]
        );

        // Incomplete inventory must remain protected.
        $this->assertSame(409, $result['code']);
        $this->assertSame(
            $before['revision'],
            $this->configRef()->snapshot()->data()['revision']
        );
        $this->assertSame(2, $this->ticketCount());
    }

    public function test_ready_inventory_sale_periods_update(): void
    {
        $this->assertSame(200, $this->generate()['code']);
        $this->generateSeats();

        $before = $this->configRef()->snapshot()->data();
        $manifest = $this->manifestRef()->snapshot()->data();

        $this->assertSame('ready', $manifest['status']);

        $start = $this->date('+3 days');
        $end = $this->date('+28 days');

        $prices = [];

        foreach ($before['categories'] as $category) {
            $prices[] = [
                'categoryId' => $category['categoryId'],
                'price' => $category['price'],
                'description' => $category['description'] ?? '',
                'saleStartAt' => $start,
                'saleEndAt' => $end,
            ];
        }

        $result = app(SeatMapCommercialService::class)->save(
            $this->firestore,
            $this->uid,
            $this->eventId,
            [
                'revision' => $before['revision'],
                'mapRevision' => $before['mapRevision'],
                'mode' => $before['mode'],
                'prices' => $prices,
            ]
        );

        $this->assertSame(
            200,
            $result['code'],
            json_encode($result)
        );

        $after = $this->configRef()->snapshot()->data();
        $updatedManifest = $this->manifestRef()->snapshot()->data();

        $this->assertSame(
            $before['revision'] + 1,
            $after['revision']
        );

        $this->assertSame(
            $after['revision'],
            $updatedManifest['configurationRevision']
        );

        $this->assertSame(
            $before['capacity'],
            $after['capacity']
        );

        $this->assertTrue($after['inventoryGenerated']);
        $this->assertFalse($updatedManifest['salesEnabled']);

        $this->assertSame(2, $this->ticketCount());

        $this->assertSame(
            200,
            iterator_count(
                $this->eventRef()
                    ->collection('seats')
                    ->documents()
            )
        );

        foreach ($this->eventRef()->collection('ticketTypes')->documents() as $ticket) {
            $data = $ticket->data();

            $this->assertSame('inactive', $data['status']);
            $this->assertSame(0, $data['sold']);
            $this->assertSame(0, $data['reserved']);

            $this->assertSame(
                (new DateTimeImmutable($start))->getTimestamp(),
                $data['saleStartAt']->get()->getTimestamp()
            );

            $this->assertSame(
                (new DateTimeImmutable($end))->getTimestamp(),
                $data['saleEndAt']->get()->getTimestamp()
            );
        }
    }

    public function test_inventory_can_be_generated(): void
    {
        $result = $this->generate();

        $this->assertSame(
            200,
            $result['code']
        );

        $this->assertTrue(
            $result['generated']
        );

        $this->assertTrue(
            $result['changed']
        );

        $this->assertSame(
            2,
            $this->ticketCount()
        );
    }

    public function test_equal_categories_are_grouped(): void
    {
        $result = $this->generate();

        $types = array_column(
            $result['inventory']['ticketTypes'],
            null,
            'categoryId'
        );

        $this->assertSame(
            200,
            $types['vip']['capacity']
        );

        $this->assertSame(
            500,
            $types['general']['capacity']
        );

        $this->assertSame(
            700,
            $result['inventory']['capacity']['total']
        );
    }

    public function test_generated_tickets_preserve_prices(): void
    {
        $this->generate();

        $vip = $this->eventRef()
            ->collection('ticketTypes')
            ->document(
                'map_' . hash('sha256', 'vip')
            )
            ->snapshot()
            ->data();

        $this->assertSame(
            120000,
            $vip['price']
        );

        $this->assertSame(
            'MXN',
            $vip['currency']
        );

        $this->assertInstanceOf(
            Timestamp::class,
            $vip['saleStartAt']
        );
    }

    public function test_initial_inventory_is_consistent(): void
    {
        $this->generate();

        foreach (
            $this->eventRef()
                ->collection('ticketTypes')
                ->documents() as $ticket
        ) {
            $data = $ticket->data();

            $this->assertSame(
                0,
                $data['sold']
            );

            $this->assertSame(
                0,
                $data['reserved']
            );

            $this->assertSame(
                'inactive',
                $data['status']
            );
        }
    }

    public function test_generation_is_idempotent(): void
    {
        $first = $this->generate();

        $second = $this->generate();

        $this->assertTrue(
            $first['changed']
        );

        $this->assertFalse(
            $second['changed']
        );

        $this->assertSame(
            2,
            $this->ticketCount()
        );
    }

    public function test_existing_manual_inventory_is_preserved(): void
    {
        $ticket = $this->eventRef()
            ->collection('ticketTypes')
            ->document('manual-ticket');

        $data = [
            'name' => 'Manual',

            'capacity' => 100,

            'sold' => 25,

            'reserved' => 5,
        ];

        $ticket->set($data);

        $result = $this->generate();

        $this->assertSame(
            409,
            $result['code']
        );

        $this->assertSame(
            $data,
            $ticket->snapshot()->data()
        );

        $this->assertFalse(
            $this->manifestRef()
                ->snapshot()
                ->exists()
        );
    }

    public function test_stale_revision_is_rejected(): void
    {
        $input = $this->payload();

        $input['mapRevision'] = 2;

        $result = $this->generate($input);

        $this->assertSame(
            409,
            $result['code']
        );

        $this->assertSame(
            0,
            $this->ticketCount()
        );
    }

    public function test_foreign_seller_is_rejected(): void
    {
        $other = $this->uid . '-other';

        $this->createUser($other);

        $result = $this->generate(
            null,
            $other
        );

        $this->assertSame(
            404,
            $result['code']
        );
    }

    public function test_customer_is_rejected(): void
    {
        $customer = $this->uid . '-customer';

        $this->createUser(
            $customer,
            'customer'
        );

        $this->assertSame(
            403,
            $this->generate(
                null,
                $customer
            )['code']
        );
    }

    public function test_inactive_seller_is_rejected(): void
    {
        $this->firestore
            ->collection('users')
            ->document($this->uid)
            ->update([
                [
                    'path' => 'status',

                    'value' => 'inactive',
                ],
            ]);

        $this->assertSame(
            403,
            $this->generate()['code']
        );
    }

    public function test_published_event_is_rejected(): void
    {
        $this->eventRef()->update([
            [
                'path' => 'status',

                'value' => 'published',
            ],
        ]);

        $this->assertSame(
            409,
            $this->generate()['code']
        );
    }

    public function test_missing_periods_are_rejected(): void
    {
        $data = $this->configRef()
            ->snapshot()
            ->data();

        $categories = $data['categories'];

        $categories[0]['saleStartAt'] = null;

        $this->configRef()->update([
            [
                'path' => 'categories',

                'value' => $categories,
            ],
        ]);

        $this->expectException(
            ValidationException::class
        );

        $this->generate();
    }

    public function test_generated_configuration_remains_readable(): void
    {
        $this->generate();

        $result = app(
            SeatMapCommercialService::class
        )->show(
            $this->firestore,
            $this->uid,
            $this->eventId
        );

        $this->assertSame(
            200,
            $result['code']
        );

        $this->assertTrue(
            $result['configuration']['inventoryGenerated']
        );
    }

    public function test_inventory_manifest_can_be_retrieved(): void
    {
        $this->generate();

        $result = $this->service->show(
            $this->firestore,
            $this->uid,
            $this->eventId
        );

        $this->assertTrue(
            $result['generated']
        );

        $this->assertSame(
            'prepared',
            $result['inventory']['status']
        );

        $this->assertFalse(
            $result['inventory']['salesEnabled']
        );
    }

    public function test_generation_is_audited_once(): void
    {
        $this->generate();

        $this->generate();

        $matches = 0;

        foreach (
            $this->firestore
                ->collection('audit_logs')
                ->where(
                    'eventId',
                    '=',
                    $this->eventId
                )
                ->documents() as $audit
        ) {
            if (
                ($audit->data()['action'] ?? null)
                    === 'seat_map_inventory_generated'
            ) {
                $matches++;
            }
        }

        $this->assertSame(
            1,
            $matches
        );
    }

    public function test_unknown_input_is_rejected(): void
    {
        $input = $this->payload();

        $input['capacity'] = 999999;

        $this->expectException(
            ValidationException::class
        );

        $this->generate($input);
    }

    private function generateSeats(): array
    {
        $service = app(
            \App\Services\SeatMapSeatGenerationService::class
        );

        for ($attempt = 0; $attempt < 1001; $attempt++) {
            $result = $service->generate(
                $this->firestore,
                $this->uid,
                $this->eventId,
                ['mapRevision' => 1]
            );

            if (
                $result['code'] !== 200 ||
                ($result['completed'] ?? false)
            ) {
                return $result;
            }
        }

        $this->fail('Seat generation did not complete.');
    }

    public function test_numbered_seats_are_generated(): void
    {
        $this->generate();

        $result = $this->generateSeats();

        $this->assertSame(200, $result['code']);
        $this->assertSame(200, $result['total']);
        $this->assertTrue($result['completed']);

        $this->assertSame(
            200,
            iterator_count(
                $this->eventRef()
                    ->collection('seats')
                    ->documents()
            )
        );
    }

    public function test_seat_generation_is_idempotent(): void
    {
        $this->generate();

        $first = $this->generateSeats();
        $second = $this->generateSeats();

        $this->assertSame($first, $second);

        $this->assertSame(
            200,
            iterator_count(
                $this->eventRef()
                    ->collection('seats')
                    ->documents()
            )
        );
    }

    public function test_seats_require_commercial_inventory(): void
    {
        $result = $this->generateSeats();

        $this->assertSame(409, $result['code']);
    }

    public function test_seats_do_not_enable_sales(): void
    {
        $this->generate();

        $this->generateSeats();

        $inventory = $this->manifestRef()
            ->snapshot()
            ->data();

        $this->assertTrue($inventory['seatsGenerated']);
        $this->assertFalse($inventory['salesEnabled']);
        $this->assertSame('ready', $inventory['status']);
    }

    public function test_generated_seats_start_available(): void
    {
        $this->generate();

        $this->generateSeats();

        foreach (
            $this->eventRef()
                ->collection('seats')
                ->documents() as $seat
        ) {
            $data = $seat->data();

            $this->assertSame('available', $data['status']);
            $this->assertNull($data['reservationId']);
            $this->assertNull($data['orderId']);
        }
    }

    public function test_changed_map_blocks_seat_generation(): void
    {
        $this->generate();

        $this->eventRef()
            ->collection('seatMaps')
            ->document('draft')
            ->update([
                [
                    'path' => 'revision',
                    'value' => 2,
                ],
            ]);

        $result = $this->generateSeats();

        $this->assertSame(409, $result['code']);
    }

    private function seatAvailability(
        string $elementId = 'vip-left',
        ?string $uid = null
    ): array {
        return app(
            \App\Services\SeatMapAvailabilityService::class
        )->seller(
            $this->firestore,
            $uid ?? $this->uid,
            $this->eventId,
            $elementId
        );
    }

    public function test_seller_can_query_seat_availability(): void
    {
        $this->generate();
        $this->generateSeats();

        $result = $this->seatAvailability();

        $this->assertSame(200, $result['code']);
        $this->assertSame(100, $result['capacity']);
        $this->assertCount(100, $result['seats']);
        $this->assertSame(100, $result['counts']['available']);
        $this->assertSame(0, $result['counts']['reserved']);
        $this->assertSame(0, $result['counts']['sold']);
        $this->assertFalse($result['salesEnabled']);
    }

    public function test_seat_availability_preserves_row_order(): void
    {
        $this->generate();
        $this->generateSeats();

        $result = $this->seatAvailability();

        $this->assertSame('A1', $result['seats'][0]['label']);
        $this->assertSame('A10', $result['seats'][9]['label']);
        $this->assertSame('B1', $result['seats'][10]['label']);
        $this->assertSame('J10', $result['seats'][99]['label']);
    }

    public function test_seat_availability_requires_prepared_inventory(): void
    {
        $this->generate();

        $this->assertSame(
            409,
            $this->seatAvailability()['code']
        );
    }

    public function test_foreign_seller_cannot_query_seats(): void
    {
        $other = $this->uid . '-availability-other';

        $this->createUser($other);

        $this->assertSame(
            404,
            $this->seatAvailability('vip-left', $other)['code']
        );
    }

    public function test_customer_cannot_use_seller_seat_availability(): void
    {
        $customer = $this->uid . '-availability-customer';

        $this->createUser($customer, 'customer');

        $this->assertSame(
            403,
            $this->seatAvailability(
                'vip-left',
                $customer
            )['code']
        );
    }

    public function test_availability_does_not_expose_reservation_ids(): void
    {
        $this->generate();
        $this->generateSeats();

        $result = $this->seatAvailability();

        foreach ($result['seats'] as $seat) {
            $this->assertArrayNotHasKey('reservationId', $seat);
            $this->assertArrayNotHasKey('orderId', $seat);
            $this->assertArrayNotHasKey('userId', $seat);
        }
    }

    public function test_general_section_is_not_numbered(): void
    {
        $this->generate();
        $this->generateSeats();

        $this->assertSame(
            404,
            $this->seatAvailability('general-zone')['code']
        );
    }

    public function test_incomplete_section_is_rejected(): void
    {
        $this->generate();
        $this->generateSeats();

        $this->eventRef()
            ->collection('seats')
            ->document(
                'seat_' . hash('sha256', 'vip-left:A:1')
            )
            ->delete();

        $this->assertSame(
            409,
            $this->seatAvailability()['code']
        );
    }

    private function prepareSeatLifecycleFixture(): array
    {
        $this->generate();
        $this->generateSeats();

        $section = $this->seatAvailability();

        $this->assertSame(200, $section['code']);

        $seat = $section['seats'][0];

        return [
            'seatId' => $seat['id'],
            'items' => [
                [
                    'ticketTypeId' => $seat['ticketTypeId'],
                    'quantity' => 1,
                    'seatIds' => [$seat['id']],
                ],
            ],
        ];
    }

    private function reserveLifecycleSeat(
        array $fixture,
        string $reservationId
    ): void {
        $service = app(
            \App\Services\SeatReservationLifecycleService::class
        );

        $this->firestore->runTransaction(
            function (
                \Google\Cloud\Firestore\Transaction $tx
            ) use (
                $service,
                $fixture,
                $reservationId
            ): void {
                $prepared = $service->prepareReservation(
                    $tx,
                    $this->eventRef(),
                    $fixture['items'],
                    1
                );

                $now = new \DateTimeImmutable();

                $service->reserve(
                    $tx,
                    $prepared,
                    $reservationId,
                    $now->modify('+10 minutes'),
                    $now
                );
            }
        );
    }

    public function test_individual_seat_can_be_reserved(): void
    {
        $fixture = $this->prepareSeatLifecycleFixture();

        $this->reserveLifecycleSeat(
            $fixture,
            'reservation-test'
        );

        $seat = $this->eventRef()
            ->collection('seats')
            ->document($fixture['seatId'])
            ->snapshot()
            ->data();

        $this->assertSame('reserved', $seat['status']);
        $this->assertSame(
            'reservation-test',
            $seat['reservationId']
        );
    }

    public function test_same_seat_cannot_be_reserved_twice(): void
    {
        $fixture = $this->prepareSeatLifecycleFixture();

        $this->reserveLifecycleSeat(
            $fixture,
            'reservation-one'
        );

        $this->expectException(\DomainException::class);

        $this->reserveLifecycleSeat(
            $fixture,
            'reservation-two'
        );
    }

    public function test_reserved_seat_can_be_released(): void
    {
        $fixture = $this->prepareSeatLifecycleFixture();

        $this->reserveLifecycleSeat(
            $fixture,
            'reservation-release'
        );

        $service = app(
            \App\Services\SeatReservationLifecycleService::class
        );

        $this->firestore->runTransaction(
            function (
                \Google\Cloud\Firestore\Transaction $tx
            ) use ($service, $fixture): void {
                $prepared = $service->prepareExistingReservation(
                    $tx,
                    $this->eventRef(),
                    $fixture['items'],
                    1,
                    'reservation-release'
                );

                $service->release(
                    $tx,
                    $prepared,
                    new \DateTimeImmutable()
                );
            }
        );

        $seat = $this->eventRef()
            ->collection('seats')
            ->document($fixture['seatId'])
            ->snapshot()
            ->data();

        $this->assertSame('available', $seat['status']);
        $this->assertNull($seat['reservationId']);
        $this->assertNull($seat['reservedUntil']);

        $this->reserveLifecycleSeat(
            $fixture,
            'reservation-new'
        );

        $this->assertSame(
            'reserved',
            $this->eventRef()
                ->collection('seats')
                ->document($fixture['seatId'])
                ->snapshot()
                ->data()['status']
        );
    }

    public function test_foreign_reservation_cannot_release_seat(): void
    {
        $fixture = $this->prepareSeatLifecycleFixture();

        $this->reserveLifecycleSeat(
            $fixture,
            'reservation-owner'
        );

        $service = app(
            \App\Services\SeatReservationLifecycleService::class
        );

        $this->expectException(\DomainException::class);

        $this->firestore->runTransaction(
            function (
                \Google\Cloud\Firestore\Transaction $tx
            ) use ($service, $fixture): void {
                $service->prepareExistingReservation(
                    $tx,
                    $this->eventRef(),
                    $fixture['items'],
                    1,
                    'reservation-foreign'
                );
            }
        );
    }

    public function test_reserved_seat_can_be_marked_sold(): void
    {
        $fixture = $this->prepareSeatLifecycleFixture();

        $this->reserveLifecycleSeat(
            $fixture,
            'reservation-sale'
        );

        $service = app(
            \App\Services\SeatReservationLifecycleService::class
        );

        $this->firestore->runTransaction(
            function (
                \Google\Cloud\Firestore\Transaction $tx
            ) use ($service, $fixture): void {
                $prepared = $service->prepareExistingReservation(
                    $tx,
                    $this->eventRef(),
                    $fixture['items'],
                    1,
                    'reservation-sale'
                );

                $service->sell(
                    $tx,
                    $prepared,
                    'order-test',
                    new \DateTimeImmutable()
                );
            }
        );

        $seat = $this->eventRef()
            ->collection('seats')
            ->document($fixture['seatId'])
            ->snapshot()
            ->data();

        $this->assertSame('sold', $seat['status']);
        $this->assertSame('order-test', $seat['orderId']);
        $this->assertNull($seat['reservedUntil']);
    }

    public function test_sold_seat_cannot_be_reserved_again(): void
    {
        $fixture = $this->prepareSeatLifecycleFixture();

        $this->eventRef()
            ->collection('seats')
            ->document($fixture['seatId'])
            ->update([
                [
                    'path' => 'status',
                    'value' => 'sold',
                ],
                [
                    'path' => 'orderId',
                    'value' => 'order-existing',
                ],
            ]);

        $this->expectException(\DomainException::class);

        $this->reserveLifecycleSeat(
            $fixture,
            'reservation-invalid'
        );
    }

    public function test_seat_cannot_use_a_different_ticket_type(): void
    {
        $fixture = $this->prepareSeatLifecycleFixture();

        $fixture['items'][0]['ticketTypeId'] =
            'wrong-ticket';

        $this->expectException(\DomainException::class);

        $this->reserveLifecycleSeat(
            $fixture,
            'reservation-invalid'
        );
    }

    private function commercialReservation(
        string $customer,
        array $items,
        string $key = 'seat-reservation-test'
    ): array {
        return app(
            \App\Services\SeatMapReservationService::class
        )->create(
            $this->firestore,
            $customer,
            $this->eventId,
            $key,
            [
                'mapRevision' => 1,
                'items' => $items,
            ]
        );
    }

    public function test_commercial_reservation_requires_publication(): void
    {
        $fixture = $this->prepareSeatLifecycleFixture();

        $customer = $this->uid . '-reservation-customer';

        $this->createUser($customer, 'customer');

        $result = $this->commercialReservation(
            $customer,
            $fixture['items']
        );

        $this->assertSame(404, $result['code']);

        $this->assertSame(
            'available',
            $this->eventRef()
                ->collection('seats')
                ->document($fixture['seatId'])
                ->snapshot()
                ->data()['status']
        );
    }

    public function test_commercial_reservation_requires_enabled_sales(): void
    {
        $fixture = $this->prepareSeatLifecycleFixture();

        $customer = $this->uid . '-reservation-customer';

        $this->createUser($customer, 'customer');

        $this->eventRef()->update([
            [
                'path' => 'status',
                'value' => 'published',
            ],
        ]);

        $result = $this->commercialReservation(
            $customer,
            $fixture['items']
        );

        $this->assertSame(409, $result['code']);

        $this->assertSame(
            'available',
            $this->eventRef()
                ->collection('seats')
                ->document($fixture['seatId'])
                ->snapshot()
                ->data()['status']
        );
    }

    public function test_seller_cannot_create_customer_seat_reservation(): void
    {
        $fixture = $this->prepareSeatLifecycleFixture();

        $result = $this->commercialReservation(
            $this->uid,
            $fixture['items']
        );

        $this->assertSame(403, $result['code']);
    }

    public function test_commercial_reservation_rejects_duplicate_seats(): void
    {
        $seatId = 'seat_' . hash('sha256', 'seat-test');

        $result = $this->commercialReservation(
            $this->uid,
            [
                [
                    'ticketTypeId' => 'vip',
                    'quantity' => 2,
                    'seatIds' => [$seatId, $seatId],
                ],
            ]
        );

        $this->assertSame(422, $result['code']);
    }

    public function test_commercial_reservation_rejects_invalid_key(): void
    {
        $result = $this->commercialReservation(
            $this->uid,
            [
                [
                    'ticketTypeId' => 'vip',
                    'quantity' => 1,
                ],
            ],
            'x'
        );

        $this->assertSame(422, $result['code']);
    }

    public function test_commercial_reservation_rejects_client_price(): void
    {
        $result = $this->commercialReservation(
            $this->uid,
            [
                [
                    'ticketTypeId' => 'vip',
                    'quantity' => 1,
                    'price' => 1,
                ],
            ]
        );

        $this->assertSame(422, $result['code']);
    }

    private function prepareCommercialReleaseFixture(): array
    {
        $fixture = $this->prepareSeatLifecycleFixture();

        $reservationId = 'commercial-release-test';

        $typeId = $fixture['items'][0]['ticketTypeId'];

        $seatId = $fixture['seatId'];

        $now = new \DateTimeImmutable();

        $expiresAt = $now->modify('+10 minutes');

        $timestamp = new \Google\Cloud\Core\Timestamp($now);

        $expiration = new \Google\Cloud\Core\Timestamp(
            $expiresAt
        );

        $reservation = [
            'schemaVersion' => 1,
            'source' => 'seat_map',
            'eventId' => $this->eventId,
            'sellerId' => $this->uid,
            'userId' => $this->uid . '-release-customer',
            'mapRevision' => 1,
            'items' => [
                [
                    'ticketTypeId' => $typeId,
                    'quantity' => 1,
                    'seatIds' => [$seatId],
                    'generalQuantity' => 0,
                    'unitPrice' => 10000,
                    'currency' => 'MXN',
                ],
            ],
            'quantity' => 1,
            'generalQuantity' => 0,
            'numberedQuantity' => 1,
            'currency' => 'MXN',
            'status' => 'active',
            'orderId' => null,
            'createdAt' => $timestamp,
            'updatedAt' => $timestamp,
            'expiresAt' => $expiration,
        ];

        $ticketRef = $this->eventRef()
            ->collection('ticketTypes')
            ->document($typeId);

        $seatRef = $this->eventRef()
            ->collection('seats')
            ->document($seatId);

        $this->firestore->runTransaction(
            function (
                \Google\Cloud\Firestore\Transaction $tx
            ) use (
                $ticketRef,
                $seatRef,
                $reservationId,
                $expiration,
                $timestamp
            ): void {
                $ticket = $tx->snapshot($ticketRef)->data();

                $updates = app(
                    \App\Services\SeatMapCapacityService::class
                )->reserve($ticket, 0, 1);

                $fields = [];

                foreach ($updates as $field => $value) {
                    $fields[] = [
                        'path' => $field,
                        'value' => $value,
                    ];
                }

                $tx->update($ticketRef, $fields);

                $tx->update($seatRef, [
                    [
                        'path' => 'status',
                        'value' => 'reserved',
                    ],
                    [
                        'path' => 'reservationId',
                        'value' => $reservationId,
                    ],
                    [
                        'path' => 'reservedUntil',
                        'value' => $expiration,
                    ],
                    [
                        'path' => 'updatedAt',
                        'value' => $timestamp,
                    ],
                ]);
            }
        );

        return [
            'reservationId' => $reservationId,
            'reservation' => $reservation,
            'ticketRef' => $ticketRef,
            'seatRef' => $seatRef,
        ];
    }

    private function applyCommercialRelease(
        array $fixture
    ): void {
        $service = app(
            \App\Services\SeatMapReservationReleaseService::class
        );

        $this->firestore->runTransaction(
            function (
                \Google\Cloud\Firestore\Transaction $tx
            ) use ($service, $fixture): void {
                $prepared = $service->prepare(
                    $tx,
                    $this->eventRef(),
                    $fixture['reservationId'],
                    $fixture['reservation']
                );

                $service->apply(
                    $tx,
                    $prepared,
                    new \DateTimeImmutable()
                );
            }
        );
    }

    public function test_commercial_release_restores_inventory(): void
    {
        $fixture = $this->prepareCommercialReleaseFixture();

        $this->applyCommercialRelease($fixture);

        $seat = $fixture['seatRef']->snapshot()->data();

        $ticket = $fixture['ticketRef']->snapshot()->data();

        $this->assertSame('available', $seat['status']);
        $this->assertNull($seat['reservationId']);
        $this->assertNull($seat['reservedUntil']);
        $this->assertSame(0, $ticket['reserved']);
        $this->assertSame(0, $ticket['numberedReserved']);
        $this->assertSame(0, $ticket['generalReserved']);
        $this->assertSame(0, $ticket['sold']);
    }

    public function test_commercial_release_cannot_be_applied_twice(): void
    {
        $fixture = $this->prepareCommercialReleaseFixture();

        $this->applyCommercialRelease($fixture);

        $this->expectException(\DomainException::class);

        $this->applyCommercialRelease($fixture);
    }

    public function test_commercial_release_rejects_wrong_reservation(): void
    {
        $fixture = $this->prepareCommercialReleaseFixture();

        $fixture['reservationId'] = 'wrong-reservation';

        $this->expectException(\DomainException::class);

        $this->applyCommercialRelease($fixture);
    }

    public function test_commercial_release_rejects_invalid_totals(): void
    {
        $fixture = $this->prepareCommercialReleaseFixture();

        $fixture['reservation']['numberedQuantity'] = 2;

        $this->expectException(\DomainException::class);

        $this->applyCommercialRelease($fixture);
    }

    public function test_commercial_release_rejects_wrong_revision(): void
    {
        $fixture = $this->prepareCommercialReleaseFixture();

        $fixture['reservation']['mapRevision'] = 2;

        $this->expectException(\DomainException::class);

        $this->applyCommercialRelease($fixture);
    }

    public function test_commercial_release_works_when_sales_disabled(): void
    {
        $fixture = $this->prepareCommercialReleaseFixture();

        $this->assertFalse(
            $this->seatAvailability()['salesEnabled']
        );

        $this->applyCommercialRelease($fixture);

        $this->assertSame(
            'available',
            $fixture['seatRef']
                ->snapshot()
                ->data()['status']
        );
    }

    public function test_commercial_order_requires_published_event(): void
    {
        $fixture = $this->prepareCommercialReleaseFixture();

        $customer = $fixture['reservation']['userId'];

        $this->createUser($customer, 'customer');

        $result = app(
            \App\Services\SeatMapOrderService::class
        )->create(
            $this->firestore,
            $customer,
            $this->eventId,
            'commercial-order-test',
            [
                'reservationId' => $fixture['reservationId'],
                'items' => [
                    [
                        'ticketTypeId' =>
                            $fixture['reservation']['items'][0]['ticketTypeId'],
                        'quantity' => 1,
                        'seatIds' => [
                            $fixture['seatRef']->id(),
                        ],
                    ],
                ],
            ]
        );

        $this->assertSame(404, $result['code']);

        $this->assertSame(
            'reserved',
            $fixture['seatRef']->snapshot()->data()['status']
        );
    }

    public function test_commercial_order_rejects_invalid_key(): void
    {
        $result = app(
            \App\Services\SeatMapOrderService::class
        )->create(
            $this->firestore,
            $this->uid,
            $this->eventId,
            'x',
            [
                'reservationId' => 'reservation-one',
                'items' => [],
            ]
        );

        $this->assertSame(422, $result['code']);
    }

    public function test_commercial_order_rejects_client_amount(): void
    {
        $result = app(
            \App\Services\SeatMapOrderService::class
        )->create(
            $this->firestore,
            $this->uid,
            $this->eventId,
            'commercial-order-test',
            [
                'reservationId' => 'reservation-one',
                'items' => [],
                'total' => 1,
            ]
        );

        $this->assertSame(422, $result['code']);
    }

    public function test_commercial_order_requires_customer_role(): void
    {
        $result = app(
            \App\Services\SeatMapOrderService::class
        )->create(
            $this->firestore,
            $this->uid,
            $this->eventId,
            'commercial-order-test',
            [
                'reservationId' => 'reservation-one',
                'items' => [],
            ]
        );

        $this->assertSame(403, $result['code']);
    }

    private function prepareCommercialSaleFixture(): array
    {
        // Never enable commercial sales outside the test emulator.

        $this->assertSame(
            '127.0.0.1:8080',
            getenv('FIRESTORE_EMULATOR_HOST')
        );

        $this->assertSame(
            'demo-bluepass-hu04',
            getenv('GOOGLE_CLOUD_PROJECT')
        );

        $fixture = $this->prepareCommercialReleaseFixture();

        $reservation = $fixture['reservation'];

        $orderId = 'commercial-sale-test';

        $reservation['orderId'] = $orderId;

        $pricedItems = [];

        foreach ($reservation['items'] as $item) {
            $pricedItems[] = [
                'ticketTypeId' => $item['ticketTypeId'],
                'quantity' => $item['quantity'],
                'unitPrice' => $item['unitPrice'],
                'currency' => 'MXN',
            ];
        }

        $amounts = app(
            \App\Services\OrderAmountCalculator::class
        )->calculateItems($pricedItems);

        $items = [];

        foreach ($amounts['items'] as $item) {
            $items[] = array_merge(
                $item,
                [
                    'generalQuantity' => 0,
                    'seatIds' => [
                        $fixture['seatRef']->id(),
                    ],
                ]
            );
        }

        $order = [
            'schemaVersion' => 1,
            'source' => 'seat_map',
            'status' => 'pending',
            'eventId' => $this->eventId,
            'sellerId' => $this->uid,
            'userId' => $reservation['userId'],
            'reservationId' => $fixture['reservationId'],
            'mapRevision' => 1,
            'items' => $items,
            'quantity' => $amounts['quantity'],
            'generalQuantity' => 0,
            'numberedQuantity' => 1,
            'currency' => $amounts['currency'],
            'subtotal' => $amounts['subtotal'],
            'fees' => $amounts['fees'],
            'total' => $amounts['total'],
            'expiresAt' => $reservation['expiresAt'],
        ];

        $fixture['reservation'] = $reservation;
        $fixture['orderId'] = $orderId;
        $fixture['order'] = $order;

        return $fixture;
    }

    private function enableCommercialSaleFixture(): void
    {
        $this->assertSame(
            '127.0.0.1:8080',
            getenv('FIRESTORE_EMULATOR_HOST')
        );

        $this->assertSame(
            'demo-bluepass-hu04',
            getenv('GOOGLE_CLOUD_PROJECT')
        );

        $this->eventRef()->update([
            [
                'path' => 'status',
                'value' => 'published',
            ],
        ]);

        $this->eventRef()
            ->collection('accessInventory')
            ->document('current')
            ->update([
                [
                    'path' => 'status',
                    'value' => 'published',
                ],
                [
                    'path' => 'salesEnabled',
                    'value' => true,
                ],
            ]);
    }

    private function prepareCommercialSale(
        array $fixture,
        bool $apply = false
    ): array {
        $service = app(
            \App\Services\SeatMapSaleService::class
        );

        return $this->firestore->runTransaction(
            function (
                \Google\Cloud\Firestore\Transaction $tx
            ) use (
                $service,
                $fixture,
                $apply
            ): array {
                $now = new \DateTimeImmutable();

                $prepared = $service->prepare(
                    $tx,
                    $this->eventRef(),
                    $fixture['orderId'],
                    $fixture['reservationId'],
                    $fixture['order'],
                    $fixture['reservation'],
                    $now
                );

                if ($apply) {
                    $service->apply(
                        $tx,
                        $prepared,
                        $now
                    );
                }

                return $prepared;
            }
        );
    }

    public function test_commercial_sale_rejects_unpublished_event(): void
    {
        $fixture = $this->prepareCommercialSaleFixture();

        $this->expectException(\DomainException::class);

        $this->prepareCommercialSale($fixture);
    }

    public function test_commercial_sale_rejects_disabled_sales(): void
    {
        $fixture = $this->prepareCommercialSaleFixture();

        $this->eventRef()->update([
            [
                'path' => 'status',
                'value' => 'published',
            ],
        ]);

        $this->expectException(\DomainException::class);

        $this->prepareCommercialSale($fixture);
    }

    public function test_commercial_sale_prepares_numbered_ticket(): void
    {
        $fixture = $this->prepareCommercialSaleFixture();

        $this->enableCommercialSaleFixture();

        $result = $this->prepareCommercialSale($fixture);

        $this->assertSame(1, $result['quantity']);

        $this->assertCount(1, $result['issuance']);

        $this->assertSame(
            'numbered',
            $result['issuance'][0]['accessKind']
        );

        $this->assertSame(
            $fixture['seatRef']->id(),
            $result['issuance'][0]['seat']['seatId']
        );

        $this->assertSame(
            'reserved',
            $fixture['seatRef']
                ->snapshot()
                ->data()['status']
        );
    }

    public function test_commercial_sale_converts_inventory_to_sold(): void
    {
        $fixture = $this->prepareCommercialSaleFixture();

        $this->enableCommercialSaleFixture();

        $this->prepareCommercialSale(
            $fixture,
            true
        );

        $seat = $fixture['seatRef']
            ->snapshot()
            ->data();

        $ticket = $fixture['ticketRef']
            ->snapshot()
            ->data();

        $this->assertSame('sold', $seat['status']);

        $this->assertSame(
            $fixture['orderId'],
            $seat['orderId']
        );

        $this->assertSame(1, $ticket['sold']);
        $this->assertSame(1, $ticket['numberedSold']);
        $this->assertSame(0, $ticket['reserved']);
        $this->assertSame(0, $ticket['numberedReserved']);
        $this->assertSame(0, $ticket['generalSold']);
    }

    public function test_commercial_sale_cannot_be_applied_twice(): void
    {
        $fixture = $this->prepareCommercialSaleFixture();

        $this->enableCommercialSaleFixture();

        $this->prepareCommercialSale(
            $fixture,
            true
        );

        $this->expectException(\DomainException::class);

        $this->prepareCommercialSale(
            $fixture,
            true
        );
    }

    public function test_commercial_sale_rejects_modified_total(): void
    {
        $fixture = $this->prepareCommercialSaleFixture();

        $this->enableCommercialSaleFixture();

        $fixture['order']['total'] += 1;

        $this->expectException(\DomainException::class);

        $this->prepareCommercialSale($fixture);
    }

    public function test_commercial_sale_rejects_modified_price(): void
    {
        $fixture = $this->prepareCommercialSaleFixture();

        $this->enableCommercialSaleFixture();

        $fixture['order']['items'][0]['unitPrice'] = 1;

        $this->expectException(\DomainException::class);

        $this->prepareCommercialSale($fixture);
    }

    public function test_commercial_sale_rejects_different_order(): void
    {
        $fixture = $this->prepareCommercialSaleFixture();

        $this->enableCommercialSaleFixture();

        $fixture['orderId'] = 'different-order';

        $this->expectException(\DomainException::class);

        $this->prepareCommercialSale($fixture);
    }

    public function test_commercial_sale_rejects_expired_order(): void
    {
        $fixture = $this->prepareCommercialSaleFixture();

        $this->enableCommercialSaleFixture();

        $expiration = new \Google\Cloud\Core\Timestamp(
            new \DateTimeImmutable('-1 second')
        );

        $fixture['order']['expiresAt'] = $expiration;

        $fixture['reservation']['expiresAt'] = $expiration;

        $this->expectException(\DomainException::class);

        $this->prepareCommercialSale($fixture);
    }

    public function test_commercial_sale_rejects_different_seat(): void
    {
        $fixture = $this->prepareCommercialSaleFixture();

        $this->enableCommercialSaleFixture();

        $fixture['order']['items'][0]['seatIds'] = [
            'seat_' . hash('sha256', 'different-seat'),
        ];

        $this->expectException(\DomainException::class);

        $this->prepareCommercialSale($fixture);
    }

    private function withCommercialIssuanceFixture(
        callable $callback
    ): void {
        $fixture = $this->prepareCommercialSaleFixture();

        $this->enableCommercialSaleFixture();

        $orderId =
            'seat-issue-' . bin2hex(random_bytes(12));

        $paymentReference =
            'seat-payment-' . bin2hex(random_bytes(12));

        $reservation = $fixture['reservation'];
        $reservation['orderId'] = $orderId;

        $order = $fixture['order'];
        $order['channel'] = 'online';

        $orderRef = $this->firestore
            ->collection('orders')
            ->document($orderId);

        $reservationRef = $this->eventRef()
            ->collection('reservations')
            ->document($fixture['reservationId']);

        $paymentRef = $this->firestore
            ->collection('paymentReferences')
            ->document(
                hash('sha256', $paymentReference)
            );

        $ticketIds = app(
            \App\Services\TicketIdGenerator::class
        )->generateForOrder(
            $orderId,
            $order['quantity']
        );

        $notifications = $this->createMock(
            \App\Services\PurchaseNotificationService::class
        );

        $outbox = $this->createMock(
            \App\Services\PurchaseEmailOutboxService::class
        );

        $service = new \App\Services\MultiTicketIssuanceService(
            $this->firestore,
            new \App\Services\MultiTicketIssuanceValidator(),
            app(\App\Services\TicketIdGenerator::class),
            app(\App\Services\TicketInventorySettlement::class),
            app(\App\Services\TicketQrToken::class),
            $notifications,
            $outbox
        );

        try {
            $orderRef->set($order);

            $reservationRef->set($reservation);

            $callback([
                'service' => $service,
                'orderId' => $orderId,
                'orderRef' => $orderRef,
                'reservationRef' => $reservationRef,
                'paymentReference' => $paymentReference,
                'paymentRef' => $paymentRef,
                'ticketIds' => $ticketIds,
                'seatRef' => $fixture['seatRef'],
                'ticketRef' => $fixture['ticketRef'],
            ]);

        } finally {
            foreach ($ticketIds as $ticketId) {
                $this->firestore
                    ->collection('tickets')
                    ->document($ticketId)
                    ->delete();
            }

            $paymentRef->delete();
            $orderRef->delete();
            $reservationRef->delete();
        }
    }

    public function test_commercial_issuance_creates_numbered_ticket(): void
    {
        $this->withCommercialIssuanceFixture(
            function (array $fixture): void {
                $result = $fixture['service']
                    ->issueForVerifiedPayment(
                        $fixture['orderId'],
                        $fixture['paymentReference']
                    );

                $this->assertSame(
                    'paid',
                    $result['status']
                );

                $this->assertFalse(
                    $result['alreadyIssued']
                );

                $this->assertSame(
                    $fixture['ticketIds'],
                    $result['ticketIds']
                );

                $ticket = $this->firestore
                    ->collection('tickets')
                    ->document($result['ticketIds'][0])
                    ->snapshot()
                    ->data();

                $this->assertSame(
                    'seat_map',
                    $ticket['source']
                );

                $this->assertSame(
                    'numbered',
                    $ticket['accessKind']
                );

                $this->assertSame(
                    1,
                    $ticket['mapRevision']
                );

                $this->assertSame(
                    $fixture['seatRef']->id(),
                    $ticket['seat']['seatId']
                );

                $this->assertSame(
                    'A',
                    $ticket['seat']['row']
                );

                $this->assertSame(
                    1,
                    $ticket['seat']['number']
                );

                $this->assertSame(
                    'valid',
                    $ticket['status']
                );

                $token = \Illuminate\Support\Facades\Crypt::decryptString(
                    $ticket['qrTokenEncrypted']
                );

                $this->assertTrue(
                    app(
                        \App\Services\TicketQrToken::class
                    )->verify(
                        $token,
                        $ticket['qrTokenHash']
                    )
                );

                $this->assertSame(
                    'sold',
                    $fixture['seatRef']
                        ->snapshot()
                        ->data()['status']
                );

                $this->assertSame(
                    $fixture['orderId'],
                    $fixture['seatRef']
                        ->snapshot()
                        ->data()['orderId']
                );

                $this->assertSame(
                    'paid',
                    $fixture['orderRef']
                        ->snapshot()
                        ->data()['status']
                );

                $this->assertSame(
                    'confirmed',
                    $fixture['reservationRef']
                        ->snapshot()
                        ->data()['status']
                );

                $this->assertTrue(
                    $fixture['paymentRef']
                        ->snapshot()
                        ->exists()
                );

                $inventory = $fixture['ticketRef']
                    ->snapshot()
                    ->data();

                $this->assertSame(
                    1,
                    $inventory['numberedSold']
                );

                $this->assertSame(
                    0,
                    $inventory['numberedReserved']
                );

                $this->assertSame(
                    1,
                    $inventory['sold']
                );

                $this->assertSame(
                    0,
                    $inventory['reserved']
                );
            }
        );
    }

    public function test_commercial_issuance_is_idempotent(): void
    {
        $this->withCommercialIssuanceFixture(
            function (array $fixture): void {
                $first = $fixture['service']
                    ->issueForVerifiedPayment(
                        $fixture['orderId'],
                        $fixture['paymentReference']
                    );

                $second = $fixture['service']
                    ->issueForVerifiedPayment(
                        $fixture['orderId'],
                        $fixture['paymentReference']
                    );

                $this->assertFalse(
                    $first['alreadyIssued']
                );

                $this->assertTrue(
                    $second['alreadyIssued']
                );

                $this->assertSame(
                    $first['ticketIds'],
                    $second['ticketIds']
                );

                $inventory = $fixture['ticketRef']
                    ->snapshot()
                    ->data();

                $this->assertSame(
                    1,
                    $inventory['sold']
                );

                $this->assertSame(
                    1,
                    $inventory['numberedSold']
                );
            }
        );
    }

    public function test_commercial_issuance_rejects_modified_order(): void
    {
        $this->withCommercialIssuanceFixture(
            function (array $fixture): void {
                $order = $fixture['orderRef']
                    ->snapshot()
                    ->data();

                $order['items'][0]['seatIds'] = [
                    'seat_' . hash(
                        'sha256',
                        'different-seat'
                    ),
                ];

                $fixture['orderRef']->set($order);

                try {
                    $fixture['service']
                        ->issueForVerifiedPayment(
                            $fixture['orderId'],
                            $fixture['paymentReference']
                        );

                    $this->fail(
                        'Modified seat selection must be rejected.'
                    );

                } catch (\DomainException $exception) {
                    $this->assertSame(
                        409,
                        $exception->getCode()
                    );
                }

                $this->assertSame(
                    'pending',
                    $fixture['orderRef']
                        ->snapshot()
                        ->data()['status']
                );

                $this->assertSame(
                    'active',
                    $fixture['reservationRef']
                        ->snapshot()
                        ->data()['status']
                );

                $this->assertSame(
                    'reserved',
                    $fixture['seatRef']
                        ->snapshot()
                        ->data()['status']
                );

                $this->assertFalse(
                    $fixture['paymentRef']
                        ->snapshot()
                        ->exists()
                );

                foreach ($fixture['ticketIds'] as $ticketId) {
                    $this->assertFalse(
                        $this->firestore
                            ->collection('tickets')
                            ->document($ticketId)
                            ->snapshot()
                            ->exists()
                    );
                }
            }
        );
    }

    public function test_commercial_issuance_rejects_missing_source(): void
    {
        $this->withCommercialIssuanceFixture(
            function (array $fixture): void {
                $order = $fixture['orderRef']
                    ->snapshot()
                    ->data();

                unset($order['source']);

                $fixture['orderRef']->set($order);

                try {
                    $fixture['service']
                        ->issueForVerifiedPayment(
                            $fixture['orderId'],
                            $fixture['paymentReference']
                        );

                    $this->fail(
                        'Inconsistent source must be rejected.'
                    );

                } catch (\DomainException $exception) {
                    $this->assertSame(
                        409,
                        $exception->getCode()
                    );
                }

                $this->assertSame(
                    'reserved',
                    $fixture['seatRef']
                        ->snapshot()
                        ->data()['status']
                );

                $this->assertFalse(
                    $fixture['paymentRef']
                        ->snapshot()
                        ->exists()
                );
            }
        );
    }

    private function withCommercialCheckoutFixture(
        callable $callback
    ): void {
        $this->assertSame(
            '127.0.0.1:8080',
            getenv('FIRESTORE_EMULATOR_HOST')
        );

        $this->assertSame(
            'demo-bluepass-hu04',
            getenv('GOOGLE_CLOUD_PROJECT')
        );

        config()->set(
            'bluepass.service_fee_percent',
            '3'
        );

        $fixture = $this->prepareSeatLifecycleFixture();

        $this->enableCommercialSaleFixture();

        $eventRef = $this->eventRef();

        $suffix = bin2hex(random_bytes(10));

        $customer = 'seat-customer-' . $suffix;

        $this->createUser($customer, 'customer');

        $draftMap = $eventRef
            ->collection('seatMaps')
            ->document('draft')
            ->snapshot()
            ->data();

        $draftMap['status'] = 'published';

        $publishedMapRef = $eventRef
            ->collection('seatMaps')
            ->document('published');

        $publishedMapRef->set($draftMap);

        $manifestRef = $eventRef
            ->collection('accessInventory')
            ->document('current');

        $manifest = $manifestRef
            ->snapshot()
            ->data();

        $now = new \DateTimeImmutable();

        $numberedTypeId =
            $fixture['items'][0]['ticketTypeId'];

        $generalTypeId = null;

        foreach ($manifest['ticketTypes'] as $link) {
            $typeId = $link['ticketTypeId'];

            $eventRef
                ->collection('ticketTypes')
                ->document($typeId)
                ->update([
                    [
                        'path' => 'status',
                        'value' => 'active',
                    ],
                    [
                        'path' => 'saleStartAt',
                        'value' =>
                            new \Google\Cloud\Core\Timestamp(
                                $now->modify('-1 hour')
                            ),
                    ],
                    [
                        'path' => 'saleEndAt',
                        'value' =>
                            new \Google\Cloud\Core\Timestamp(
                                $now->modify('+1 day')
                            ),
                    ],
                ]);

            if (($link['general'] ?? 0) > 0) {
                $generalTypeId = $typeId;
            }
        }

        $reservationKey = 'reservation-' . $suffix;

        $orderKey = 'order-' . $suffix;

        $reservationId = hash(
            'sha256',
            'seat-map:' .
            $customer .
            ':' .
            $reservationKey
        );

        $orderId = hash(
            'sha256',
            $customer . ':' . $orderKey
        );

        $paymentReference =
            'checkout-payment-' . $suffix;

        $reservationRef = $eventRef
            ->collection('reservations')
            ->document($reservationId);

        $orderRef = $this->firestore
            ->collection('orders')
            ->document($orderId);

        $paymentRef = $this->firestore
            ->collection('paymentReferences')
            ->document(
                hash('sha256', $paymentReference)
            );

        $notifications = $this->createMock(
            \App\Services\PurchaseNotificationService::class
        );

        $outbox = $this->createMock(
            \App\Services\PurchaseEmailOutboxService::class
        );

        $issuance = new \App\Services\MultiTicketIssuanceService(
            $this->firestore,
            new \App\Services\MultiTicketIssuanceValidator(),
            app(\App\Services\TicketIdGenerator::class),
            app(\App\Services\TicketInventorySettlement::class),
            app(\App\Services\TicketQrToken::class),
            $notifications,
            $outbox
        );

        try {
            $callback([
                'customer' => $customer,
                'reservationKey' => $reservationKey,
                'orderKey' => $orderKey,
                'reservationId' => $reservationId,
                'orderId' => $orderId,
                'reservationRef' => $reservationRef,
                'orderRef' => $orderRef,
                'paymentRef' => $paymentRef,
                'paymentReference' => $paymentReference,
                'numberedTypeId' => $numberedTypeId,
                'generalTypeId' => $generalTypeId,
                'seatId' => $fixture['seatId'],
                'items' => $fixture['items'],
                'issuance' => $issuance,
            ]);

        } finally {
            $orderSnapshot = $orderRef->snapshot();

            if ($orderSnapshot->exists()) {
                $order = $orderSnapshot->data();

                foreach (
                    $order['issuedTicketIds'] ?? []
                    as $ticketId
                ) {
                    $this->firestore
                        ->collection('tickets')
                        ->document($ticketId)
                        ->delete();
                }
            }

            $paymentRef->delete();
            $orderRef->delete();
            $reservationRef->delete();
            $publishedMapRef->delete();

            $this->firestore
                ->collection('users')
                ->document($customer)
                ->delete();
        }
    }

    private function createCommercialCheckoutReservation(
        array $fixture,
        ?array $items = null,
        ?string $key = null
    ): array {
        return app(
            \App\Services\SeatMapReservationService::class
        )->create(
            $this->firestore,
            $fixture['customer'],
            $this->eventId,
            $key ?? $fixture['reservationKey'],
            [
                'mapRevision' => 1,
                'items' => $items ?? $fixture['items'],
            ]
        );
    }

    private function createCommercialCheckoutOrder(
        array $fixture,
        ?array $items = null,
        ?string $key = null
    ): array {
        return app(
            \App\Services\SeatMapOrderService::class
        )->create(
            $this->firestore,
            $fixture['customer'],
            $this->eventId,
            $key ?? $fixture['orderKey'],
            [
                'reservationId' =>
                    $fixture['reservationId'],
                'items' => $items ?? $fixture['items'],
            ]
        );
    }

    public function test_commercial_checkout_complete_flow(): void
    {
        $this->withCommercialCheckoutFixture(
            function (array $fixture): void {
                $reservation =
                    $this->createCommercialCheckoutReservation(
                        $fixture
                    );

                $this->assertSame(
                    201,
                    $reservation['code'],
                    json_encode($reservation)
                );

                $this->assertSame(
                    $fixture['reservationId'],
                    $reservation['reservation']['id']
                );

                $seatRef = $this->eventRef()
                    ->collection('seats')
                    ->document($fixture['seatId']);

                $ticketRef = $this->eventRef()
                    ->collection('ticketTypes')
                    ->document($fixture['numberedTypeId']);

                $this->assertSame(
                    'reserved',
                    $seatRef->snapshot()->data()['status']
                );

                $this->assertSame(
                    1,
                    $ticketRef->snapshot()->data()['reserved']
                );

                $order =
                    $this->createCommercialCheckoutOrder(
                        $fixture
                    );

                $this->assertSame(
                    201,
                    $order['code'],
                    json_encode($order)
                );

                $this->assertSame(
                    $fixture['orderId'],
                    $order['order']['id']
                );

                // Creating an order must not reserve again.

                $this->assertSame(
                    1,
                    $ticketRef->snapshot()->data()['reserved']
                );

                $result = $fixture['issuance']
                    ->issueForVerifiedPayment(
                        $fixture['orderId'],
                        $fixture['paymentReference']
                    );

                $this->assertSame(
                    'paid',
                    $result['status']
                );

                $this->assertCount(
                    1,
                    $result['ticketIds']
                );

                $ticket = $this->firestore
                    ->collection('tickets')
                    ->document($result['ticketIds'][0])
                    ->snapshot()
                    ->data();

                $this->assertSame(
                    $fixture['seatId'],
                    $ticket['seat']['seatId']
                );

                $this->assertSame(
                    'numbered',
                    $ticket['accessKind']
                );

                $this->assertSame(
                    'sold',
                    $seatRef->snapshot()->data()['status']
                );

                $inventory = $ticketRef
                    ->snapshot()
                    ->data();

                $this->assertSame(
                    1,
                    $inventory['numberedSold']
                );

                $this->assertSame(
                    0,
                    $inventory['numberedReserved']
                );

                $this->assertSame(
                    'confirmed',
                    $fixture['reservationRef']
                        ->snapshot()
                        ->data()['status']
                );

                $token =
                    \Illuminate\Support\Facades\Crypt::decryptString(
                        $ticket['qrTokenEncrypted']
                    );

                $this->assertTrue(
                    app(
                        \App\Services\TicketQrToken::class
                    )->verify(
                        $token,
                        $ticket['qrTokenHash']
                    )
                );
            }
        );
    }

    public function test_commercial_checkout_reservation_is_idempotent(): void
    {
        $this->withCommercialCheckoutFixture(
            function (array $fixture): void {
                $first =
                    $this->createCommercialCheckoutReservation(
                        $fixture
                    );

                $second =
                    $this->createCommercialCheckoutReservation(
                        $fixture
                    );

                $this->assertSame(
                    201,
                    $first['code'],
                    json_encode($first)
                );

                $this->assertSame(
                    200,
                    $second['code'],
                    json_encode($second)
                );

                $this->assertTrue(
                    $second['idempotent']
                );

                $this->assertSame(
                    $first['reservation']['id'],
                    $second['reservation']['id']
                );

                $inventory = $this->eventRef()
                    ->collection('ticketTypes')
                    ->document($fixture['numberedTypeId'])
                    ->snapshot()
                    ->data();

                $this->assertSame(
                    1,
                    $inventory['reserved']
                );
            }
        );
    }

    public function test_commercial_checkout_order_is_idempotent(): void
    {
        $this->withCommercialCheckoutFixture(
            function (array $fixture): void {
                $reservation =
                    $this->createCommercialCheckoutReservation(
                        $fixture
                    );

                $this->assertSame(
                    201,
                    $reservation['code'],
                    json_encode($reservation)
                );

                $first =
                    $this->createCommercialCheckoutOrder(
                        $fixture
                    );

                $second =
                    $this->createCommercialCheckoutOrder(
                        $fixture
                    );

                $this->assertSame(
                    201,
                    $first['code'],
                    json_encode($first)
                );

                $this->assertSame(
                    200,
                    $second['code'],
                    json_encode($second)
                );

                $this->assertTrue(
                    $second['idempotent']
                );

                $this->assertSame(
                    $first['order']['id'],
                    $second['order']['id']
                );
            }
        );
    }

    public function test_commercial_checkout_prevents_second_reservation(): void
    {
        $this->withCommercialCheckoutFixture(
            function (array $fixture): void {
                $first =
                    $this->createCommercialCheckoutReservation(
                        $fixture
                    );

                $this->assertSame(
                    201,
                    $first['code'],
                    json_encode($first)
                );

                $second =
                    $this->createCommercialCheckoutReservation(
                        $fixture,
                        null,
                        $fixture['reservationKey'] . '-second'
                    );

                $this->assertSame(
                    409,
                    $second['code'],
                    json_encode($second)
                );
            }
        );
    }

    public function test_commercial_checkout_prevents_second_order(): void
    {
        $this->withCommercialCheckoutFixture(
            function (array $fixture): void {
                $reservation =
                    $this->createCommercialCheckoutReservation(
                        $fixture
                    );

                $this->assertSame(
                    201,
                    $reservation['code'],
                    json_encode($reservation)
                );

                $first =
                    $this->createCommercialCheckoutOrder(
                        $fixture
                    );

                $this->assertSame(
                    201,
                    $first['code'],
                    json_encode($first)
                );

                $second =
                    $this->createCommercialCheckoutOrder(
                        $fixture,
                        null,
                        $fixture['orderKey'] . '-second'
                    );

                $this->assertSame(
                    409,
                    $second['code'],
                    json_encode($second)
                );
            }
        );
    }

    public function test_commercial_checkout_mixed_access(): void
    {
        $this->withCommercialCheckoutFixture(
            function (array $fixture): void {
                $this->assertNotNull(
                    $fixture['generalTypeId']
                );

                $items = $fixture['items'];

                if (
                    $fixture['generalTypeId'] ===
                    $fixture['numberedTypeId']
                ) {
                    $items[0]['quantity'] += 2;

                } else {
                    $items[] = [
                        'ticketTypeId' =>
                            $fixture['generalTypeId'],
                        'quantity' => 2,
                        'seatIds' => [],
                    ];
                }

                $reservation =
                    $this->createCommercialCheckoutReservation(
                        $fixture,
                        $items
                    );

                $this->assertSame(
                    201,
                    $reservation['code'],
                    json_encode($reservation)
                );

                $this->assertSame(
                    3,
                    $reservation['reservation']['quantity']
                );

                $this->assertSame(
                    2,
                    $reservation['reservation']['generalQuantity']
                );

                $this->assertSame(
                    1,
                    $reservation['reservation']['numberedQuantity']
                );

                $order =
                    $this->createCommercialCheckoutOrder(
                        $fixture,
                        $items
                    );

                $this->assertSame(
                    201,
                    $order['code'],
                    json_encode($order)
                );

                $result = $fixture['issuance']
                    ->issueForVerifiedPayment(
                        $fixture['orderId'],
                        $fixture['paymentReference']
                    );

                $this->assertSame(
                    'paid',
                    $result['status']
                );

                $this->assertCount(
                    3,
                    $result['ticketIds']
                );

                $counts = [
                    'general' => 0,
                    'numbered' => 0,
                ];

                foreach ($result['ticketIds'] as $ticketId) {
                    $ticket = $this->firestore
                        ->collection('tickets')
                        ->document($ticketId)
                        ->snapshot()
                        ->data();

                    $counts[$ticket['accessKind']]++;

                    if (
                        $ticket['accessKind'] ===
                        'numbered'
                    ) {
                        $this->assertSame(
                            $fixture['seatId'],
                            $ticket['seat']['seatId']
                        );

                    } else {
                        $this->assertNull(
                            $ticket['seat']
                        );
                    }
                }

                $this->assertSame(
                    2,
                    $counts['general']
                );

                $this->assertSame(
                    1,
                    $counts['numbered']
                );

                $generalInventory = $this->eventRef()
                    ->collection('ticketTypes')
                    ->document($fixture['generalTypeId'])
                    ->snapshot()
                    ->data();

                $numberedInventory = $this->eventRef()
                    ->collection('ticketTypes')
                    ->document($fixture['numberedTypeId'])
                    ->snapshot()
                    ->data();

                $this->assertSame(
                    2,
                    $generalInventory['generalSold']
                );

                $this->assertSame(
                    1,
                    $numberedInventory['numberedSold']
                );

                $this->assertSame(
                    0,
                    $generalInventory['generalReserved']
                );

                $this->assertSame(
                    0,
                    $numberedInventory['numberedReserved']
                );
            }
        );
    }

    public function test_commercial_checkout_ten_numbered_tickets(): void
    {
        $this->withCommercialCheckoutFixture(
            function (array $fixture): void {
                $availability = $this->seatAvailability();

                $this->assertSame(
                    200,
                    $availability['code']
                );

                $seatIds = array_column(
                    array_slice(
                        $availability['seats'],
                        0,
                        10
                    ),
                    'id'
                );

                $items = [
                    [
                        'ticketTypeId' =>
                            $fixture['numberedTypeId'],
                        'quantity' => 10,
                        'seatIds' => $seatIds,
                    ],
                ];

                $reservation =
                    $this->createCommercialCheckoutReservation(
                        $fixture,
                        $items
                    );

                $this->assertSame(
                    201,
                    $reservation['code'],
                    json_encode($reservation)
                );

                $order =
                    $this->createCommercialCheckoutOrder(
                        $fixture,
                        $items
                    );

                $this->assertSame(
                    201,
                    $order['code'],
                    json_encode($order)
                );

                $result = $fixture['issuance']
                    ->issueForVerifiedPayment(
                        $fixture['orderId'],
                        $fixture['paymentReference']
                    );

                $this->assertSame(
                    'paid',
                    $result['status']
                );

                $this->assertCount(
                    10,
                    $result['ticketIds']
                );

                $issuedSeats = [];

                foreach ($result['ticketIds'] as $ticketId) {
                    $ticket = $this->firestore
                        ->collection('tickets')
                        ->document($ticketId)
                        ->snapshot()
                        ->data();

                    $issuedSeats[] =
                        $ticket['seat']['seatId'];
                }

                sort($seatIds);
                sort($issuedSeats);

                $this->assertSame(
                    $seatIds,
                    $issuedSeats
                );

                $inventory = $this->eventRef()
                    ->collection('ticketTypes')
                    ->document($fixture['numberedTypeId'])
                    ->snapshot()
                    ->data();

                $this->assertSame(
                    10,
                    $inventory['numberedSold']
                );

                $this->assertSame(
                    0,
                    $inventory['numberedReserved']
                );
            }
        );
    }

    private function cancelCommercialCheckout(
        array $fixture,
        ?string $customer = null
    ): \Illuminate\Http\JsonResponse {
        $request = \Illuminate\Http\Request::create(
            '/api/events/' . $this->eventId .
            '/reservations/' . $fixture['reservationId'],
            'DELETE'
        );

        $request->attributes->set(
            'firebase_uid',
            $customer ?? $fixture['customer']
        );

        $request->attributes->set(
            'firebase_role',
            'customer'
        );

        return (
            new \App\Http\Controllers\Api\TicketReservationReleaseController()
        )->destroy(
            $request,
            $this->eventId,
            $fixture['reservationId'],
            $this->firestore
        );
    }

    private function assertCommercialCheckoutReleased(
        array $fixture,
        array $items,
        string $status
    ): void {
        $reservation = $fixture['reservationRef']
            ->snapshot()
            ->data();

        $this->assertSame(
            $status,
            $reservation['status']
        );

        foreach ($items as $item) {
            $inventory = $this->eventRef()
                ->collection('ticketTypes')
                ->document($item['ticketTypeId'])
                ->snapshot()
                ->data();

            $this->assertSame(0, $inventory['reserved']);
            $this->assertSame(0, $inventory['sold']);
            $this->assertSame(0, $inventory['generalReserved']);
            $this->assertSame(0, $inventory['numberedReserved']);
            $this->assertSame(0, $inventory['generalSold']);
            $this->assertSame(0, $inventory['numberedSold']);

            foreach ($item['seatIds'] as $seatId) {
                $seat = $this->eventRef()
                    ->collection('seats')
                    ->document($seatId)
                    ->snapshot()
                    ->data();

                $this->assertSame(
                    'available',
                    $seat['status']
                );

                $this->assertNull($seat['reservationId']);
                $this->assertNull($seat['reservedUntil']);
                $this->assertNull($seat['orderId']);
            }
        }

        $order = $fixture['orderRef']->snapshot();

        if ($order->exists()) {
            $this->assertSame(
                $status,
                $order->data()['status']
            );
        }

        $this->assertFalse(
            $fixture['paymentRef']->snapshot()->exists()
        );
    }

    private function expireCommercialCheckout(
        array $fixture,
        array $items
    ): void {
        $expiration = new Timestamp(
            new DateTimeImmutable('-1 hour')
        );

        $references = [$fixture['reservationRef']];

        if ($fixture['orderRef']->snapshot()->exists()) {
            $references[] = $fixture['orderRef'];
        }

        foreach ($references as $reference) {
            $reference->update([
                [
                    'path' => 'expiresAt',
                    'value' => $expiration,
                ],
            ]);
        }

        foreach ($items as $item) {
            foreach ($item['seatIds'] as $seatId) {
                $this->eventRef()
                    ->collection('seats')
                    ->document($seatId)
                    ->update([
                        [
                            'path' => 'reservedUntil',
                            'value' => $expiration,
                        ],
                    ]);
            }
        }
    }

    public function test_commercial_closure_accepts_valid_order_contract(): void
    {
        $this->withCommercialCheckoutFixture(
            function (array $fixture): void {
                $reservation =
                    $this->createCommercialCheckoutReservation(
                        $fixture
                    );

                $this->assertSame(
                    201,
                    $reservation['code'],
                    json_encode($reservation)
                );

                $order =
                    $this->createCommercialCheckoutOrder(
                        $fixture
                    );

                $this->assertSame(
                    201,
                    $order['code'],
                    json_encode($order)
                );

                $reservationData = $fixture['reservationRef']
                    ->snapshot()->data();

                $orderData = $fixture['orderRef']
                    ->snapshot()->data();

                $validator = app(
                    \App\Services\SeatMapReleaseOrderValidator::class
                );

                $validator->validate(
                    $reservationData,
                    $orderData
                );

                $this->assertSame(
                    'MXN',
                    $orderData['currency']
                );

                $invalidOrders = [];

                $invalid = $orderData;
                $invalid['currency'] = 'USD';
                $invalidOrders[] = $invalid;

                $invalid = $orderData;
                $invalid['items'][0]['currency'] = 'USD';
                $invalidOrders[] = $invalid;

                $invalid = $orderData;
                $invalid['items'][0]['currency'] = null;
                $invalidOrders[] = $invalid;

                $invalid = $orderData;
                $invalid['items'][0]['unitPrice'] += 1;
                $invalidOrders[] = $invalid;

                $invalid = $orderData;
                $invalid['items'][0]['seatIds'] = [
                    'seat_' . hash('sha256', 'different-seat'),
                ];
                $invalidOrders[] = $invalid;

                foreach ($invalidOrders as $invalidOrder) {
                    try {
                        $validator->validate(
                            $reservationData,
                            $invalidOrder
                        );

                        $this->fail(
                            'Invalid commercial order was accepted.'
                        );

                    } catch (\DomainException $exception) {
                        $this->assertSame(
                            409,
                            $exception->getCode()
                        );
                    }
                }

                $invalidReservation = $reservationData;

                unset(
                    $invalidReservation['items'][0]['currency']
                );

                try {
                    $validator->validate(
                        $invalidReservation,
                        $orderData
                    );

                    $this->fail(
                        'Reservation without currency was accepted.'
                    );

                } catch (\DomainException $exception) {
                    $this->assertSame(
                        409,
                        $exception->getCode()
                    );
                }
            }
        );
    }

    public function test_commercial_closure_cancels_numbered_reservation(): void
    {
        $this->withCommercialCheckoutFixture(
            function (array $fixture): void {
                $reservation =
                    $this->createCommercialCheckoutReservation(
                        $fixture
                    );

                $this->assertSame(
                    201,
                    $reservation['code'],
                    json_encode($reservation)
                );

                $response = $this->cancelCommercialCheckout(
                    $fixture
                );

                $this->assertSame(
                    200,
                    $response->getStatusCode(),
                    $response->getContent()
                );

                $this->assertTrue(
                    $response->getData(true)['released']
                );

                $this->assertCommercialCheckoutReleased(
                    $fixture,
                    $fixture['items'],
                    'cancelled'
                );
            }
        );
    }

    public function test_commercial_closure_cancels_mixed_order(): void
    {
        $this->withCommercialCheckoutFixture(
            function (array $fixture): void {
                $this->assertNotNull(
                    $fixture['generalTypeId']
                );

                $items = $fixture['items'];

                if (
                    $fixture['generalTypeId'] ===
                    $fixture['numberedTypeId']
                ) {
                    $items[0]['quantity'] += 2;
                } else {
                    $items[] = [
                        'ticketTypeId' =>
                            $fixture['generalTypeId'],
                        'quantity' => 2,
                        'seatIds' => [],
                    ];
                }

                $reservation =
                    $this->createCommercialCheckoutReservation(
                        $fixture,
                        $items
                    );

                $this->assertSame(
                    201,
                    $reservation['code'],
                    json_encode($reservation)
                );

                $order = $this->createCommercialCheckoutOrder(
                    $fixture,
                    $items
                );

                $this->assertSame(
                    201,
                    $order['code'],
                    json_encode($order)
                );

                $response = $this->cancelCommercialCheckout(
                    $fixture
                );

                $this->assertSame(
                    200,
                    $response->getStatusCode(),
                    $response->getContent()
                );

                $this->assertCommercialCheckoutReleased(
                    $fixture,
                    $items,
                    'cancelled'
                );

                $second = $this->cancelCommercialCheckout(
                    $fixture
                );

                $this->assertSame(
                    200,
                    $second->getStatusCode()
                );

                $this->assertFalse(
                    $second->getData(true)['released']
                );
            }
        );
    }

    public function test_commercial_closure_cancels_ten_seats(): void
    {
        $this->withCommercialCheckoutFixture(
            function (array $fixture): void {
                $availability = $this->seatAvailability();

                $this->assertSame(
                    200,
                    $availability['code']
                );

                $items = [
                    [
                        'ticketTypeId' =>
                            $fixture['numberedTypeId'],
                        'quantity' => 10,
                        'seatIds' => array_column(
                            array_slice(
                                $availability['seats'],
                                0,
                                10
                            ),
                            'id'
                        ),
                    ],
                ];

                $reservation =
                    $this->createCommercialCheckoutReservation(
                        $fixture,
                        $items
                    );

                $this->assertSame(
                    201,
                    $reservation['code'],
                    json_encode($reservation)
                );

                $order = $this->createCommercialCheckoutOrder(
                    $fixture,
                    $items
                );

                $this->assertSame(
                    201,
                    $order['code'],
                    json_encode($order)
                );

                $response = $this->cancelCommercialCheckout(
                    $fixture
                );

                $this->assertSame(
                    200,
                    $response->getStatusCode(),
                    $response->getContent()
                );

                $this->assertCommercialCheckoutReleased(
                    $fixture,
                    $items,
                    'cancelled'
                );
            }
        );
    }

    public function test_commercial_closure_expires_order_and_seats(): void
    {
        $this->withCommercialCheckoutFixture(
            function (array $fixture): void {
                $reservation =
                    $this->createCommercialCheckoutReservation(
                        $fixture
                    );

                $this->assertSame(
                    201,
                    $reservation['code']
                );

                $order = $this->createCommercialCheckoutOrder(
                    $fixture
                );

                $this->assertSame(
                    201,
                    $order['code']
                );

                $this->expireCommercialCheckout(
                    $fixture,
                    $fixture['items']
                );

                $this->app->instance(
                    FirestoreClient::class,
                    $this->firestore
                );

                $this->artisan('reservations:expire')
                    ->assertExitCode(0);

                $this->assertCommercialCheckoutReleased(
                    $fixture,
                    $fixture['items'],
                    'expired'
                );

                $this->artisan('reservations:expire')
                    ->assertExitCode(0);

                $this->assertCommercialCheckoutReleased(
                    $fixture,
                    $fixture['items'],
                    'expired'
                );
            }
        );
    }

    public function test_commercial_closure_rejects_foreign_customer(): void
    {
        $this->withCommercialCheckoutFixture(
            function (array $fixture): void {
                $reservation =
                    $this->createCommercialCheckoutReservation(
                        $fixture
                    );

                $this->assertSame(
                    201,
                    $reservation['code']
                );

                $other = $fixture['customer'] . '-other';

                $this->createUser(
                    $other,
                    'customer'
                );

                $response = $this->cancelCommercialCheckout(
                    $fixture,
                    $other
                );

                $this->assertSame(
                    404,
                    $response->getStatusCode()
                );

                $this->assertSame(
                    'active',
                    $fixture['reservationRef']
                        ->snapshot()
                        ->data()['status']
                );

                $this->assertSame(
                    'reserved',
                    $this->eventRef()
                        ->collection('seats')
                        ->document($fixture['seatId'])
                        ->snapshot()
                        ->data()['status']
                );
            }
        );
    }

    public function test_commercial_closure_rejects_modified_order_seats(): void
    {
        $this->withCommercialCheckoutFixture(
            function (array $fixture): void {
                $reservation =
                    $this->createCommercialCheckoutReservation(
                        $fixture
                    );

                $this->assertSame(
                    201,
                    $reservation['code']
                );

                $order = $this->createCommercialCheckoutOrder(
                    $fixture
                );

                $this->assertSame(
                    201,
                    $order['code']
                );

                $data = $fixture['orderRef']
                    ->snapshot()
                    ->data();

                $data['items'][0]['seatIds'] = [
                    'seat_' . hash(
                        'sha256',
                        'modified-seat'
                    ),
                ];

                $fixture['orderRef']->set($data);

                $response = $this->cancelCommercialCheckout(
                    $fixture
                );

                $this->assertSame(
                    500,
                    $response->getStatusCode()
                );

                $this->assertSame(
                    'active',
                    $fixture['reservationRef']
                        ->snapshot()
                        ->data()['status']
                );

                $this->assertSame(
                    'pending',
                    $fixture['orderRef']
                        ->snapshot()
                        ->data()['status']
                );

                $this->assertSame(
                    'reserved',
                    $this->eventRef()
                        ->collection('seats')
                        ->document($fixture['seatId'])
                        ->snapshot()
                        ->data()['status']
                );

                $this->assertSame(
                    1,
                    $this->eventRef()
                        ->collection('ticketTypes')
                        ->document($fixture['numberedTypeId'])
                        ->snapshot()
                        ->data()['reserved']
                );
            }
        );
    }

    public function test_commercial_closure_rejects_paid_order(): void
    {
        $this->withCommercialCheckoutFixture(
            function (array $fixture): void {
                $reservation =
                    $this->createCommercialCheckoutReservation(
                        $fixture
                    );

                $this->assertSame(
                    201,
                    $reservation['code']
                );

                $order = $this->createCommercialCheckoutOrder(
                    $fixture
                );

                $this->assertSame(
                    201,
                    $order['code']
                );

                $paid = $fixture['issuance']
                    ->issueForVerifiedPayment(
                        $fixture['orderId'],
                        $fixture['paymentReference']
                    );

                $this->assertSame(
                    'paid',
                    $paid['status']
                );

                $response = $this->cancelCommercialCheckout(
                    $fixture
                );

                $this->assertSame(
                    409,
                    $response->getStatusCode()
                );

                $this->assertSame(
                    'sold',
                    $this->eventRef()
                        ->collection('seats')
                        ->document($fixture['seatId'])
                        ->snapshot()
                        ->data()['status']
                );

                $this->assertSame(
                    'paid',
                    $fixture['orderRef']
                        ->snapshot()
                        ->data()['status']
                );
            }
        );
    }

    public function test_commercial_closure_can_reserve_released_seat_again(): void
    {
        $this->withCommercialCheckoutFixture(
            function (array $fixture): void {
                $reservation =
                    $this->createCommercialCheckoutReservation(
                        $fixture
                    );

                $this->assertSame(
                    201,
                    $reservation['code']
                );

                $response = $this->cancelCommercialCheckout(
                    $fixture
                );

                $this->assertSame(
                    200,
                    $response->getStatusCode()
                );

                $key = $fixture['reservationKey'] . '-new';

                $newId = hash(
                    'sha256',
                    'seat-map:' .
                    $fixture['customer'] .
                    ':' .
                    $key
                );

                $newRef = $this->eventRef()
                    ->collection('reservations')
                    ->document($newId);

                try {
                    $newReservation =
                        $this->createCommercialCheckoutReservation(
                            $fixture,
                            null,
                            $key
                        );

                    $this->assertSame(
                        201,
                        $newReservation['code'],
                        json_encode($newReservation)
                    );

                    $this->assertSame(
                        $newId,
                        $newReservation['reservation']['id']
                    );

                    $seat = $this->eventRef()
                        ->collection('seats')
                        ->document($fixture['seatId'])
                        ->snapshot()
                        ->data();

                    $this->assertSame(
                        'reserved',
                        $seat['status']
                    );

                    $this->assertSame(
                        $newId,
                        $seat['reservationId']
                    );

                } finally {
                    $newRef->delete();
                }
            }
        );
    }

    public function test_commercial_closure_rejects_inconsistent_inventory(): void
    {
        $this->withCommercialCheckoutFixture(
            function (array $fixture): void {
                $reservation =
                    $this->createCommercialCheckoutReservation(
                        $fixture
                    );

                $this->assertSame(
                    201,
                    $reservation['code']
                );

                $ticketRef = $this->eventRef()
                    ->collection('ticketTypes')
                    ->document($fixture['numberedTypeId']);

                $ticketRef->update([
                    [
                        'path' => 'numberedReserved',
                        'value' => 0,
                    ],
                ]);

                $before = $ticketRef->snapshot()->data();

                $response = $this->cancelCommercialCheckout(
                    $fixture
                );

                $this->assertSame(
                    500,
                    $response->getStatusCode()
                );

                $this->assertEquals(
                    $before,
                    $ticketRef->snapshot()->data()
                );

                $this->assertSame(
                    'active',
                    $fixture['reservationRef']
                        ->snapshot()
                        ->data()['status']
                );

                $this->assertSame(
                    'reserved',
                    $this->eventRef()
                        ->collection('seats')
                        ->document($fixture['seatId'])
                        ->snapshot()
                        ->data()['status']
                );
            }
        );
    }

    private function withCommercialRefundFixture(
        callable $callback,
        bool $mixed = false
    ): void {
        $this->withCommercialCheckoutFixture(
            function (array $fixture) use (
                $callback,
                $mixed
            ): void {
                $items = $fixture['items'];

                if ($mixed) {
                    $this->assertNotNull(
                        $fixture['generalTypeId']
                    );

                    if (
                        $fixture['generalTypeId'] ===
                        $fixture['numberedTypeId']
                    ) {
                        $items[0]['quantity'] += 2;
                    } else {
                        $items[] = [
                            'ticketTypeId' =>
                                $fixture['generalTypeId'],
                            'quantity' => 2,
                            'seatIds' => [],
                        ];
                    }
                }

                $reservation =
                    $this->createCommercialCheckoutReservation(
                        $fixture,
                        $items
                    );

                $this->assertSame(
                    201,
                    $reservation['code'],
                    json_encode($reservation)
                );

                $order =
                    $this->createCommercialCheckoutOrder(
                        $fixture,
                        $items
                    );

                $this->assertSame(
                    201,
                    $order['code'],
                    json_encode($order)
                );

                $paid = $fixture['issuance']
                    ->issueForVerifiedPayment(
                        $fixture['orderId'],
                        $fixture['paymentReference']
                    );

                $this->assertSame(
                    'paid',
                    $paid['status']
                );

                $admin = $this->uid . '-refund-admin';

                $this->createUser(
                    $admin,
                    'admin'
                );

                $refundId = hash(
                    'sha256',
                    'refund:' . $fixture['orderId']
                );

                $refundRef = $this->firestore
                    ->collection('refunds')
                    ->document($refundId);

                try {
                    $callback(array_merge(
                        $fixture,
                        [
                            'admin' => $admin,
                            'refundId' => $refundId,
                            'refundRef' => $refundRef,
                            'ticketIds' => $paid['ticketIds'],
                            'refundService' => app(
                                \App\Services\RefundService::class
                            ),
                            'items' => $items,
                        ]
                    ));

                } finally {
                    $refundRef->delete();

                    foreach (
                        ['refund-created:', 'refund-decision:']
                        as $prefix
                    ) {
                        $this->firestore
                            ->collection('audit_logs')
                            ->document(
                                hash(
                                    'sha256',
                                    $prefix . $refundId
                                )
                            )
                            ->delete();
                    }
                }
            }
        );
    }

    private function commercialRefundSnapshot(
        array $fixture
    ): array {
        $result = [
            'order' => $fixture['orderRef']
                ->snapshot()->data(),

            'reservation' => $fixture['reservationRef']
                ->snapshot()->data(),

            'payment' => $fixture['paymentRef']
                ->snapshot()->data(),

            'tickets' => [],
            'inventories' => [],
            'seats' => [],
        ];

        foreach ($fixture['ticketIds'] as $ticketId) {
            $result['tickets'][$ticketId] =
                $this->firestore
                    ->collection('tickets')
                    ->document($ticketId)
                    ->snapshot()
                    ->data();
        }

        foreach ($fixture['items'] as $item) {
            $typeId = $item['ticketTypeId'];

            $result['inventories'][$typeId] =
                $this->eventRef()
                    ->collection('ticketTypes')
                    ->document($typeId)
                    ->snapshot()
                    ->data();

            foreach ($item['seatIds'] as $seatId) {
                $result['seats'][$seatId] =
                    $this->eventRef()
                        ->collection('seats')
                        ->document($seatId)
                        ->snapshot()
                        ->data();
            }
        }

        return $result;
    }

    private function createCommercialRefund(
        array $fixture
    ): array {
        return $fixture['refundService']->create(
            $this->firestore,
            $fixture['customer'],
            $fixture['orderId'],
            'Solicito la devolucion de mi pedido.'
        );
    }

    private function assertCommercialRefundConflict(
        callable $operation
    ): void {
        try {
            $operation();

            $this->fail(
                'Inconsistent refund operation was accepted.'
            );

        } catch (\DomainException $exception) {
            $this->assertSame(
                409,
                $exception->getCode()
            );
        }
    }

    public function test_commercial_refund_approval_preserves_sold_seats(): void
    {
        $this->withCommercialRefundFixture(
            function (array $fixture): void {
                $before = $this->commercialRefundSnapshot(
                    $fixture
                );

                $eligibility =
                    $fixture['refundService']->eligibility(
                        $this->firestore,
                        $fixture['customer'],
                        $fixture['orderId']
                    );

                $this->assertTrue(
                    $eligibility['eligible']
                );

                $this->assertFalse(
                    $eligibility['providerReconciled']
                );

                $this->assertSame(
                    'numbered',
                    $eligibility['tickets'][0]['accessKind']
                );

                $this->assertSame(
                    $fixture['seatId'],
                    $eligibility['tickets'][0]['seat']['seatId']
                );

                $created = $this->createCommercialRefund(
                    $fixture
                );

                $this->assertSame(201, $created['code']);

                $this->assertSame(
                    'requested',
                    $created['refund']['status']
                );

                $this->assertEquals(
                    $before,
                    $this->commercialRefundSnapshot($fixture)
                );

                $decision = $fixture['refundService']
                    ->decide(
                        $this->firestore,
                        $fixture['admin'],
                        $fixture['refundId'],
                        'approved',
                        'Solicitud revisada administrativamente.'
                    );

                $this->assertSame(
                    'approved',
                    $decision['refund']['status']
                );

                $this->assertFalse(
                    $decision['refund']['refundConfirmed']
                );

                $this->assertNull(
                    $decision['refund']['completedAt']
                );

                $this->assertNull(
                    $decision['refund']['reference']
                );

                $this->assertEquals(
                    $before,
                    $this->commercialRefundSnapshot($fixture)
                );

                $detail = $fixture['refundService']->detail(
                    $this->firestore,
                    $fixture['admin'],
                    'admin',
                    $fixture['refundId']
                );

                $this->assertSame(
                    $fixture['seatId'],
                    $detail['tickets'][0]['seat']['seatId']
                );

                $this->assertArrayNotHasKey(
                    'qrTokenEncrypted',
                    $detail['tickets'][0]
                );

                $this->assertArrayNotHasKey(
                    'qrTokenHash',
                    $detail['tickets'][0]
                );
            }
        );
    }

    public function test_commercial_refund_supports_mixed_access(): void
    {
        $this->withCommercialRefundFixture(
            function (array $fixture): void {
                $before = $this->commercialRefundSnapshot(
                    $fixture
                );

                $result = $fixture['refundService']
                    ->eligibility(
                        $this->firestore,
                        $fixture['customer'],
                        $fixture['orderId']
                    );

                $this->assertTrue($result['eligible']);
                $this->assertCount(3, $result['tickets']);

                $counts = array_count_values(
                    array_column(
                        $result['tickets'],
                        'accessKind'
                    )
                );

                $this->assertSame(1, $counts['numbered']);
                $this->assertSame(2, $counts['general']);

                foreach ($result['tickets'] as $ticket) {
                    if ($ticket['accessKind'] === 'general') {
                        $this->assertNull($ticket['seat']);
                    }
                }

                $created = $this->createCommercialRefund(
                    $fixture
                );

                $this->assertSame(201, $created['code']);

                $decision = $fixture['refundService']
                    ->decide(
                        $this->firestore,
                        $fixture['admin'],
                        $fixture['refundId'],
                        'rejected',
                        'Solicitud rechazada durante la revision.'
                    );

                $this->assertSame(
                    'rejected',
                    $decision['refund']['status']
                );

                $this->assertEquals(
                    $before,
                    $this->commercialRefundSnapshot($fixture)
                );
            },
            true
        );
    }

    public function test_commercial_refund_rejects_inconsistent_seat(): void
    {
        $this->withCommercialRefundFixture(
            function (array $fixture): void {
                $seatRef = $this->eventRef()
                    ->collection('seats')
                    ->document($fixture['seatId']);

                $seatRef->update([
                    [
                        'path' => 'orderId',
                        'value' => 'foreign-order',
                    ],
                ]);

                $before = $this->commercialRefundSnapshot(
                    $fixture
                );

                $result = $fixture['refundService']
                    ->eligibility(
                        $this->firestore,
                        $fixture['customer'],
                        $fixture['orderId']
                    );

                $this->assertFalse($result['eligible']);

                $this->assertCommercialRefundConflict(
                    fn () =>
                        $this->createCommercialRefund(
                            $fixture
                        )
                );

                $this->assertFalse(
                    $fixture['refundRef']->snapshot()->exists()
                );

                $this->assertEquals(
                    $before,
                    $this->commercialRefundSnapshot($fixture)
                );
            }
        );
    }

    public function test_commercial_refund_rejects_modified_ticket_seat(): void
    {
        $this->withCommercialRefundFixture(
            function (array $fixture): void {
                $ticketRef = $this->firestore
                    ->collection('tickets')
                    ->document($fixture['ticketIds'][0]);

                $ticketRef->update([
                    [
                        'path' => 'seat.seatId',
                        'value' =>
                            'seat_' . hash(
                                'sha256',
                                'foreign-seat'
                            ),
                    ],
                ]);

                $this->assertCommercialRefundConflict(
                    fn () =>
                        $this->createCommercialRefund(
                            $fixture
                        )
                );

                $this->assertFalse(
                    $fixture['refundRef']->snapshot()->exists()
                );
            }
        );
    }

    public function test_commercial_refund_revalidates_used_ticket(): void
    {
        $this->withCommercialRefundFixture(
            function (array $fixture): void {
                $created = $this->createCommercialRefund(
                    $fixture
                );

                $this->assertSame(201, $created['code']);

                $this->firestore
                    ->collection('tickets')
                    ->document($fixture['ticketIds'][0])
                    ->update([
                        [
                            'path' => 'status',
                            'value' => 'used',
                        ],
                        [
                            'path' => 'usedAt',
                            'value' => new Timestamp(
                                new DateTimeImmutable()
                            ),
                        ],
                    ]);

                $before = $this->commercialRefundSnapshot(
                    $fixture
                );

                $this->assertCommercialRefundConflict(
                    fn () =>
                        $fixture['refundService']->decide(
                            $this->firestore,
                            $fixture['admin'],
                            $fixture['refundId'],
                            'approved',
                            'Solicitud revisada administrativamente.'
                        )
                );

                $this->assertSame(
                    'requested',
                    $fixture['refundRef']
                        ->snapshot()
                        ->data()['status']
                );

                $this->assertEquals(
                    $before,
                    $this->commercialRefundSnapshot($fixture)
                );
            }
        );
    }

    public function test_commercial_refund_is_idempotent(): void
    {
        $this->withCommercialRefundFixture(
            function (array $fixture): void {
                $before = $this->commercialRefundSnapshot(
                    $fixture
                );

                $first = $this->createCommercialRefund(
                    $fixture
                );

                $second = $this->createCommercialRefund(
                    $fixture
                );

                $this->assertSame(201, $first['code']);
                $this->assertSame(200, $second['code']);
                $this->assertTrue($second['idempotent']);

                $this->assertSame(
                    $first['refund']['id'],
                    $second['refund']['id']
                );

                $this->assertEquals(
                    $before,
                    $this->commercialRefundSnapshot($fixture)
                );
            }
        );
    }

    public function test_commercial_refund_cannot_be_completed_manually(): void
    {
        $this->withCommercialRefundFixture(
            function (array $fixture): void {
                $created = $this->createCommercialRefund(
                    $fixture
                );

                $this->assertSame(201, $created['code']);

                $before = $this->commercialRefundSnapshot(
                    $fixture
                );

                try {
                    $fixture['refundService']->decide(
                        $this->firestore,
                        $fixture['admin'],
                        $fixture['refundId'],
                        'completed',
                        'Intento de completar la devolucion.'
                    );

                    $this->fail(
                        'Manual refund completion was accepted.'
                    );

                } catch (\DomainException $exception) {
                    $this->assertSame(
                        422,
                        $exception->getCode()
                    );
                }

                $this->assertEquals(
                    $before,
                    $this->commercialRefundSnapshot($fixture)
                );

                $this->assertSame(
                    'requested',
                    $fixture['refundRef']
                        ->snapshot()
                        ->data()['status']
                );
            }
        );
    }

    public function test_commercial_refund_rejects_missing_order_source(): void
    {
        $this->withCommercialRefundFixture(
            function (array $fixture): void {
                $order = $fixture['orderRef']
                    ->snapshot()->data();

                unset($order['source']);

                $fixture['orderRef']->set($order);

                $this->assertCommercialRefundConflict(
                    fn () =>
                        $this->createCommercialRefund(
                            $fixture
                        )
                );

                $this->assertFalse(
                    $fixture['refundRef']->snapshot()->exists()
                );
            }
        );
    }

    private function preparePublicationFixture(
        string $mode = 'mixed',
        bool $complete = true,
        bool $openSales = false
    ): void {
        $event = $this->eventRef()->snapshot()->data();

        $event['description'] =
            'Evento comercial para pruebas de publicacion.';

        $event['category'] = 'Conciertos';

        $event['venue'] = 'Recinto de pruebas BluePass';

        $event['imageUrl'] =
            'https://example.com/bluepass-test-cover.jpg';

        $event['visibility'] = 'public';

        $event['isPrivate'] = false;

        $event['endAt'] = new Timestamp(
            new DateTimeImmutable(
                $this->date('+30 days +4 hours')
            )
        );

        $this->eventRef()->set($event);

        $mapRef = $this->eventRef()
            ->collection('seatMaps')
            ->document('draft');

        $map = $mapRef->snapshot()->data();

        $geometry = json_decode(
            $map['documentJson'],
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        if ($mode === 'zones') {
            $geometry['elements'] = array_values(
                array_filter(
                    $geometry['elements'],
                    fn (array $element): bool =>
                        $element['kind'] !== 'numbered'
                )
            );
        }

        if ($mode === 'numbered') {
            $geometry['elements'] = array_values(
                array_filter(
                    $geometry['elements'],
                    fn (array $element): bool =>
                        $element['kind'] !== 'general'
                )
            );
        }

        $map['elementCount'] = count(
            $geometry['elements']
        );

        $map['documentJson'] = json_encode(
            $geometry,
            JSON_THROW_ON_ERROR
        );

        $mapRef->set($map);

        $setupRef = $this->eventRef()
            ->collection('setup')
            ->document('draft');

        $setup = $setupRef->snapshot()->data();

        $setup['mode'] = $mode;

        $setupRef->set($setup);

        $configuration = $this->configRef()
            ->snapshot()->data();

        $prices = [];

        foreach ($configuration['categories'] as $category) {
            $categoryId = $category['categoryId'];

            if (
                $mode === 'zones' &&
                $categoryId !== 'general'
            ) {
                continue;
            }

            if (
                $mode === 'numbered' &&
                $categoryId !== 'vip'
            ) {
                continue;
            }

            $prices[] = [
                'categoryId' => $categoryId,
                'price' => $category['price'],
                'description' => $category['description'],
                'saleStartAt' => $openSales
                    ? $this->date('-1 day')
                    : $category['saleStartAt'],
                'saleEndAt' => $category['saleEndAt'],
            ];
        }

        $validated = app(
            \App\Services\SeatMapCommercialValidator::class
        )->validate(
            [
                'revision' => 0,
                'mapRevision' => 1,
                'mode' => $mode,
                'prices' => $prices,
            ],
            $geometry,
            $event
        );

        $configuration['mode'] = $mode;

        $configuration['categories'] =
            $validated['categories'];

        $configuration['capacity'] =
            $validated['capacity'];

        $this->configRef()->set($configuration);

        $inventory = $this->generate();

        $this->assertSame(
            200,
            $inventory['code'],
            json_encode($inventory)
        );

        if ($complete) {
            $seats = $this->generateSeats();

            $this->assertSame(200, $seats['code']);

            $this->assertTrue(
                $seats['completed']
            );
        }
    }

    private function publicationMapRef()
    {
        return $this->eventRef()
            ->collection('seatMaps')
            ->document('published');
    }

    private function executeCommercialPublication(
        string $status = 'published',
        bool $rollback = false
    ): void {
        $service = app(
            \App\Services\SeatMapPublicationService::class
        );

        $eventRef = $this->eventRef();

        \App\Services\FirestoreProtectedTransactionRunner::run(
            $this->firestore,
            function (
                \Google\Cloud\Firestore\Transaction $tx
            ) use (
                $service,
                $eventRef,
                $status,
                $rollback
            ): void {
                $event = $tx->snapshot($eventRef)->data();

                $now = new DateTimeImmutable();

                if ($status === 'published') {
                    $prepared = $service->preparePublication(
                        $tx,
                        $eventRef,
                        $event,
                        $now
                    );

                    $service->applyPublication(
                        $tx,
                        $prepared,
                        $now
                    );
                } else {
                    $prepared = $service->prepareSuspension(
                        $tx,
                        $eventRef,
                        $event,
                        $status
                    );

                    $service->applySuspension(
                        $tx,
                        $prepared,
                        $now
                    );
                }

                $tx->update(
                    $eventRef,
                    [
                        [
                            'path' => 'status',
                            'value' => $status,
                        ],
                        [
                            'path' => 'updatedAt',
                            'value' => new Timestamp($now),
                        ],
                    ]
                );

                if ($rollback) {
                    throw new \RuntimeException(
                        'Intentional publication rollback.'
                    );
                }
            }
        );
    }

    private function commercialPublicationSnapshot(): array
    {
        $published = $this->publicationMapRef()->snapshot();

        $result = [
            'event' => $this->eventRef()
                ->snapshot()->data(),

            'manifest' => $this->manifestRef()
                ->snapshot()->data(),

            'publishedMap' => $published->exists()
                ? $published->data()
                : null,

            'tickets' => [],
            'seats' => [],
        ];

        foreach (['ticketTypes', 'seats'] as $collection) {
            $key = $collection === 'ticketTypes'
                ? 'tickets'
                : 'seats';

            foreach (
                $this->eventRef()
                    ->collection($collection)
                    ->documents() as $snapshot
            ) {
                if ($snapshot->exists()) {
                    $result[$key][$snapshot->id()] =
                        $snapshot->data();
                }
            }

            ksort($result[$key]);
        }

        return $result;
    }

    private function assertCommercialPublicationState(
        bool $enabled
    ): void {
        $event = $this->eventRef()->snapshot()->data();

        $manifest = $this->manifestRef()
            ->snapshot()->data();

        $this->assertSame(
            $enabled ? 'published' : 'unpublished',
            $event['status']
        );

        $this->assertSame(
            'published',
            $manifest['status']
        );

        $this->assertSame(
            $enabled,
            $manifest['salesEnabled']
        );

        $this->assertTrue(
            $manifest['seatsGenerated']
        );

        $this->assertTrue(
            $this->publicationMapRef()->snapshot()->exists()
        );

        $published = $this->publicationMapRef()
            ->snapshot()->data();

        $draft = $this->eventRef()
            ->collection('seatMaps')
            ->document('draft')
            ->snapshot()
            ->data();

        $this->assertSame(
            'published',
            $published['status']
        );

        $this->assertSame(
            $draft['documentJson'],
            $published['documentJson']
        );

        $this->assertSame(
            $draft['revision'],
            $published['revision']
        );

        foreach ($manifest['ticketTypes'] as $link) {
            $ticket = $this->eventRef()
                ->collection('ticketTypes')
                ->document($link['ticketTypeId'])
                ->snapshot()
                ->data();

            $this->assertSame(
                $enabled ? 'active' : 'inactive',
                $link['status']
            );

            $this->assertSame(
                $link['status'],
                $ticket['status']
            );

            $this->assertSame(
                $link['capacity'],
                $ticket['capacity']
            );

            $this->assertSame(
                $link['price'],
                $ticket['price']
            );
        }
    }

    private function assertPublicationRejected(): void
    {
        $before = $this->commercialPublicationSnapshot();

        try {
            $this->executeCommercialPublication();

            $this->fail(
                'Invalid commercial publication was accepted.'
            );
        } catch (\DomainException $exception) {
            $this->assertSame(
                409,
                $exception->getCode()
            );
        }

        $this->assertEquals(
            $before,
            $this->commercialPublicationSnapshot()
        );
    }

    public function test_commercial_publication_mixed_inventory(): void
    {
        $this->preparePublicationFixture();

        $this->executeCommercialPublication();

        $this->assertCommercialPublicationState(true);

        $manifest = $this->manifestRef()
            ->snapshot()->data();

        $this->assertSame('mixed', $manifest['mode']);

        $this->assertSame(
            700,
            $manifest['capacity']['total']
        );

        $this->assertSame(
            500,
            $manifest['capacity']['general']
        );

        $this->assertSame(
            200,
            $manifest['capacity']['numbered']
        );

        $this->assertTrue(
            $this->seatAvailability()['salesEnabled']
        );
    }

    public function test_commercial_publication_zones_without_numbered_seats(): void
    {
        $this->preparePublicationFixture('zones');

        $this->executeCommercialPublication();

        $this->assertCommercialPublicationState(true);

        $manifest = $this->manifestRef()
            ->snapshot()->data();

        $this->assertSame('zones', $manifest['mode']);

        $this->assertSame(
            500,
            $manifest['capacity']['total']
        );

        $this->assertSame(
            0,
            $manifest['capacity']['numbered']
        );

        $this->assertSame(
            0,
            iterator_count(
                $this->eventRef()
                    ->collection('seats')
                    ->documents()
            )
        );
    }

    public function test_commercial_publication_numbered_inventory(): void
    {
        $this->preparePublicationFixture('numbered');

        $this->executeCommercialPublication();

        $this->assertCommercialPublicationState(true);

        $manifest = $this->manifestRef()
            ->snapshot()->data();

        $this->assertSame('numbered', $manifest['mode']);

        $this->assertSame(
            200,
            $manifest['capacity']['numbered']
        );

        $this->assertSame(
            0,
            $manifest['capacity']['general']
        );
    }

    public function test_commercial_publication_rejects_incomplete_generation(): void
    {
        $this->preparePublicationFixture(
            'mixed',
            false
        );

        $this->assertPublicationRejected();
    }

    public function test_commercial_publication_rejects_stale_revision(): void
    {
        $this->preparePublicationFixture();

        $this->eventRef()
            ->collection('seatMaps')
            ->document('draft')
            ->update([
                [
                    'path' => 'revision',
                    'value' => 2,
                ],
            ]);

        $this->assertPublicationRejected();
    }

    public function test_commercial_publication_rejects_missing_seat(): void
    {
        $this->preparePublicationFixture();

        $this->eventRef()
            ->collection('seats')
            ->document(
                'seat_' . hash(
                    'sha256',
                    'vip-left:A:1'
                )
            )
            ->delete();

        $this->assertPublicationRejected();
    }

    public function test_commercial_publication_rejects_modified_seat_identity(): void
    {
        $this->preparePublicationFixture();

        $this->eventRef()
            ->collection('seats')
            ->document(
                'seat_' . hash(
                    'sha256',
                    'vip-left:A:1'
                )
            )
            ->update([
                [
                    'path' => 'label',
                    'value' => 'A99',
                ],
            ]);

        $this->assertPublicationRejected();
    }

    public function test_commercial_publication_rejects_modified_price(): void
    {
        $this->preparePublicationFixture();

        $this->eventRef()
            ->collection('ticketTypes')
            ->document(
                'map_' . hash('sha256', 'vip')
            )
            ->update([
                [
                    'path' => 'price',
                    'value' => 1,
                ],
            ]);

        $this->assertPublicationRejected();
    }

    public function test_commercial_publication_rejects_modified_sale_period(): void
    {
        $this->preparePublicationFixture();

        $this->eventRef()
            ->collection('ticketTypes')
            ->document(
                'map_' . hash('sha256', 'vip')
            )
            ->update([
                [
                    'path' => 'saleEndAt',
                    'value' => new Timestamp(
                        new DateTimeImmutable('-1 hour')
                    ),
                ],
            ]);

        $this->assertPublicationRejected();
    }

    public function test_commercial_publication_rejects_unlinked_inventory(): void
    {
        $this->preparePublicationFixture();

        $this->eventRef()
            ->collection('ticketTypes')
            ->document('unexpected-ticket')
            ->set([
                'name' => 'Unexpected ticket',
                'capacity' => 50,
                'sold' => 0,
                'reserved' => 0,
                'status' => 'inactive',
            ]);

        $this->assertPublicationRejected();
    }

    public function test_commercial_publication_rejects_missing_cover(): void
    {
        $this->preparePublicationFixture();

        $this->eventRef()->update([
            [
                'path' => 'imageUrl',
                'value' => '',
            ],
        ]);

        $this->assertPublicationRejected();
    }

    public function test_commercial_publication_rejects_private_event(): void
    {
        $this->preparePublicationFixture();

        $this->eventRef()->update([
            [
                'path' => 'visibility',
                'value' => 'private',
            ],
            [
                'path' => 'isPrivate',
                'value' => true,
            ],
        ]);

        $this->assertPublicationRejected();
    }

    public function test_commercial_publication_rolls_back_atomically(): void
    {
        $this->preparePublicationFixture();

        $before = $this->commercialPublicationSnapshot();

        try {
            $this->executeCommercialPublication(
                'published',
                true
            );

            $this->fail(
                'Publication transaction did not roll back.'
            );
        } catch (\RuntimeException $exception) {
            $this->assertSame(
                'Intentional publication rollback.',
                $exception->getMessage()
            );
        }

        $this->assertEquals(
            $before,
            $this->commercialPublicationSnapshot()
        );

        $this->assertFalse(
            $this->publicationMapRef()
                ->snapshot()->exists()
        );

        $this->assertFalse(
            $this->manifestRef()
                ->snapshot()->data()['salesEnabled']
        );
    }

    public function test_commercial_publication_can_suspend_and_republish(): void
    {
        $this->preparePublicationFixture();

        $this->executeCommercialPublication();

        $published = $this->commercialPublicationSnapshot();

        $this->executeCommercialPublication('unpublished');

        $this->assertCommercialPublicationState(false);

        $suspended = $this->commercialPublicationSnapshot();

        $this->assertEquals(
            $published['seats'],
            $suspended['seats']
        );

        $this->assertEquals(
            $published['publishedMap'],
            $suspended['publishedMap']
        );

        $this->assertFalse(
            $this->seatAvailability()['salesEnabled']
        );

        $this->executeCommercialPublication();

        $this->assertCommercialPublicationState(true);

        $republished = $this->commercialPublicationSnapshot();

        $this->assertEquals(
            $published['seats'],
            $republished['seats']
        );

        $this->assertEquals(
            $published['publishedMap'],
            $republished['publishedMap']
        );
    }

    public function test_commercial_publication_preserves_reserved_seat(): void
    {
        $this->preparePublicationFixture(
            'mixed',
            true,
            true
        );

        $this->executeCommercialPublication();

        $customer = $this->uid . '-publication-customer';

        $this->createUser($customer, 'customer');

        $key = 'publication-reservation-test';

        $seatId = 'seat_' . hash(
            'sha256',
            'vip-left:A:1'
        );

        $typeId = 'map_' . hash('sha256', 'vip');

        $items = [
            [
                'ticketTypeId' => $typeId,
                'quantity' => 1,
                'seatIds' => [$seatId],
            ],
        ];

        $reservationId = hash(
            'sha256',
            'seat-map:' . $customer . ':' . $key
        );

        $reservationRef = $this->eventRef()
            ->collection('reservations')
            ->document($reservationId);

        $seatRef = $this->eventRef()
            ->collection('seats')
            ->document($seatId);

        $ticketRef = $this->eventRef()
            ->collection('ticketTypes')
            ->document($typeId);

        try {
            $reservation = $this->commercialReservation(
                $customer,
                $items,
                $key
            );

            $this->assertSame(
                201,
                $reservation['code'],
                json_encode($reservation)
            );

            $before = $seatRef->snapshot()->data();

            $this->assertSame(
                'reserved',
                $before['status']
            );

            // BLUEPASS_SUSPENSION_SECURITY_VERIFIED

            foreach (['unpublished', 'cancelled'] as $status) {
                try {
                    $this->executeCommercialPublication($status);

                    $this->fail(
                        'Reserved inventory must prevent suspension.'
                    );

                } catch (\DomainException $exception) {
                    $this->assertSame(
                        409,
                        $exception->getCode()
                    );
                }

                $this->assertCommercialPublicationState(true);

                $this->assertEquals(
                    $before,
                    $seatRef->snapshot()->data()
                );

                $this->assertSame(
                    'active',
                    $reservationRef->snapshot()->data()['status']
                );

                $this->assertSame(
                    1,
                    $ticketRef->snapshot()
                        ->data()['numberedReserved']
                );
            }

            $blocked = $this->commercialReservation(
                $customer,
                $items,
                $key . '-blocked'
            );

            $this->assertSame(409, $blocked['code']);

        } finally {
            $reservationRef->delete();
        }
    }

    public function test_commercial_publication_preserves_sold_seat(): void
    {
        $this->preparePublicationFixture(
            'mixed',
            true,
            true
        );

        $this->executeCommercialPublication();

        $customer = $this->uid . '-publication-buyer';

        $this->createUser($customer, 'customer');

        config()->set(
            'bluepass.service_fee_percent',
            '3'
        );

        $reservationKey = 'publication-paid-reservation';
        $orderKey = 'publication-paid-order';

        $reservationId = hash(
            'sha256',
            'seat-map:' . $customer . ':' . $reservationKey
        );

        $orderId = hash(
            'sha256',
            $customer . ':' . $orderKey
        );

        $paymentReference =
            'publication-payment-' . bin2hex(random_bytes(12));

        $seatId = 'seat_' . hash(
            'sha256',
            'vip-left:A:1'
        );

        $typeId = 'map_' . hash('sha256', 'vip');

        $items = [
            [
                'ticketTypeId' => $typeId,
                'quantity' => 1,
                'seatIds' => [$seatId],
            ],
        ];

        $reservationRef = $this->eventRef()
            ->collection('reservations')
            ->document($reservationId);

        $orderRef = $this->firestore
            ->collection('orders')
            ->document($orderId);

        $paymentRef = $this->firestore
            ->collection('paymentReferences')
            ->document(
                hash('sha256', $paymentReference)
            );

        $ticketIds = app(
            \App\Services\TicketIdGenerator::class
        )->generateForOrder($orderId, 1);

        $seatRef = $this->eventRef()
            ->collection('seats')
            ->document($seatId);

        $inventoryRef = $this->eventRef()
            ->collection('ticketTypes')
            ->document($typeId);

        try {
            $reservation = $this->commercialReservation(
                $customer,
                $items,
                $reservationKey
            );

            $this->assertSame(
                201,
                $reservation['code'],
                json_encode($reservation)
            );

            $order = app(
                \App\Services\SeatMapOrderService::class
            )->create(
                $this->firestore,
                $customer,
                $this->eventId,
                $orderKey,
                [
                    'reservationId' => $reservationId,
                    'items' => $items,
                ]
            );

            $this->assertSame(
                201,
                $order['code'],
                json_encode($order)
            );

            $issuance = new \App\Services\MultiTicketIssuanceService(
                $this->firestore,
                new \App\Services\MultiTicketIssuanceValidator(),
                app(\App\Services\TicketIdGenerator::class),
                app(\App\Services\TicketInventorySettlement::class),
                app(\App\Services\TicketQrToken::class),
                $this->createMock(
                    \App\Services\PurchaseNotificationService::class
                ),
                $this->createMock(
                    \App\Services\PurchaseEmailOutboxService::class
                )
            );

            $paid = $issuance->issueForVerifiedPayment(
                $orderId,
                $paymentReference
            );

            $this->assertSame(
                'paid',
                $paid['status']
            );

            $before = [
                'seat' => $seatRef->snapshot()->data(),
                'order' => $orderRef->snapshot()->data(),
                'reservation' => $reservationRef
                    ->snapshot()->data(),
                'payment' => $paymentRef->snapshot()->data(),
                'ticket' => $this->firestore
                    ->collection('tickets')
                    ->document($ticketIds[0])
                    ->snapshot()
                    ->data(),
            ];

            $this->assertSame(
                'sold',
                $before['seat']['status']
            );

            try {
                $this->executeCommercialPublication(
                    'cancelled'
                );

                $this->fail(
                    'Paid inventory must prevent cancellation.'
                );

            } catch (\DomainException $exception) {
                $this->assertSame(
                    409,
                    $exception->getCode()
                );
            }

            $this->assertCommercialPublicationState(true);

            $this->assertEquals(
                $before['seat'],
                $seatRef->snapshot()->data()
            );

            $this->assertEquals(
                $before['order'],
                $orderRef->snapshot()->data()
            );

            foreach (
                ['unpublished', 'published']
                as $status
            ) {
                $this->executeCommercialPublication(
                    $status
                );

                $this->assertCommercialPublicationState(
                    $status === 'published'
                );

                $after = [
                    'seat' => $seatRef->snapshot()->data(),
                    'order' => $orderRef->snapshot()->data(),
                    'reservation' => $reservationRef
                        ->snapshot()->data(),
                    'payment' => $paymentRef
                        ->snapshot()->data(),
                    'ticket' => $this->firestore
                        ->collection('tickets')
                        ->document($ticketIds[0])
                        ->snapshot()
                        ->data(),
                ];

                $this->assertEquals(
                    $before,
                    $after
                );

                $inventory = $inventoryRef
                    ->snapshot()->data();

                $this->assertSame(
                    1,
                    $inventory['numberedSold']
                );

                $this->assertSame(
                    0,
                    $inventory['numberedReserved']
                );
            }

        } finally {
            foreach ($ticketIds as $ticketId) {
                $this->firestore
                    ->collection('tickets')
                    ->document($ticketId)
                    ->delete();
            }

            $paymentRef->delete();
            $orderRef->delete();
            $reservationRef->delete();
        }
    }

    public function test_commercial_publication_rejects_modified_published_map(): void
    {
        $this->preparePublicationFixture();

        $this->executeCommercialPublication();

        $this->executeCommercialPublication(
            'unpublished'
        );

        $this->publicationMapRef()->update([
            [
                'path' => 'revision',
                'value' => 99,
            ],
        ]);

        $this->assertPublicationRejected();
    }

    private function commercialStatusRequest(
        string $status,
        ?string $uid = null,
        string $role = 'seller'
    ): \Illuminate\Http\JsonResponse {
        $request = \Illuminate\Http\Request::create(
            '/api/events/' . $this->eventId . '/status',
            'PATCH',
            ['status' => $status]
        );

        $request->attributes->set(
            'firebase_uid',
            $uid ?? $this->uid
        );

        $request->attributes->set(
            'firebase_role',
            $role
        );

        return (
            new \App\Http\Controllers\Api\EventStatusController()
        )->update(
            $request,
            $this->eventId,
            $this->firestore,
            app(\App\Services\AuditLogger::class)
        );
    }

    private function commercialStatusAudits(
        string $action
    ): array {
        $matches = [];

        foreach (
            $this->firestore
                ->collection('audit_logs')
                ->where(
                    'resourceId',
                    '=',
                    $this->eventId
                )
                ->documents() as $audit
        ) {
            $data = $audit->data();

            if (
                ($data['resourceType'] ?? null) === 'events' &&
                ($data['action'] ?? null) === $action
            ) {
                $matches[] = $audit;
            }
        }

        return $matches;
    }

    private function assertCommercialStatusAudit(
        string $action,
        string $actor,
        string $role
    ): void {
        $audits = $this->commercialStatusAudits(
            $action
        );

        $this->assertCount(1, $audits);

        $audit = $audits[0]->data();

        // BLUEPASS_VERIFY_COMMERCIAL_AUDIT_FIELDS

        $expectedFields = $action === 'published'
            ? [
                'status',
                'accessInventory',
                'ticketTypes',
                'seatMaps',
            ]
            : [
                'status',
                'accessInventory',
                'ticketTypes',
            ];

        $this->assertSame(
            $expectedFields,
            $audit['changedFields']
        );

        $this->assertSame(
            1,
            $audit['schemaVersion']
        );

        $this->assertSame(
            $actor,
            $audit['actorId']
        );

        $this->assertSame(
            $role,
            $audit['actorRole']
        );

        $this->assertSame(
            'success',
            $audit['result']
        );
    }

    public function test_commercial_status_controller_publishes_event(): void
    {
        config()->set(
            'seat_maps.publication_enabled',
            true
        );

        $this->preparePublicationFixture();

        $response = $this->commercialStatusRequest(
            'published'
        );

        $this->assertSame(
            200,
            $response->getStatusCode(),
            $response->getContent()
        );

        $this->assertCommercialPublicationState(true);

        $this->assertCommercialStatusAudit(
            'published',
            $this->uid,
            'seller'
        );

        $repeat = $this->commercialStatusRequest(
            'published'
        );

        $this->assertSame(
            409,
            $repeat->getStatusCode()
        );

        $this->assertCommercialStatusAudit(
            'published',
            $this->uid,
            'seller'
        );
    }

    public function test_commercial_status_controller_requires_feature_flag(): void
    {
        config()->set(
            'seat_maps.publication_enabled',
            false
        );

        $this->preparePublicationFixture();

        $before = $this->commercialPublicationSnapshot();

        $response = $this->commercialStatusRequest(
            'published'
        );

        $this->assertSame(
            409,
            $response->getStatusCode()
        );

        $this->assertEquals(
            $before,
            $this->commercialPublicationSnapshot()
        );

        $this->assertCount(
            0,
            $this->commercialStatusAudits('published')
        );
    }

    public function test_commercial_status_controller_rejects_incomplete_inventory(): void
    {
        config()->set(
            'seat_maps.publication_enabled',
            true
        );

        $this->preparePublicationFixture(
            'mixed',
            false
        );

        $before = $this->commercialPublicationSnapshot();

        $response = $this->commercialStatusRequest(
            'published'
        );

        $this->assertSame(
            409,
            $response->getStatusCode()
        );

        $this->assertEquals(
            $before,
            $this->commercialPublicationSnapshot()
        );

        $this->assertCount(
            0,
            $this->commercialStatusAudits('published')
        );
    }

    public function test_commercial_status_controller_rejects_foreign_seller(): void
    {
        config()->set(
            'seat_maps.publication_enabled',
            true
        );

        $this->preparePublicationFixture();

        $other = $this->uid . '-foreign-publication';

        $this->createUser($other);

        $before = $this->commercialPublicationSnapshot();

        $response = $this->commercialStatusRequest(
            'published',
            $other
        );

        $this->assertSame(
            403,
            $response->getStatusCode()
        );

        $this->assertEquals(
            $before,
            $this->commercialPublicationSnapshot()
        );
    }

    public function test_commercial_status_controller_rejects_customer(): void
    {
        config()->set(
            'seat_maps.publication_enabled',
            true
        );

        $this->preparePublicationFixture();

        $customer = $this->uid . '-customer-publication';

        $this->createUser($customer, 'customer');

        $response = $this->commercialStatusRequest(
            'published',
            $customer,
            'customer'
        );

        $this->assertSame(
            403,
            $response->getStatusCode()
        );

        $this->assertSame(
            'draft',
            $this->eventRef()->snapshot()->data()['status']
        );
    }

    public function test_commercial_status_controller_supports_admin(): void
    {
        config()->set(
            'seat_maps.publication_enabled',
            true
        );

        $this->preparePublicationFixture('zones');

        $admin = $this->uid . '-publication-admin';

        $this->createUser($admin, 'admin');

        $response = $this->commercialStatusRequest(
            'published',
            $admin,
            'admin'
        );

        $this->assertSame(
            200,
            $response->getStatusCode(),
            $response->getContent()
        );

        $this->assertCommercialPublicationState(true);

        $this->assertCommercialStatusAudit(
            'published',
            $admin,
            'admin'
        );
    }

    public function test_commercial_status_controller_suspends_with_flag_disabled(): void
    {
        config()->set(
            'seat_maps.publication_enabled',
            true
        );

        $this->preparePublicationFixture();

        $published = $this->commercialStatusRequest(
            'published'
        );

        $this->assertSame(
            200,
            $published->getStatusCode(),
            $published->getContent()
        );

        $before = $this->commercialPublicationSnapshot();

        config()->set(
            'seat_maps.publication_enabled',
            false
        );

        $response = $this->commercialStatusRequest(
            'unpublished'
        );

        $this->assertSame(
            200,
            $response->getStatusCode(),
            $response->getContent()
        );

        $this->assertCommercialPublicationState(false);

        $after = $this->commercialPublicationSnapshot();

        $this->assertEquals(
            $before['seats'],
            $after['seats']
        );

        $this->assertEquals(
            $before['publishedMap'],
            $after['publishedMap']
        );

        $this->assertCommercialStatusAudit(
            'unpublished',
            $this->uid,
            'seller'
        );

        $blocked = $this->commercialStatusRequest(
            'published'
        );

        $this->assertSame(
            409,
            $blocked->getStatusCode()
        );

        $this->assertCommercialPublicationState(false);
    }

    public function test_commercial_status_controller_republishes_event(): void
    {
        config()->set(
            'seat_maps.publication_enabled',
            true
        );

        $this->preparePublicationFixture();

        foreach (
            ['published', 'unpublished', 'published']
            as $status
        ) {
            $response = $this->commercialStatusRequest(
                $status
            );

            $this->assertSame(
                200,
                $response->getStatusCode(),
                $response->getContent()
            );

            $this->assertCommercialPublicationState(
                $status === 'published'
            );
        }

        $this->assertCount(
            2,
            $this->commercialStatusAudits('published')
        );

        $this->assertCount(
            1,
            $this->commercialStatusAudits('unpublished')
        );
    }

    public function test_commercial_status_controller_seller_cannot_cancel(): void
    {
        config()->set(
            'seat_maps.publication_enabled',
            true
        );

        $this->preparePublicationFixture();

        $published = $this->commercialStatusRequest(
            'published'
        );

        $this->assertSame(
            200,
            $published->getStatusCode()
        );

        $before = $this->commercialPublicationSnapshot();

        $response = $this->commercialStatusRequest(
            'cancelled'
        );

        $this->assertSame(
            403,
            $response->getStatusCode()
        );

        $this->assertEquals(
            $before,
            $this->commercialPublicationSnapshot()
        );
    }

    public function test_commercial_status_controller_admin_can_cancel(): void
    {
        config()->set(
            'seat_maps.publication_enabled',
            true
        );

        $this->preparePublicationFixture();

        $published = $this->commercialStatusRequest(
            'published'
        );

        $this->assertSame(
            200,
            $published->getStatusCode()
        );

        $admin = $this->uid . '-cancellation-admin';

        $this->createUser($admin, 'admin');

        $before = $this->commercialPublicationSnapshot();

        $response = $this->commercialStatusRequest(
            'cancelled',
            $admin,
            'admin'
        );

        $this->assertSame(
            200,
            $response->getStatusCode(),
            $response->getContent()
        );

        $after = $this->commercialPublicationSnapshot();

        $this->assertSame(
            'cancelled',
            $after['event']['status']
        );

        $this->assertFalse(
            $after['manifest']['salesEnabled']
        );

        $this->assertEquals(
            $before['seats'],
            $after['seats']
        );

        $this->assertEquals(
            $before['publishedMap'],
            $after['publishedMap']
        );

        foreach ($after['tickets'] as $ticket) {
            $this->assertSame(
                'inactive',
                $ticket['status']
            );
        }

        $this->assertCommercialStatusAudit(
            'cancelled',
            $admin,
            'admin'
        );

        $republish = $this->commercialStatusRequest(
            'published',
            $admin,
            'admin'
        );

        $this->assertSame(
            422,
            $republish->getStatusCode()
        );
    }

    private function enableCustomerSeatApi(): void
    {
        config()->set(
            'seat_maps.customer_api_enabled',
            true
        );
    }

    private function customerSeatApiPath(
        string $resource
    ): string {
        return '/api/events/' .
            $this->eventId .
            '/' .
            $resource;
    }

    public function test_commercial_customer_api_returns_published_map(): void
    {
        $this->enableCustomerSeatApi();

        $this->preparePublicationFixture(
            'mixed',
            true,
            true
        );

        $this->executeCommercialPublication();

        $response = $this->getJson(
            $this->customerSeatApiPath('access-map')
        );

        $response->assertOk()
            ->assertJsonPath('source', 'seat_map')
            ->assertJsonPath('mode', 'mixed')
            ->assertJsonPath('mapRevision', 1)
            ->assertJsonPath('capacity.total', 700)
            ->assertJsonCount(3, 'map.elements')
            ->assertJsonCount(2, 'ticketTypes')
            ->assertJsonMissingPath('sellerId')
            ->assertJsonMissingPath('documentJson');

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get('Cache-Control')
        );

        foreach (
            $response->json('map.elements') as $element
        ) {
            $this->assertIsString(
                $element['ticketTypeId']
            );
        }
    }

    public function test_commercial_customer_api_returns_inventory(): void
    {
        $this->enableCustomerSeatApi();

        $this->preparePublicationFixture(
            'mixed',
            true,
            true
        );

        $this->executeCommercialPublication();

        $response = $this->getJson(
            $this->customerSeatApiPath('access-inventory')
        );

        $response->assertOk()
            ->assertJsonPath('capacity.total', 700)
            ->assertJsonPath('capacity.general', 500)
            ->assertJsonPath('capacity.numbered', 200)
            ->assertJsonPath('currency', 'MXN')
            ->assertJsonPath('maxTickets', 10)
            ->assertJsonCount(2, 'ticketTypes');

        foreach (
            $response->json('ticketTypes') as $type
        ) {
            $this->assertTrue($type['canPurchase']);

            $this->assertSame(
                $type['capacity'],
                $type['available']
            );

            $this->assertArrayNotHasKey(
                'sellerId',
                $type
            );
        }
    }

    public function test_commercial_customer_api_returns_section_seats(): void
    {
        $this->enableCustomerSeatApi();

        $this->preparePublicationFixture(
            'mixed',
            true,
            true
        );

        $this->executeCommercialPublication();

        $response = $this->getJson(
            $this->customerSeatApiPath(
                'access-inventory/sections/vip-left/seats'
            )
        );

        $response->assertOk()
            ->assertJsonPath('rows', 10)
            ->assertJsonPath('columns', 10)
            ->assertJsonPath('capacity', 100)
            ->assertJsonPath('counts.available', 100)
            ->assertJsonPath('seats.0.label', 'A1')
            ->assertJsonPath('seats.0.canSelect', true)
            ->assertJsonCount(100, 'seats');

        foreach ($response->json('seats') as $seat) {
            foreach ([
                'reservationId',
                'orderId',
                'userId',
                'sellerId',
                'reservedUntil',
                'paymentReference',
            ] as $field) {
                $this->assertArrayNotHasKey(
                    $field,
                    $seat
                );
            }
        }
    }

    public function test_commercial_customer_api_hides_draft_event(): void
    {
        $this->enableCustomerSeatApi();

        $this->preparePublicationFixture();

        foreach ([
            'access-map',
            'access-inventory',
            'access-inventory/sections/vip-left/seats',
        ] as $resource) {
            $this->getJson(
                $this->customerSeatApiPath($resource)
            )->assertNotFound();
        }
    }

    public function test_commercial_customer_api_hides_unpublished_event(): void
    {
        $this->enableCustomerSeatApi();

        $this->preparePublicationFixture();

        $this->executeCommercialPublication();

        $this->executeCommercialPublication(
            'unpublished'
        );

        $this->getJson(
            $this->customerSeatApiPath('access-map')
        )->assertNotFound();

        $this->getJson(
            $this->customerSeatApiPath('access-inventory')
        )->assertNotFound();

        $this->getJson(
            $this->customerSeatApiPath(
                'access-inventory/sections/vip-left/seats'
            )
        )->assertNotFound();
    }

    public function test_commercial_customer_api_hides_private_event(): void
    {
        $this->enableCustomerSeatApi();

        $this->preparePublicationFixture();

        $this->executeCommercialPublication();

        $this->eventRef()->update([
            [
                'path' => 'isPrivate',
                'value' => true,
            ],
        ]);

        $this->getJson(
            $this->customerSeatApiPath('access-map')
        )->assertNotFound();

        $this->getJson(
            $this->customerSeatApiPath('access-inventory')
        )->assertNotFound();
    }

    public function test_commercial_customer_api_rejects_missing_section(): void
    {
        $this->enableCustomerSeatApi();

        $this->preparePublicationFixture();

        $this->executeCommercialPublication();

        foreach ([
            'missing-section',
            'general-zone',
        ] as $section) {
            $this->getJson(
                $this->customerSeatApiPath(
                    'access-inventory/sections/' .
                    $section .
                    '/seats'
                )
            )->assertNotFound();
        }
    }

    public function test_commercial_customer_api_reports_upcoming_sales(): void
    {
        $this->enableCustomerSeatApi();

        $this->preparePublicationFixture();

        $this->executeCommercialPublication();

        $response = $this->getJson(
            $this->customerSeatApiPath('access-inventory')
        );

        $response->assertOk();

        foreach (
            $response->json('ticketTypes') as $type
        ) {
            $this->assertSame(
                'upcoming',
                $type['saleStatus']
            );

            $this->assertFalse(
                $type['canPurchase']
            );
        }

        $this->getJson(
            $this->customerSeatApiPath(
                'access-inventory/sections/vip-left/seats'
            )
        )->assertOk()
            ->assertJsonPath('seats.0.canSelect', false);
    }

    public function test_commercial_customer_api_is_disabled_by_default(): void
    {
        config()->set(
            'seat_maps.customer_api_enabled',
            false
        );

        $this->preparePublicationFixture();

        $this->executeCommercialPublication();

        $this->getJson(
            $this->customerSeatApiPath('access-map')
        )->assertNotFound();

        $this->getJson(
            $this->customerSeatApiPath('access-inventory')
        )->assertNotFound();
    }

    public function test_commercial_customer_api_writes_require_authentication(): void
    {
        $this->enableCustomerSeatApi();

        $this->postJson(
            $this->customerSeatApiPath('seat-reservations'),
            []
        )->assertUnauthorized();

        $this->postJson(
            $this->customerSeatApiPath('seat-orders'),
            []
        )->assertUnauthorized();
    }

    public function test_commercial_customer_api_rejects_query_parameters(): void
    {
        $this->enableCustomerSeatApi();

        $this->getJson(
            $this->customerSeatApiPath(
                'access-map?includePrivate=true'
            )
        )->assertUnprocessable();
    }

    public function test_commercial_customer_api_rejects_nonempty_get_body(): void
    {
        $this->enableCustomerSeatApi();

        $this->json(
            'GET',
            $this->customerSeatApiPath('access-map'),
            [
                'includePrivate' => true,
            ]
        )->assertUnprocessable();
    }

    public function test_commercial_customer_api_accepts_get_without_body(): void
    {
        $this->enableCustomerSeatApi();

        $this->preparePublicationFixture(
            'zones',
            true,
            true
        );

        $this->executeCommercialPublication();

        $this->get(
            $this->customerSeatApiPath('access-inventory'),
            [
                'Accept' => 'application/json',
            ]
        )->assertOk()
            ->assertJsonPath('mode', 'zones')
            ->assertJsonPath('capacity.total', 500);
    }

    private function authenticateCommercialHttp(
        string $uid,
        ?string $verifiedEmail = null
    ): array {
        $profile = $this->firestore
            ->collection('users')
            ->document($uid)
            ->snapshot()
            ->data();

        $token = \Mockery::mock(
            \Lcobucci\JWT\UnencryptedToken::class
        );

        $token->shouldReceive('claims')
            ->andReturn(
                new \Lcobucci\JWT\Token\DataSet([
                    'sub' => $uid,
                    'auth_time' => time() - 60,
                ], '')
            );

        $firebaseUser =
            \Kreait\Firebase\Auth\UserRecord::fromResponseData([
                'localId' => $uid,
                'email' => $verifiedEmail
                    ?? $profile['email']
                    ?? 'commercial-test@example.com',
                'emailVerified' => true,
                'disabled' => false,
                'createdAt' => '2026-01-01T12:00:00Z',
            ]);

        $auth = \Mockery::mock(
            \Kreait\Firebase\Contract\Auth::class
        );

        $auth->shouldReceive('verifyIdToken')
            ->with('commercial-test-token', false)
            ->andReturn($token);

        $auth->shouldReceive('getUser')
            ->with($uid)
            ->andReturn($firebaseUser);

        $this->app->instance(
            \Kreait\Firebase\Contract\Auth::class,
            $auth
        );

        return [
            'Authorization' => 'Bearer commercial-test-token',
            'Accept' => 'application/json',
        ];
    }

    private function withCommercialHttpFixture(
        callable $callback,
        string $mode = 'mixed',
        bool $openSales = true,
        ?string $verifiedEmail = null
    ): void {
        $this->enableCustomerSeatApi();

        config()->set(
            'bluepass.service_fee_percent',
            '3'
        );

        $this->preparePublicationFixture(
            $mode,
            true,
            $openSales
        );

        $this->executeCommercialPublication();

        $customer = $this->uid . '-http-buyer';

        $other = $this->uid . '-http-other';

        $this->createUser($customer, 'customer');
        $this->createUser($other, 'customer');

        $keys = [
            'commercial-reservation-http',
            'commercial-reservation-second',
            'commercial-order-http',
            'commercial-order-second',
        ];

        try {
            $callback(
                $customer,
                $other,
                $this->authenticateCommercialHttp(
                    $customer,
                    $verifiedEmail
                )
            );

        } finally {
            foreach ([$customer, $other] as $uid) {
                foreach ($keys as $key) {
                    $reservationId = hash(
                        'sha256',
                        'seat-map:' . $uid . ':' . $key
                    );

                    $orderId = hash(
                        'sha256',
                        $uid . ':' . $key
                    );

                    $this->eventRef()
                        ->collection('reservations')
                        ->document($reservationId)
                        ->delete();

                    $this->firestore
                        ->collection('orders')
                        ->document($orderId)
                        ->delete();
                }
            }
        }
    }

    private function commercialHttpSelection(
        bool $mixed = true
    ): array {
        $items = [
            [
                'ticketTypeId' =>
                    'map_' . hash('sha256', 'vip'),

                'quantity' => 1,

                'seatIds' => [
                    'seat_' . hash(
                        'sha256',
                        'vip-left:A:1'
                    ),
                ],
            ],
        ];

        if ($mixed) {
            $items[] = [
                'ticketTypeId' =>
                    'map_' . hash('sha256', 'general'),

                'quantity' => 2,
                'seatIds' => [],
            ];
        }

        return $items;
    }

    private function commercialHttpReserve(
        array $headers,
        array $items,
        string $key = 'commercial-reservation-http',
        int $revision = 1
    ): \Illuminate\Testing\TestResponse {
        return $this->postJson(
            $this->customerSeatApiPath(
                'seat-reservations'
            ),
            [
                'mapRevision' => $revision,
                'items' => $items,
            ],
            array_merge($headers, [
                'Idempotency-Key' => $key,
            ])
        );
    }

    private function commercialHttpOrder(
        array $headers,
        string $reservationId,
        array $items,
        string $key = 'commercial-order-http'
    ): \Illuminate\Testing\TestResponse {
        return $this->postJson(
            $this->customerSeatApiPath(
                'seat-orders'
            ),
            [
                'reservationId' => $reservationId,
                'items' => $items,
            ],
            array_merge($headers, [
                'Idempotency-Key' => $key,
            ])
        );
    }

    private function commercialHttpSeatRef()
    {
        return $this->eventRef()
            ->collection('seats')
            ->document(
                'seat_' . hash(
                    'sha256',
                    'vip-left:A:1'
                )
            );
    }

    private function commercialHttpType(
        string $category
    ): array {
        return $this->eventRef()
            ->collection('ticketTypes')
            ->document(
                'map_' . hash(
                    'sha256',
                    $category
                )
            )
            ->snapshot()
            ->data();
    }

    public function test_commercial_checkout_http_mixed_purchase(): void
    {
        $this->withCommercialHttpFixture(
            function (
                string $customer,
                string $other,
                array $headers
            ): void {
                $items = $this->commercialHttpSelection();

                $reservation = $this->commercialHttpReserve(
                    $headers,
                    $items
                );

                $reservation->assertCreated()
                    ->assertJsonPath('idempotent', false)
                    ->assertJsonPath(
                        'reservation.source',
                        'seat_map'
                    )
                    ->assertJsonPath(
                        'reservation.quantity',
                        3
                    )
                    ->assertJsonPath(
                        'reservation.generalQuantity',
                        2
                    )
                    ->assertJsonPath(
                        'reservation.numberedQuantity',
                        1
                    )
                    ->assertJsonPath(
                        'reservation.status',
                        'active'
                    );

                $reservationId = $reservation->json(
                    'reservation.id'
                );

                $this->assertSame(
                    'reserved',
                    $this->commercialHttpSeatRef()
                        ->snapshot()->data()['status']
                );

                $this->assertSame(
                    1,
                    $this->commercialHttpType(
                        'vip'
                    )['numberedReserved']
                );

                $this->assertSame(
                    2,
                    $this->commercialHttpType(
                        'general'
                    )['generalReserved']
                );

                $order = $this->commercialHttpOrder(
                    $headers,
                    $reservationId,
                    $items
                );

                $order->assertCreated()
                    ->assertJsonPath('idempotent', false)
                    ->assertJsonPath(
                        'order.source',
                        'seat_map'
                    )
                    ->assertJsonPath(
                        'order.quantity',
                        3
                    )
                    ->assertJsonPath(
                        'order.numberedQuantity',
                        1
                    )
                    ->assertJsonPath(
                        'order.generalQuantity',
                        2
                    )
                    ->assertJsonPath(
                        'order.status',
                        'pending'
                    )
                    ->assertJsonPath(
                        'order.currency',
                        'MXN'
                    )
                    ->assertJsonPath(
                        'order.reservationId',
                        $reservationId
                    );

                $subtotal = 0;

                foreach (
                    $reservation->json('reservation.items')
                    as $item
                ) {
                    $subtotal +=
                        $item['unitPrice'] *
                        $item['quantity'];
                }

                $this->assertSame(
                    $subtotal,
                    $order->json('order.subtotal')
                );

                $this->assertGreaterThanOrEqual(
                    $subtotal,
                    $order->json('order.total')
                );

                $this->assertSame(
                    1,
                    $this->commercialHttpType(
                        'vip'
                    )['numberedReserved']
                );

                $this->assertSame(
                    2,
                    $this->commercialHttpType(
                        'general'
                    )['generalReserved']
                );
            }
        );
    }

    public function test_commercial_checkout_http_reservation_is_idempotent(): void
    {
        $this->withCommercialHttpFixture(
            function ($customer, $other, $headers): void {
                $items = $this->commercialHttpSelection();

                $first = $this->commercialHttpReserve(
                    $headers,
                    $items
                )->assertCreated();

                $second = $this->commercialHttpReserve(
                    $headers,
                    array_reverse($items)
                )->assertOk()
                    ->assertJsonPath(
                        'idempotent',
                        true
                    );

                $this->assertSame(
                    $first->json('reservation.id'),
                    $second->json('reservation.id')
                );

                $this->assertSame(
                    1,
                    $this->commercialHttpType(
                        'vip'
                    )['numberedReserved']
                );

                $this->assertSame(
                    2,
                    $this->commercialHttpType(
                        'general'
                    )['generalReserved']
                );
            }
        );
    }

    public function test_commercial_checkout_http_order_is_idempotent(): void
    {
        $this->withCommercialHttpFixture(
            function ($customer, $other, $headers): void {
                $items = $this->commercialHttpSelection();

                $reservation = $this->commercialHttpReserve(
                    $headers,
                    $items
                )->assertCreated();

                $id = $reservation->json(
                    'reservation.id'
                );

                $first = $this->commercialHttpOrder(
                    $headers,
                    $id,
                    $items
                )->assertCreated();

                $second = $this->commercialHttpOrder(
                    $headers,
                    $id,
                    array_reverse($items)
                )->assertOk()
                    ->assertJsonPath(
                        'idempotent',
                        true
                    );

                $this->assertSame(
                    $first->json('order.id'),
                    $second->json('order.id')
                );

                $this->commercialHttpOrder(
                    $headers,
                    $id,
                    $items,
                    'commercial-order-second'
                )->assertConflict();
            }
        );
    }

    public function test_commercial_checkout_http_prevents_double_reservation(): void
    {
        $this->withCommercialHttpFixture(
            function ($customer, $other, $headers): void {
                $items = $this->commercialHttpSelection(
                    false
                );

                $this->commercialHttpReserve(
                    $headers,
                    $items
                )->assertCreated();

                $otherHeaders =
                    $this->authenticateCommercialHttp(
                        $other
                    );

                $this->commercialHttpReserve(
                    $otherHeaders,
                    $items,
                    'commercial-reservation-second'
                )->assertConflict();

                $this->assertSame(
                    1,
                    $this->commercialHttpType(
                        'vip'
                    )['numberedReserved']
                );
            }
        );
    }

    public function test_commercial_checkout_http_rejects_foreign_reservation(): void
    {
        $this->withCommercialHttpFixture(
            function ($customer, $other, $headers): void {
                $items = $this->commercialHttpSelection(
                    false
                );

                $reservation = $this->commercialHttpReserve(
                    $headers,
                    $items
                )->assertCreated();

                $id = $reservation->json(
                    'reservation.id'
                );

                $otherHeaders =
                    $this->authenticateCommercialHttp(
                        $other
                    );

                $this->commercialHttpOrder(
                    $otherHeaders,
                    $id,
                    $items
                )->assertForbidden();

                $this->deleteJson(
                    $this->customerSeatApiPath(
                        'reservations/' . $id
                    ),
                    [],
                    $otherHeaders
                )->assertNotFound();

                $this->assertSame(
                    'reserved',
                    $this->commercialHttpSeatRef()
                        ->snapshot()->data()['status']
                );
            }
        );
    }

    public function test_commercial_checkout_http_rejects_price_manipulation(): void
    {
        $this->withCommercialHttpFixture(
            function ($customer, $other, $headers): void {
                $items = $this->commercialHttpSelection(
                    false
                );

                $items[0]['unitPrice'] = 1;

                $this->commercialHttpReserve(
                    $headers,
                    $items
                )->assertUnprocessable();

                $this->assertSame(
                    'available',
                    $this->commercialHttpSeatRef()
                        ->snapshot()->data()['status']
                );

                $items = $this->commercialHttpSelection(
                    false
                );

                $reservation = $this->commercialHttpReserve(
                    $headers,
                    $items
                )->assertCreated();

                $items[0]['unitPrice'] = 1;

                $this->commercialHttpOrder(
                    $headers,
                    $reservation->json('reservation.id'),
                    $items
                )->assertUnprocessable();
            }
        );
    }

    public function test_commercial_checkout_http_rejects_changed_selection(): void
    {
        $this->withCommercialHttpFixture(
            function ($customer, $other, $headers): void {
                $items = $this->commercialHttpSelection(
                    false
                );

                $reservation = $this->commercialHttpReserve(
                    $headers,
                    $items
                )->assertCreated();

                $items[0]['seatIds'] = [
                    'seat_' . hash(
                        'sha256',
                        'vip-left:A:2'
                    ),
                ];

                $this->commercialHttpOrder(
                    $headers,
                    $reservation->json('reservation.id'),
                    $items
                )->assertConflict();

                $this->commercialHttpReserve(
                    $headers,
                    $items
                )->assertConflict();
            }
        );
    }

    public function test_commercial_checkout_http_rejects_stale_revision(): void
    {
        $this->withCommercialHttpFixture(
            function ($customer, $other, $headers): void {
                $this->commercialHttpReserve(
                    $headers,
                    $this->commercialHttpSelection(),
                    'commercial-reservation-http',
                    99
                )->assertConflict();

                $this->assertSame(
                    'available',
                    $this->commercialHttpSeatRef()
                        ->snapshot()->data()['status']
                );
            }
        );
    }

    public function test_commercial_checkout_http_requires_idempotency_key(): void
    {
        $this->withCommercialHttpFixture(
            function ($customer, $other, $headers): void {
                $this->postJson(
                    $this->customerSeatApiPath(
                        'seat-reservations'
                    ),
                    [
                        'mapRevision' => 1,
                        'items' =>
                            $this->commercialHttpSelection(),
                    ],
                    $headers
                )->assertUnprocessable();

                $this->commercialHttpReserve(
                    $headers,
                    $this->commercialHttpSelection(),
                    'short'
                )->assertUnprocessable();
            }
        );
    }

    public function test_commercial_checkout_http_rejects_seller(): void
    {
        $this->withCommercialHttpFixture(
            function ($customer, $other, $headers): void {
                $sellerHeaders =
                    $this->authenticateCommercialHttp(
                        $this->uid
                    );

                $this->commercialHttpReserve(
                    $sellerHeaders,
                    $this->commercialHttpSelection()
                )->assertForbidden();

                $this->commercialHttpOrder(
                    $sellerHeaders,
                    str_repeat('a', 64),
                    $this->commercialHttpSelection()
                )->assertForbidden();
            }
        );
    }

    public function test_commercial_checkout_http_rejects_disabled_api(): void
    {
        $this->withCommercialHttpFixture(
            function ($customer, $other, $headers): void {
                config()->set(
                    'seat_maps.customer_api_enabled',
                    false
                );

                $this->commercialHttpReserve(
                    $headers,
                    $this->commercialHttpSelection()
                )->assertNotFound();

                $this->assertSame(
                    'available',
                    $this->commercialHttpSeatRef()
                        ->snapshot()->data()['status']
                );
            }
        );
    }

    public function test_commercial_checkout_http_rejects_upcoming_sale(): void
    {
        $this->withCommercialHttpFixture(
            function ($customer, $other, $headers): void {
                $this->commercialHttpReserve(
                    $headers,
                    $this->commercialHttpSelection()
                )->assertConflict();
            },
            'mixed',
            false
        );
    }

    public function test_commercial_checkout_http_releases_pending_order(): void
    {
        $this->withCommercialHttpFixture(
            function ($customer, $other, $headers): void {
                $items = $this->commercialHttpSelection();

                $reservation = $this->commercialHttpReserve(
                    $headers,
                    $items
                )->assertCreated();

                $id = $reservation->json(
                    'reservation.id'
                );

                $order = $this->commercialHttpOrder(
                    $headers,
                    $id,
                    $items
                )->assertCreated();

                $this->getJson(
                    $this->customerSeatApiPath(
                        'access-inventory/sections/vip-left/seats'
                    )
                )->assertOk()
                    ->assertJsonPath(
                        'counts.available',
                        99
                    )
                    ->assertJsonPath(
                        'counts.reserved',
                        1
                    )
                    ->assertJsonPath(
                        'seats.0.canSelect',
                        false
                    )
                    ->assertJsonMissingPath(
                        'seats.0.reservationId'
                    );

                $releasePath = $this->customerSeatApiPath(
                    'reservations/' . $id
                );

                $this->deleteJson(
                    $releasePath,
                    [],
                    $headers
                )->assertOk()
                    ->assertJsonPath(
                        'released',
                        true
                    )
                    ->assertJsonPath(
                        'status',
                        'cancelled'
                    );

                $this->assertSame(
                    'available',
                    $this->commercialHttpSeatRef()
                        ->snapshot()->data()['status']
                );

                $this->assertSame(
                    0,
                    $this->commercialHttpType(
                        'vip'
                    )['numberedReserved']
                );

                $this->assertSame(
                    0,
                    $this->commercialHttpType(
                        'general'
                    )['generalReserved']
                );

                $orderData = $this->firestore
                    ->collection('orders')
                    ->document(
                        $order->json('order.id')
                    )
                    ->snapshot()
                    ->data();

                $this->assertSame(
                    'cancelled',
                    $orderData['status']
                );

                $this->deleteJson(
                    $releasePath,
                    [],
                    $headers
                )->assertOk()
                    ->assertJsonPath(
                        'released',
                        false
                    );

                $this->getJson(
                    $this->customerSeatApiPath(
                        'access-inventory/sections/vip-left/seats'
                    )
                )->assertOk()
                    ->assertJsonPath(
                        'counts.available',
                        100
                    )
                    ->assertJsonPath(
                        'counts.reserved',
                        0
                    )
                    ->assertJsonPath(
                        'seats.0.canSelect',
                        true
                    );

                $this->commercialHttpReserve(
                    $headers,
                    $items,
                    'commercial-reservation-second'
                )->assertCreated();
            }
        );
    }

    public function test_commercial_checkout_http_requires_release_before_suspension(): void
    {
        $this->withCommercialHttpFixture(
            function ($customer, $other, $headers): void {
                $items = $this->commercialHttpSelection(
                    false
                );

                $reservation = $this->commercialHttpReserve(
                    $headers,
                    $items
                )->assertCreated();

                $id = $reservation->json(
                    'reservation.id'
                );

                try {
                    $this->executeCommercialPublication(
                        'unpublished'
                    );

                    $this->fail(
                        'Active reservations must prevent suspension.'
                    );

                } catch (\DomainException $exception) {
                    $this->assertSame(
                        409,
                        $exception->getCode()
                    );
                }

                $this->assertCommercialPublicationState(true);

                $this->deleteJson(
                    $this->customerSeatApiPath(
                        'reservations/' . $id
                    ),
                    [],
                    $headers
                )->assertOk()
                    ->assertJsonPath(
                        'released',
                        true
                    );

                $this->assertSame(
                    'available',
                    $this->commercialHttpSeatRef()
                        ->snapshot()->data()['status']
                );

                $this->assertSame(
                    0,
                    $this->commercialHttpType(
                        'vip'
                    )['numberedReserved']
                );

                $this->executeCommercialPublication(
                    'unpublished'
                );

                $this->assertCommercialPublicationState(false);

                $this->commercialHttpReserve(
                    $headers,
                    $items,
                    'commercial-reservation-second'
                )->assertNotFound();
            }
        );
    }

    public function test_commercial_checkout_http_supports_general_zones(): void
    {
        $this->withCommercialHttpFixture(
            function ($customer, $other, $headers): void {
                $items = [
                    [
                        'ticketTypeId' =>
                            'map_' . hash(
                                'sha256',
                                'general'
                            ),
                        'quantity' => 3,
                        'seatIds' => [],
                    ],
                ];

                $reservation = $this->commercialHttpReserve(
                    $headers,
                    $items
                )->assertCreated()
                    ->assertJsonPath(
                        'reservation.generalQuantity',
                        3
                    )
                    ->assertJsonPath(
                        'reservation.numberedQuantity',
                        0
                    );

                $this->commercialHttpOrder(
                    $headers,
                    $reservation->json('reservation.id'),
                    $items
                )->assertCreated()
                    ->assertJsonPath(
                        'order.generalQuantity',
                        3
                    )
                    ->assertJsonPath(
                        'order.numberedQuantity',
                        0
                    );

                $this->assertSame(
                    3,
                    $this->commercialHttpType(
                        'general'
                    )['generalReserved']
                );
            },
            'zones'
        );
    }

    public function test_commercial_checkout_http_rejects_more_than_ten_tickets(): void
    {
        $this->withCommercialHttpFixture(
            function ($customer, $other, $headers): void {
                $items = $this->commercialHttpSelection();

                $items[1]['quantity'] = 10;

                $this->commercialHttpReserve(
                    $headers,
                    $items
                )->assertUnprocessable();

                $this->assertSame(
                    0,
                    $this->commercialHttpType(
                        'vip'
                    )['reserved']
                );

                $this->assertSame(
                    0,
                    $this->commercialHttpType(
                        'general'
                    )['reserved']
                );
            }
        );
    }

    protected function tearDown(): void
    {
        try {
            if (
                isset($this->firestore, $this->eventId) &&
                getenv('FIRESTORE_EMULATOR_HOST')
                    === '127.0.0.1:8080' &&
                $this->firestore
                    ->collection('events')
                    ->document('environment-check')
                    ->name()
                    === 'projects/demo-bluepass-hu04/databases/(default)/documents/events/environment-check'
            ) {
                $references = [];

                foreach (
                    [
                        'ticketTypes',
                        'accessInventory',
                        'seats',
                        'seatGeneration',
                        'accessConfigurations',
                        'setup',
                        'seatMaps',
                    ] as $collection
                ) {
                    foreach (
                        $this->eventRef()
                            ->collection($collection)
                            ->documents() as $document
                    ) {
                        $references[] = $document->reference();
                    }
                }

                foreach (
                    $this->firestore
                        ->collection('audit_logs')
                        ->where(
                            'eventId',
                            '=',
                            $this->eventId
                        )
                        ->documents() as $audit
                ) {
                    $audit->reference()->delete();
                }

                foreach (
                    array_chunk($references, 10) as $batch
                ) {
                    $this->firestore->runTransaction(
                        function (
                            \Google\Cloud\Firestore\Transaction $transaction
                        ) use ($batch): void {
                            foreach ($batch as $reference) {
                                $transaction->delete($reference);
                            }
                        }
                    );
                }

                foreach (
                    ['published', 'unpublished', 'cancelled']
                    as $action
                ) {
                    foreach (
                        $this->commercialStatusAudits($action)
                        as $audit
                    ) {
                        $audit->reference()->delete();
                    }
                }

                $this->eventRef()->delete();

                foreach ($this->users as $uid) {
                    $this->firestore
                        ->collection('users')
                        ->document($uid)
                        ->delete();
                }
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_commercial_checkout_http_stores_verified_buyer_email(): void
    {
        $this->withCommercialHttpFixture(
            function (
                string $customer,
                string $other,
                array $headers
            ): void {
                $profile = $this->firestore
                    ->collection('users')
                    ->document($customer)
                    ->snapshot()
                    ->data();

                $this->assertNotSame(
                    'identidad-croquis@example.com',
                    $profile['email'] ?? null
                );

                $items = $this->commercialHttpSelection();

                $reservation = $this->commercialHttpReserve(
                    $headers,
                    $items
                )->assertCreated();

                $order = $this->commercialHttpOrder(
                    $headers,
                    $reservation->json('reservation.id'),
                    $items
                )->assertCreated();

                $orderId = $order->json('order.id');

                $snapshot = $this->firestore
                    ->collection('orders')
                    ->document($orderId)
                    ->snapshot();

                $this->assertTrue($snapshot->exists());

                $buyer = $snapshot->data()['buyer'];

                $this->assertSame(
                    $customer,
                    $buyer['id']
                );

                $this->assertSame(
                    'identidad-croquis@example.com',
                    $buyer['email']
                );
            },
            verifiedEmail: 'identidad-croquis@example.com'
        );
    }



    public function test_commercial_recovery_read_only(): void
    {
        $this->withCommercialCheckoutFixture(
            function (array $fixture): void {
                $created = $this->createCommercialCheckoutReservation(
                    $fixture
                );

                $this->assertSame(
                    201,
                    $created['code'],
                    json_encode($created)
                );

                $before = $fixture['reservationRef']
                    ->snapshot()->data();

                $seatRef = $this->eventRef()
                    ->collection('seats')
                    ->document($fixture['seatId']);

                $ticketRef = $this->eventRef()
                    ->collection('ticketTypes')
                    ->document($fixture['numberedTypeId']);

                $seatBefore = $seatRef->snapshot()->data();
                $ticketBefore = $ticketRef->snapshot()->data();

                $controller = app(
                    \App\Http\Controllers\Api\CustomerSeatReservationController::class
                );

                $request = \Illuminate\Http\Request::create(
                    '/api/seat-reservations',
                    'GET'
                );

                $request->attributes->set(
                    'firebase_uid',
                    $fixture['customer']
                );

                $request->attributes->set(
                    'firebase_role',
                    'customer'
                );

                $response = $controller->show(
                    $request,
                    $this->eventId,
                    $fixture['reservationId'],
                    $this->firestore
                );

                $this->assertSame(
                    200,
                    $response->getStatusCode(),
                    $response->getContent()
                );

                $body = $response->getData(true);
                $reservation = $body['reservation'];

                $this->assertSame(
                    $fixture['reservationId'],
                    $reservation['id']
                );

                $this->assertSame(
                    'active',
                    $reservation['status']
                );

                $this->assertTrue($reservation['canContinue']);

                $this->assertSame(
                    $fixture['seatId'],
                    $reservation['items'][0]['seatIds'][0]
                );

                $this->assertSame(
                    $before['items'][0]['unitPrice'],
                    $reservation['subtotal']
                );

                $request->headers->set(
                    'Idempotency-Key',
                    $fixture['reservationKey']
                );

                $recovered = $controller->byIdempotencyKey(
                    $request,
                    $this->eventId,
                    $this->firestore
                );

                $this->assertSame(
                    200,
                    $recovered->getStatusCode(),
                    $recovered->getContent()
                );

                $this->assertSame(
                    $reservation,
                    $recovered->getData(true)['reservation']
                );

                $list = $controller->index(
                    $request,
                    $this->firestore
                );

                $this->assertSame(
                    200,
                    $list->getStatusCode(),
                    $list->getContent()
                );

                $this->assertContains(
                    $fixture['reservationId'],
                    array_column(
                        $list->getData(true)['reservations'],
                        'id'
                    )
                );

                $this->assertEquals(
                    $before,
                    $fixture['reservationRef']->snapshot()->data()
                );

                $this->assertEquals(
                    $seatBefore,
                    $seatRef->snapshot()->data()
                );

                $this->assertEquals(
                    $ticketBefore,
                    $ticketRef->snapshot()->data()
                );

                $request->headers->remove('Idempotency-Key');

                $invalidKey = $controller->byIdempotencyKey(
                    $request,
                    $this->eventId,
                    $this->firestore
                );

                $this->assertSame(
                    422,
                    $invalidKey->getStatusCode()
                );

                $request->headers->set(
                    'Idempotency-Key',
                    'nonexistent-reservation-key'
                );

                $missing = $controller->byIdempotencyKey(
                    $request,
                    $this->eventId,
                    $this->firestore
                );

                $this->assertSame(
                    404,
                    $missing->getStatusCode()
                );

                $request->attributes->set(
                    'firebase_role',
                    'seller'
                );

                $forbidden = $controller->show(
                    $request,
                    $this->eventId,
                    $fixture['reservationId'],
                    $this->firestore
                );

                $this->assertSame(
                    403,
                    $forbidden->getStatusCode()
                );

                $request->attributes->remove('firebase_uid');

                $unauthenticated = $controller->index(
                    $request,
                    $this->firestore
                );

                $this->assertSame(
                    401,
                    $unauthenticated->getStatusCode()
                );
            }
        );
    }

    public function test_commercial_recovery_expired_reservation(): void
    {
        $this->withCommercialCheckoutFixture(
            function (array $fixture): void {
                $created = $this->createCommercialCheckoutReservation(
                    $fixture
                );

                $this->assertSame(
                    201,
                    $created['code'],
                    json_encode($created)
                );

                $fixture['reservationRef']->update([
                    [
                        'path' => 'expiresAt',
                        'value' => new \Google\Cloud\Core\Timestamp(
                            new \DateTimeImmutable('-1 minute')
                        ),
                    ],
                ]);

                $before = $fixture['reservationRef']
                    ->snapshot()->data();

                $request = \Illuminate\Http\Request::create(
                    '/api/seat-reservations',
                    'GET'
                );

                $request->attributes->set(
                    'firebase_uid',
                    $fixture['customer']
                );

                $request->attributes->set(
                    'firebase_role',
                    'customer'
                );

                $controller = app(
                    \App\Http\Controllers\Api\CustomerSeatReservationController::class
                );

                $response = $controller->show(
                    $request,
                    $this->eventId,
                    $fixture['reservationId'],
                    $this->firestore
                );

                $this->assertSame(
                    200,
                    $response->getStatusCode(),
                    $response->getContent()
                );

                $reservation = $response
                    ->getData(true)['reservation'];

                $this->assertSame(
                    'expired',
                    $reservation['status']
                );

                $this->assertSame(
                    'active',
                    $reservation['storedStatus']
                );

                $this->assertFalse(
                    $reservation['canContinue']
                );

                $this->assertEquals(
                    $before,
                    $fixture['reservationRef']->snapshot()->data()
                );
            }
        );
    }



    public function test_commercial_recovery_ownership_and_pagination(): void
    {
        $this->withCommercialCheckoutFixture(
            function (array $fixture): void {
                $created = $this->createCommercialCheckoutReservation(
                    $fixture
                );

                $this->assertSame(201, $created['code']);

                $controller = app(
                    \App\Http\Controllers\Api\CustomerSeatReservationController::class
                );

                $otherUid = $fixture['customer'] . '-other';

                $this->createUser($otherUid, 'customer');

                $request = \Illuminate\Http\Request::create(
                    '/api/seat-reservations',
                    'GET'
                );

                $request->attributes->set('firebase_uid', $otherUid);
                $request->attributes->set('firebase_role', 'customer');

                $request->headers->set(
                    'Idempotency-Key',
                    $fixture['reservationKey']
                );

                $foreign = $controller->show(
                    $request,
                    $this->eventId,
                    $fixture['reservationId'],
                    $this->firestore
                );

                $this->assertSame(404, $foreign->getStatusCode());

                $foreignKey = $controller->byIdempotencyKey(
                    $request,
                    $this->eventId,
                    $this->firestore
                );

                $this->assertSame(404, $foreignKey->getStatusCode());

                $foreignList = $controller->index(
                    $request,
                    $this->firestore
                );

                $this->assertSame(200, $foreignList->getStatusCode());

                $this->assertSame(
                    [],
                    $foreignList->getData(true)['reservations']
                );

                $request->query->set(
                    'cursor',
                    $this->eventId . ':' . $fixture['reservationId']
                );

                $foreignCursor = $controller->index(
                    $request,
                    $this->firestore
                );

                $this->assertSame(
                    422,
                    $foreignCursor->getStatusCode()
                );

                $request->query->remove('cursor');

                $request->attributes->set(
                    'firebase_uid',
                    $fixture['customer']
                );

                $original = $fixture['reservationRef']
                    ->snapshot()->data();

                $extraId = hash(
                    'sha256',
                    'seat-map:' . $fixture['customer'] . ':recovery-extra'
                );

                $extraRef = $this->eventRef()
                    ->collection('reservations')
                    ->document($extraId);

                try {
                    $extra = $original;

                    $extra['createdAt'] =
                        new \Google\Cloud\Core\Timestamp(
                            new \DateTimeImmutable('-1 day')
                        );

                    $extra['status'] = 'cancelled';

                    $extraRef->set($extra);

                    $request->query->set('limit', '1');

                    $first = $controller->index(
                        $request,
                        $this->firestore
                    );

                    $this->assertSame(
                        200,
                        $first->getStatusCode(),
                        $first->getContent()
                    );

                    $page = $first->getData(true);

                    $this->assertCount(1, $page['reservations']);
                    $this->assertTrue($page['pagination']['hasMore']);

                    $this->assertSame(
                        $fixture['reservationId'],
                        $page['reservations'][0]['id']
                    );

                    $request->query->set(
                        'cursor',
                        $page['pagination']['nextCursor']
                    );

                    $second = $controller->index(
                        $request,
                        $this->firestore
                    );

                    $this->assertSame(
                        200,
                        $second->getStatusCode(),
                        $second->getContent()
                    );

                    $pageTwo = $second->getData(true);

                    $this->assertCount(1, $pageTwo['reservations']);

                    $this->assertSame(
                        $extraId,
                        $pageTwo['reservations'][0]['id']
                    );

                    $this->assertFalse(
                        $pageTwo['pagination']['hasMore']
                    );

                    $this->assertNull(
                        $pageTwo['pagination']['nextCursor']
                    );

                    $request->query->remove('cursor');
                    $request->query->remove('limit');

                    foreach (['cancelled', 'confirmed'] as $status) {
                        $extraRef->update([
                            [
                                'path' => 'status',
                                'value' => $status,
                            ],
                        ]);

                        $detail = $controller->show(
                            $request,
                            $this->eventId,
                            $extraId,
                            $this->firestore
                        );

                        $this->assertSame(
                            200,
                            $detail->getStatusCode(),
                            $detail->getContent()
                        );

                        $data = $detail->getData(true)['reservation'];

                        $this->assertSame($status, $data['status']);
                        $this->assertFalse($data['canContinue']);
                    }

                    $request->query->set('limit', '51');

                    $invalidLimit = $controller->index(
                        $request,
                        $this->firestore
                    );

                    $this->assertSame(
                        422,
                        $invalidLimit->getStatusCode()
                    );

                    $this->assertEquals(
                        $original,
                        $fixture['reservationRef']->snapshot()->data()
                    );

                } finally {
                    $extraRef->delete();
                }
            }
        );
    }



    public function test_commercial_recovery_http(): void
    {
        $this->withCommercialHttpFixture(
            function (
                string $customer,
                string $other,
                array $headers
            ): void {
                $items = $this->commercialHttpSelection();

                $created = $this->commercialHttpReserve(
                    $headers,
                    $items
                );

                $created->assertCreated();

                $id = $created->json('reservation.id');

                $base = $this->customerSeatApiPath(
                    'seat-reservations'
                );

                $ref = $this->eventRef()
                    ->collection('reservations')
                    ->document($id);

                $original = $ref->snapshot()->data();

                $key = 'commercial-reservation-http';

                $this->get($base . '/' . $id, $headers)
                    ->assertOk()
                    ->assertJsonPath('reservation.id', $id)
                    ->assertJsonPath('reservation.status', 'active')
                    ->assertJsonPath('reservation.quantity', 3)
                    ->assertJsonPath('reservation.generalQuantity', 2)
                    ->assertJsonPath('reservation.numberedQuantity', 1)
                    ->assertJsonPath('reservation.canContinue', true);

                $this->get(
                    $base . '/by-idempotency-key',
                    array_merge($headers, [
                        'Idempotency-Key' => $key,
                    ])
                )->assertOk()
                    ->assertJsonPath('reservation.id', $id);

                $this->get('/api/seat-reservations', $headers)
                    ->assertOk()
                    ->assertJsonFragment(['id' => $id]);

                $extraKey = 'commercial-reservation-second';

                $extraId = hash(
                    'sha256',
                    'seat-map:' . $customer . ':' . $extraKey
                );

                $extraRef = $this->eventRef()
                    ->collection('reservations')
                    ->document($extraId);

                try {
                    $extra = $original;
                    $extra['channel'] = 'presencial';

                    $extra['createdAt'] =
                        new \Google\Cloud\Core\Timestamp(
                            new \DateTimeImmutable('+1 minute')
                        );

                    $extraRef->set($extra);

                    $extraBefore = $extraRef->snapshot()->data();

                    $this->get(
                        $base . '/' . $extraId,
                        $headers
                    )->assertNotFound();

                    $this->get(
                        $base . '/by-idempotency-key',
                        array_merge($headers, [
                            'Idempotency-Key' => $extraKey,
                        ])
                    )->assertNotFound();

                    $page = $this->get(
                        '/api/seat-reservations?limit=1',
                        $headers
                    )->assertOk()
                        ->assertJsonCount(0, 'reservations')
                        ->assertJsonPath(
                            'pagination.hasMore',
                            true
                        );

                    $cursor = $page->json(
                        'pagination.nextCursor'
                    );

                    $this->assertNotEmpty($cursor);

                    $this->get(
                        '/api/seat-reservations?limit=1&cursor=' .
                            rawurlencode($cursor),
                        $headers
                    )->assertOk()
                        ->assertJsonPath(
                            'reservations.0.id',
                            $id
                        )
                        ->assertJsonPath(
                            'pagination.hasMore',
                            false
                        );

                    $this->assertEquals(
                        $extraBefore,
                        $extraRef->snapshot()->data()
                    );

                    $this->assertEquals(
                        $original,
                        $ref->snapshot()->data()
                    );

                } finally {
                    $extraRef->delete();
                }

                $otherHeaders =
                    $this->authenticateCommercialHttp($other);

                $this->get(
                    $base . '/' . $id,
                    $otherHeaders
                )->assertNotFound();

                $this->get(
                    '/api/seat-reservations',
                    $otherHeaders
                )->assertOk()
                    ->assertJsonCount(0, 'reservations');
            }
        );
    }

}