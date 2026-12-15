<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\PublicContentCacheService;
use App\Services\PublicEventCatalogSummaryService;
use DateTimeImmutable;
use DateTimeInterface;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

class PublicEventCatalogGroupedReadTest extends TestCase
{
    private FirestoreClient $firestore;

    private string $prefix;

    private array $created = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (
            !app()->environment('testing') ||
            getenv('FIRESTORE_EMULATOR_HOST') !== '127.0.0.1:8080' ||
            getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-bluepass-hu04'
        ) {
            throw new RuntimeException(
                'Estas pruebas requieren Firestore Emulator.'
            );
        }

        $this->firestore = new FirestoreClient([
            'projectId' => 'demo-bluepass-hu04',
            'transport' => 'rest',
        ]);

        $this->assertSame(
            'projects/demo-bluepass-hu04/databases/(default)/documents/events',
            $this->firestore->collection('events')->name()
        );

        $this->app->instance(
            FirestoreClient::class,
            $this->firestore
        );

        config([
            'performance.public_cache.enabled' => false,
            'performance.public_cache.store' => 'array',
        ]);

        Cache::store('array')->flush();

        $this->prefix = 'grouped-catalog-' .
            bin2hex(random_bytes(8));
    }

    private function createEvent(
        string $suffix,
        array $overrides = []
    ): array {
        $id = $this->prefix . '-' . $suffix;

        $date = new DateTimeImmutable('+2 days');

        $reference = $this->firestore
            ->collection('events')
            ->document($id);

        $reference->create(array_merge([
            'name' => $id,
            'description' => 'Prueba de lectura agrupada',
            'category' => 'Pruebas',
            'venue' => 'Recinto de pruebas',
            'timezone' => 'America/Mexico_City',
            'status' => 'published',
            'visibility' => 'public',
            'isPrivate' => false,
            'date' => new Timestamp($date),
            'endAt' => new Timestamp(
                new DateTimeImmutable('+3 days')
            ),
        ], $overrides));

        $this->created[] = $reference;

        return [
            'id' => $id,
            'date' => $date->format(DateTimeInterface::ATOM),
        ];
    }

    private function createTicket(
        array $event,
        string $id,
        array $overrides = []
    ): void {
        $reference = $this->firestore
            ->collection('events')
            ->document($event['id'])
            ->collection('ticketTypes')
            ->document($id);

        $reference->create(array_merge([
            'status' => 'active',
            'price' => 25000,
            'currency' => 'MXN',
            'capacity' => 100,
            'sold' => 20,
            'reserved' => 10,
            'saleStartAt' => new Timestamp(
                new DateTimeImmutable('-1 day')
            ),
            'saleEndAt' => new Timestamp(
                new DateTimeImmutable('+1 day')
            ),
        ], $overrides));

        $this->created[] = $reference;
    }

    private function enrich(array $events): array
    {
        $result = app(
            PublicEventCatalogSummaryService::class
        )->enrich(
            $this->firestore,
            $events
        );

        return array_column($result, null, 'id');
    }

    public function test_groups_multiple_events_without_fallback(): void
    {
        $a = $this->createEvent('a');
        $b = $this->createEvent('b');
        $excluded = $this->createEvent('excluded');

        $this->createTicket($a, 'general');

        $this->createTicket($b, 'general', [
            'price' => 18000,
            'capacity' => 200,
        ]);

        $this->createTicket($excluded, 'general', [
            'price' => 100,
        ]);

        Log::spy();

        $result = $this->enrich([$a, $b]);

        $this->assertCount(2, $result);

        $this->assertSame(
            25000,
            $result[$a['id']]['minimumPrice']
        );

        $this->assertSame(
            70,
            $result[$a['id']]['availabilitySummary']['availableQuantity']
        );

        $this->assertSame(
            18000,
            $result[$b['id']]['minimumPrice']
        );

        $this->assertSame(
            170,
            $result[$b['id']]['availabilitySummary']['availableQuantity']
        );

        $this->assertArrayNotHasKey(
            $excluded['id'],
            $result
        );

        Log::shouldNotHaveReceived('warning');
    }

    public function test_grouped_read_excludes_inactive_types(): void
    {
        $a = $this->createEvent('a');
        $b = $this->createEvent('b');

        $this->createTicket($a, 'general');

        $this->createTicket($a, 'inactive', [
            'status' => 'inactive',
            'price' => 100,
        ]);

        $this->createTicket($b, 'general');

        Log::spy();

        $result = $this->enrich([$a, $b]);

        $this->assertSame(
            25000,
            $result[$a['id']]['minimumPrice']
        );

        $this->assertSame(
            70,
            $result[$a['id']]['availabilitySummary']['availableQuantity']
        );

        Log::shouldNotHaveReceived('warning');
    }

    public function test_grouped_read_supports_empty_events(): void
    {
        $a = $this->createEvent('a');
        $b = $this->createEvent('empty');

        $this->createTicket($a, 'general');

        Log::spy();

        $result = $this->enrich([$a, $b]);

        $this->assertNull(
            $result[$b['id']]['minimumPrice']
        );

        $this->assertFalse(
            $result[$b['id']]['availabilitySummary']['hasAvailableTickets']
        );

        $this->assertSame(
            0,
            $result[$b['id']]['availabilitySummary']['availableQuantity']
        );

        Log::shouldNotHaveReceived('warning');
    }

    public function test_invalid_inventory_does_not_affect_other_events(): void
    {
        $a = $this->createEvent('valid');
        $b = $this->createEvent('invalid');

        $this->createTicket($a, 'general');

        $this->createTicket($b, 'general', [
            'sold' => 500,
        ]);

        $result = $this->enrich([$a, $b]);

        $this->assertSame(
            70,
            $result[$a['id']]['availabilitySummary']['availableQuantity']
        );

        $this->assertNull(
            $result[$b['id']]['minimumPrice']
        );

        $this->assertNull(
            $result[$b['id']]['availabilitySummary']['hasAvailableTickets']
        );

        $this->assertNull(
            $result[$b['id']]['availabilitySummary']['availableQuantity']
        );
    }

    public function test_catalog_does_not_expose_private_or_unpublished_events(): void
    {
        $a = $this->createEvent('public-a');
        $b = $this->createEvent('public-b');

        $private = $this->createEvent('private', [
            'visibility' => 'private',
            'isPrivate' => true,
        ]);

        $unpublished = $this->createEvent('unpublished', [
            'status' => 'unpublished',
        ]);

        foreach ([$a, $b, $private, $unpublished] as $event) {
            $this->createTicket($event, 'general');
        }

        Log::spy();

        $response = $this->getJson(
            '/api/events?search=' . urlencode($this->prefix)
        );

        $response->assertOk()
            ->assertJsonCount(2, 'events');

        $ids = array_column(
            $response->json('events'),
            'id'
        );

        $this->assertContains($a['id'], $ids);
        $this->assertContains($b['id'], $ids);

        $this->assertNotContains($private['id'], $ids);
        $this->assertNotContains($unpublished['id'], $ids);

        Log::shouldNotHaveReceived('warning');
    }

    public function test_grouped_read_populates_cache(): void
    {
        config([
            'performance.public_cache.enabled' => true,
            'performance.public_cache.store' => 'array',
        ]);

        $this->assertTrue(
            app(PublicContentCacheService::class)->enabled()
        );

        $a = $this->createEvent('a');
        $b = $this->createEvent('b');

        $this->createTicket($a, 'general');
        $this->createTicket($b, 'general');

        Log::spy();

        $first = $this->enrich([$a, $b]);

        $this->firestore
            ->collection('events')
            ->document($a['id'])
            ->collection('ticketTypes')
            ->document('general')
            ->update([
                ['path' => 'price', 'value' => 40000],
            ]);

        $second = $this->enrich([$a, $b]);

        $this->assertSame($first, $second);

        $this->assertSame(
            25000,
            $second[$a['id']]['minimumPrice']
        );

        Log::shouldNotHaveReceived('warning');
    }

    public function test_grouped_read_falls_back_on_unexpected_nested_document(): void
    {
        $a = $this->createEvent('a');
        $b = $this->createEvent('b');

        $this->createTicket($a, 'general');
        $this->createTicket($b, 'general');

        $nested = $this->firestore->document(
            'events/' . $a['id'] .
            '/ticketTypes/general/ticketTypes/unexpected'
        );

        $nested->create([
            'status' => 'active',
            'price' => 1,
        ]);

        $this->created[] = $nested;

        Log::spy();

        $result = $this->enrich([$a, $b]);

        $this->assertSame(
            25000,
            $result[$a['id']]['minimumPrice']
        );

        $this->assertSame(
            70,
            $result[$a['id']]['availabilitySummary']['availableQuantity']
        );

        $this->assertSame(
            70,
            $result[$b['id']]['availabilitySummary']['availableQuantity']
        );

        Log::shouldHaveReceived('warning')
            ->withArgs(
                static fn ($message, $context) =>
                    $message ===
                    'Lectura agrupada no disponible; se utilizaran consultas individuales.'
            )
            ->once();
    }

    public function test_groups_more_than_twenty_events(): void
    {
        $events = [];

        for ($i = 1; $i <= 21; $i++) {
            $event = $this->createEvent('event-' . $i);

            $this->createTicket($event, 'general', [
                'price' => 10000 + $i,
            ]);

            $events[] = $event;
        }

        Log::spy();

        $result = $this->enrich($events);

        $this->assertCount(21, $result);

        foreach ($events as $index => $event) {
            $this->assertSame(
                10001 + $index,
                $result[$event['id']]['minimumPrice']
            );

            $this->assertSame(
                70,
                $result[$event['id']]['availabilitySummary']['availableQuantity']
            );
        }

        Log::shouldNotHaveReceived('warning');
    }

    public function test_accepts_exactly_one_hundred_active_types(): void
    {
        $a = $this->createEvent('limit');
        $b = $this->createEvent('normal');

        for ($i = 1; $i <= 100; $i++) {
            $this->createTicket($a, 'type-' . $i);
        }

        $this->createTicket($b, 'general');

        Log::spy();

        $result = $this->enrich([$a, $b]);

        $this->assertSame(
            25000,
            $result[$a['id']]['minimumPrice']
        );

        $this->assertSame(
            7000,
            $result[$a['id']]['availabilitySummary']['availableQuantity']
        );

        $this->assertSame(
            70,
            $result[$b['id']]['availabilitySummary']['availableQuantity']
        );

        Log::shouldNotHaveReceived('warning');
    }

    public function test_rejects_more_than_one_hundred_active_types(): void
    {
        $a = $this->createEvent('overflow');
        $b = $this->createEvent('normal');

        for ($i = 1; $i <= 101; $i++) {
            $this->createTicket($a, 'type-' . $i);
        }

        $this->createTicket($b, 'general');

        Log::spy();

        $result = $this->enrich([$a, $b]);

        $this->assertNull(
            $result[$a['id']]['minimumPrice']
        );

        $this->assertNull(
            $result[$a['id']]['availabilitySummary']['hasAvailableTickets']
        );

        $this->assertNull(
            $result[$a['id']]['availabilitySummary']['availableQuantity']
        );

        $this->assertSame(
            25000,
            $result[$b['id']]['minimumPrice']
        );

        $this->assertSame(
            70,
            $result[$b['id']]['availabilitySummary']['availableQuantity']
        );

        Log::shouldHaveReceived('warning')
            ->withArgs(
                static fn ($message, $context) =>
                    $message ===
                    'Lectura agrupada no disponible; se utilizaran consultas individuales.'
            )
            ->once();
    }

    public function test_combines_cached_and_uncached_events(): void
    {
        config([
            'performance.public_cache.enabled' => true,
            'performance.public_cache.store' => 'array',
        ]);

        $a = $this->createEvent('cached');
        $b = $this->createEvent('uncached-b');
        $c = $this->createEvent('uncached-c');

        $this->createTicket($a, 'general');
        $this->createTicket($b, 'general', [
            'price' => 18000,
        ]);
        $this->createTicket($c, 'general', [
            'price' => 30000,
        ]);

        $this->enrich([$a]);

        $this->firestore
            ->collection('events')
            ->document($a['id'])
            ->collection('ticketTypes')
            ->document('general')
            ->update([
                ['path' => 'price', 'value' => 45000],
            ]);

        Log::spy();

        $result = $this->enrich([$a, $b, $c]);

        $this->assertCount(3, $result);

        $this->assertSame(
            25000,
            $result[$a['id']]['minimumPrice']
        );

        $this->assertSame(
            18000,
            $result[$b['id']]['minimumPrice']
        );

        $this->assertSame(
            30000,
            $result[$c['id']]['minimumPrice']
        );

        Log::shouldNotHaveReceived('warning');
    }

    protected function tearDown(): void
    {
        try {
            foreach (array_reverse($this->created) as $reference) {
                $reference->delete();
            }
        } finally {
            parent::tearDown();
        }
    }
}