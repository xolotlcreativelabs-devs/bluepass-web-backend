<?php

declare(strict_types=1);

namespace Tests\Feature;

use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Tests\TestCase;

class PublicEventCatalogSummaryIntegrationTest extends TestCase
{
    private FirestoreClient $firestore;

    private array $documents = [];

    private string $prefix;

    protected function setUp(): void
    {
        parent::setUp();

        if (
            !app()->environment('testing') ||
            getenv('FIRESTORE_EMULATOR_HOST') !== '127.0.0.1:8080' ||
            getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-bluepass-hu04'
        ) {
            $this->fail('Estas pruebas requieren Firestore Emulator.');
        }

        config(['performance.public_cache.enabled' => false]);

        $this->firestore = new FirestoreClient([
            'projectId' => 'demo-bluepass-hu04',
            'transport' => 'rest',
        ]);

        $this->app->instance(
            FirestoreClient::class,
            $this->firestore
        );

        $this->prefix = 'catalog-summary-' .
            bin2hex(random_bytes(8));
    }

    private function timestamp(string $date): Timestamp
    {
        return new Timestamp(
            new DateTimeImmutable($date)
        );
    }

    private function createEvent(array $changes = []): string
    {
        $id = $this->prefix . '-' .
            bin2hex(random_bytes(4));

        $document = $this->firestore
            ->collection('events')
            ->document($id);

        $document->create(array_merge([
            'name' => $id,
            'description' => 'Evento de prueba automatizada',
            'category' => 'Pruebas',
            'venue' => 'Recinto de prueba',
            'timezone' => 'America/Mexico_City',
            'status' => 'published',
            'visibility' => 'public',
            'isPrivate' => false,
            'date' => $this->timestamp('+2 days'),
            'endAt' => $this->timestamp('+3 days'),
        ], $changes));

        $this->documents[] = $document;

        return $id;
    }

    private function createTicket(
        string $eventId,
        array $changes = []
    ): void {
        $document = $this->firestore
            ->collection('events')
            ->document($eventId)
            ->collection('ticketTypes')
            ->newDocument();

        $document->create(array_merge([
            'name' => 'General',
            'status' => 'active',
            'price' => 25000,
            'currency' => 'MXN',
            'capacity' => 100,
            'sold' => 20,
            'reserved' => 10,
            'saleStartAt' => $this->timestamp('-1 day'),
            'saleEndAt' => $this->timestamp('+1 day'),
        ], $changes));

        $this->documents[] = $document;
    }

    private function assertSummary(
        string $eventId,
        ?int $price,
        ?bool $available,
        ?int $quantity
    ): void {
        $this->getJson(
            '/api/events?search=' . urlencode($eventId)
        )
            ->assertOk()
            ->assertJsonCount(1, 'events')
            ->assertJsonPath('events.0.id', $eventId)
            ->assertJsonPath('events.0.minimumPrice', $price)
            ->assertJsonPath('events.0.currency', 'MXN')
            ->assertJsonPath(
                'events.0.availabilitySummary.hasAvailableTickets',
                $available
            )
            ->assertJsonPath(
                'events.0.availabilitySummary.availableQuantity',
                $quantity
            )
            ->assertJsonMissingPath('events.0.sellerId')
            ->assertJsonMissingPath('events.0.reservations');
    }

    public function test_catalog_returns_price_and_availability(): void
    {
        $eventId = $this->createEvent();

        $this->createTicket($eventId);

        $this->createTicket($eventId, [
            'price' => 15000,
            'capacity' => 50,
            'sold' => 5,
            'reserved' => 5,
        ]);

        $this->assertSummary(
            $eventId,
            15000,
            true,
            110
        );
    }

    public function test_catalog_excludes_inactive_types(): void
    {
        $eventId = $this->createEvent();

        $this->createTicket($eventId);

        $this->createTicket($eventId, [
            'status' => 'inactive',
            'price' => 100,
        ]);

        $this->assertSummary(
            $eventId,
            25000,
            true,
            70
        );
    }

    public function test_catalog_excludes_sold_out_types_from_minimum_price(): void
    {
        $eventId = $this->createEvent();

        $this->createTicket($eventId, [
            'price' => 100,
            'capacity' => 30,
            'sold' => 20,
            'reserved' => 10,
        ]);

        $this->createTicket($eventId);

        $this->assertSummary(
            $eventId,
            25000,
            true,
            70
        );
    }

    public function test_catalog_reports_sold_out_event(): void
    {
        $eventId = $this->createEvent();

        $this->createTicket($eventId, [
            'sold' => 90,
            'reserved' => 10,
        ]);

        $this->assertSummary(
            $eventId,
            null,
            false,
            0
        );
    }

    public function test_catalog_excludes_future_sales(): void
    {
        $eventId = $this->createEvent();

        $this->createTicket($eventId, [
            'saleStartAt' => $this->timestamp('+1 hour'),
        ]);

        $this->assertSummary(
            $eventId,
            null,
            false,
            0
        );
    }

    public function test_catalog_excludes_closed_sales(): void
    {
        $eventId = $this->createEvent();

        $this->createTicket($eventId, [
            'saleEndAt' => $this->timestamp('-1 hour'),
        ]);

        $this->assertSummary(
            $eventId,
            null,
            false,
            0
        );
    }

    public function test_catalog_supports_free_tickets(): void
    {
        $eventId = $this->createEvent();

        $this->createTicket($eventId, [
            'price' => 0,
        ]);

        $this->assertSummary(
            $eventId,
            0,
            true,
            70
        );
    }

    public function test_catalog_handles_events_without_ticket_types(): void
    {
        $eventId = $this->createEvent();

        $this->assertSummary(
            $eventId,
            null,
            false,
            0
        );
    }

    public function test_catalog_does_not_invent_inconsistent_inventory(): void
    {
        $eventId = $this->createEvent();

        $this->createTicket($eventId, [
            'sold' => 200,
        ]);

        $this->assertSummary(
            $eventId,
            null,
            null,
            null
        );
    }

    public function test_catalog_excludes_past_event_availability(): void
    {
        $eventId = $this->createEvent([
            'date' => $this->timestamp('-2 days'),
            'endAt' => $this->timestamp('-1 day'),
        ]);

        $this->createTicket($eventId);

        $this->assertSummary(
            $eventId,
            null,
            false,
            0
        );
    }

    public function test_catalog_excludes_private_events(): void
    {
        $eventId = $this->createEvent([
            'visibility' => 'private',
            'isPrivate' => true,
        ]);

        $this->createTicket($eventId);

        $this->getJson(
            '/api/events?search=' . urlencode($eventId)
        )
            ->assertOk()
            ->assertJsonCount(0, 'events');
    }

    public function test_catalog_excludes_unpublished_events(): void
    {
        $eventId = $this->createEvent([
            'status' => 'unpublished',
        ]);

        $this->createTicket($eventId);

        $this->getJson(
            '/api/events?search=' . urlencode($eventId)
        )
            ->assertOk()
            ->assertJsonCount(0, 'events');
    }

    private function enableSummaryCache(): void
    {
        config([
            'performance.public_cache.enabled' => true,
            'performance.public_cache.store' => 'array',
        ]);

        \Illuminate\Support\Facades\Cache::store('array')->flush();

        $this->assertTrue(
            app(\App\Services\PublicContentCacheService::class)
                ->enabled()
        );
    }

    private function updateFirstTicket(
        string $eventId,
        array $changes
    ): void {
        $documents = $this->firestore
            ->collection('events')
            ->document($eventId)
            ->collection('ticketTypes')
            ->limit(1)
            ->documents();

        foreach ($documents as $document) {
            $updates = [];

            foreach ($changes as $field => $value) {
                $updates[] = [
                    'path' => $field,
                    'value' => $value,
                ];
            }

            $document->reference()->update($updates);

            return;
        }

        $this->fail('No se encontro el boleto de prueba.');
    }

    public function test_catalog_reuses_cached_ticket_data(): void
    {
        $this->enableSummaryCache();

        $eventId = $this->createEvent();

        $this->createTicket($eventId);

        $this->assertSummary($eventId, 25000, true, 70);

        $this->updateFirstTicket($eventId, [
            'price' => 30000,
            'reserved' => 20,
        ]);

        // Durante el TTL se reutiliza el resumen informativo.
        $this->assertSummary($eventId, 25000, true, 70);
    }

    public function test_catalog_refreshes_inventory_after_cache_expiration(): void
    {
        $this->enableSummaryCache();

        $eventId = $this->createEvent();

        $this->createTicket($eventId);

        $this->assertSummary($eventId, 25000, true, 70);

        $this->updateFirstTicket($eventId, [
            'price' => 30000,
            'reserved' => 20,
        ]);

        try {
            $this->travel(11)->seconds();

            $this->assertSummary($eventId, 30000, true, 60);
        } finally {
            $this->travelBack();
        }
    }

    public function test_catalog_does_not_expose_cached_private_event(): void
    {
        $this->enableSummaryCache();

        $eventId = $this->createEvent();

        $this->createTicket($eventId);

        $this->assertSummary($eventId, 25000, true, 70);

        $this->firestore
            ->collection('events')
            ->document($eventId)
            ->update([
                ['path' => 'visibility', 'value' => 'private'],
                ['path' => 'isPrivate', 'value' => true],
            ]);

        $this->getJson(
            '/api/events?search=' . urlencode($eventId)
        )
            ->assertOk()
            ->assertJsonCount(0, 'events');
    }

    public function test_catalog_does_not_expose_cached_unpublished_event(): void
    {
        $this->enableSummaryCache();

        $eventId = $this->createEvent();

        $this->createTicket($eventId);

        $this->assertSummary($eventId, 25000, true, 70);

        $this->firestore
            ->collection('events')
            ->document($eventId)
            ->update([
                ['path' => 'status', 'value' => 'unpublished'],
            ]);

        $this->getJson(
            '/api/events?search=' . urlencode($eventId)
        )
            ->assertOk()
            ->assertJsonCount(0, 'events');
    }

    public function test_catalog_does_not_cache_inconsistent_inventory(): void
    {
        $this->enableSummaryCache();

        $eventId = $this->createEvent();

        $this->createTicket($eventId, [
            'sold' => 200,
        ]);

        $this->assertSummary($eventId, null, null, null);

        $this->updateFirstTicket($eventId, [
            'sold' => 20,
        ]);

        $this->assertSummary($eventId, 25000, true, 70);
    }

    public function test_detail_availability_remains_fresh_with_catalog_cache(): void
    {
        $this->enableSummaryCache();

        $eventId = $this->createEvent();

        $this->createTicket($eventId);

        $this->assertSummary($eventId, 25000, true, 70);

        $this->updateFirstTicket($eventId, [
            'reserved' => 25,
        ]);

        $this->getJson(
            '/api/events/' . $eventId . '/availability'
        )
            ->assertOk()
            ->assertJsonPath(
                'ticketTypes.0.available',
                55
            )
            ->assertJsonPath(
                'ticketTypes.0.reserved',
                25
            );

        $this->assertSummary($eventId, 25000, true, 70);
    }

    protected function tearDown(): void
    {
        try {
            foreach (
                array_reverse($this->documents)
                as $document
            ) {
                $document->delete();
            }
        } finally {
            parent::tearDown();
        }
    }
}