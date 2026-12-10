<?php

namespace Tests\Feature;

use App\Services\AuditErrorService;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use RuntimeException;
use Tests\TestCase;

class AuditErrorIdentifierSecurityTest extends TestCase
{
    private ?FirestoreClient $firestore = null;

    private string $prefix;

    private array $documents = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (
            !app()->environment('testing') ||
            getenv('FIRESTORE_EMULATOR_HOST') !==
                '127.0.0.1:8080' ||
            getenv('GOOGLE_CLOUD_PROJECT') !==
                'demo-bluepass-hu04'
        ) {
            $this->fail(
                'Estas pruebas requieren Firestore Emulator.'
            );
        }

        $db = app(FirestoreClient::class);

        $this->assertStringStartsWith(
            'projects/demo-bluepass-hu04/databases/',
            $db->collection('audit_logs')->name()
        );

        $this->firestore = $db;

        $this->prefix = 'hu16-security-' .
            bin2hex(random_bytes(10));
    }

    private function seedDocument(
        string $collection,
        string $id,
        array $data
    ): void {
        $reference = $this->firestore
            ->collection($collection)
            ->document($id);

        $reference->create($data);

        $this->documents[] = $reference;
    }

    private function readAudits(): array
    {
        $audits = [];

        foreach (
            $this->firestore
                ->collection('audit_logs')
                ->where(
                    'actorId',
                    '=',
                    $this->prefix . '-actor'
                )
                ->documents() as $document
        ) {
            $audits[] = $document->data();
        }

        return $audits;
    }

    private function record(
        string $resourceType,
        ?string $resourceId,
        ?string $eventId = null
    ): bool {
        return (new AuditErrorService())->record(
            $this->firestore,
            'payment_processing',
            $resourceType,
            $resourceId,
            $this->prefix . '-actor',
            'seller',
            new RuntimeException(
                'private-exception-message'
            ),
            $eventId
        );
    }

    public function test_unverified_resource_is_not_stored(): void
    {
        $secret = 'private-password-' . $this->prefix;

        $this->assertTrue(
            $this->record('orders', $secret)
        );

        $audits = $this->readAudits();

        $this->assertCount(1, $audits);

        $this->assertNull(
            $audits[0]['resourceId']
        );

        $this->assertStringNotContainsString(
            $secret,
            json_encode(
                $audits[0],
                JSON_THROW_ON_ERROR
            )
        );
    }

    public function test_card_like_identifier_is_discarded(): void
    {
        // Identificador sintetico de prueba.
        $card = '0000000000000000';

        $this->assertTrue(
            $this->record('orders', $card)
        );

        $audits = $this->readAudits();

        $this->assertCount(1, $audits);

        $this->assertNull(
            $audits[0]['resourceId']
        );

        $this->assertStringNotContainsString(
            $card,
            json_encode(
                $audits[0],
                JSON_THROW_ON_ERROR
            )
        );
    }

    public function test_unverified_event_is_not_stored(): void
    {
        $secret = 'private-qr-' . $this->prefix;

        $this->assertTrue(
            $this->record(
                'events',
                $secret,
                $secret
            )
        );

        $audits = $this->readAudits();

        $this->assertCount(1, $audits);

        $this->assertNull(
            $audits[0]['eventId']
        );

        $this->assertNull(
            $audits[0]['resourceId']
        );
    }

    public function test_verified_order_preserves_traceability(): void
    {
        $eventId = $this->prefix . '-event';

        $orderId = $this->prefix . '-order';

        $this->seedDocument(
            'events',
            $eventId,
            [
                'name' => 'Evento de seguridad HU16',
            ]
        );

        $this->seedDocument(
            'orders',
            $orderId,
            [
                'eventId' => $eventId,
                'status' => 'pending',
            ]
        );

        $this->assertTrue(
            $this->record(
                'orders',
                $orderId,
                $eventId
            )
        );

        $audits = $this->readAudits();

        $this->assertCount(1, $audits);

        $audit = $audits[0];

        $this->assertSame(
            $orderId,
            $audit['resourceId']
        );

        $this->assertSame(
            $eventId,
            $audit['eventId']
        );

        $this->assertSame(
            'error',
            $audit['result']
        );

        $this->assertInstanceOf(
            Timestamp::class,
            $audit['createdAt']
        );

        $this->assertStringNotContainsString(
            'private-exception-message',
            json_encode(
                $audit,
                JSON_THROW_ON_ERROR
            )
        );
    }

    public function test_order_from_another_event_is_discarded(): void
    {
        $eventId = $this->prefix . '-event';

        $otherEventId = $this->prefix . '-other-event';

        $orderId = $this->prefix . '-order';

        $this->seedDocument(
            'events',
            $eventId,
            ['name' => 'Evento principal']
        );

        $this->seedDocument(
            'events',
            $otherEventId,
            ['name' => 'Otro evento']
        );

        $this->seedDocument(
            'orders',
            $orderId,
            [
                'eventId' => $otherEventId,
                'status' => 'pending',
            ]
        );

        $this->assertTrue(
            $this->record(
                'orders',
                $orderId,
                $eventId
            )
        );

        $audits = $this->readAudits();

        $this->assertCount(1, $audits);

        $this->assertNull(
            $audits[0]['resourceId']
        );

        $this->assertSame(
            $eventId,
            $audits[0]['eventId']
        );
    }

    public function test_invalid_identifier_format_is_discarded(): void
    {
        $secret = 'secret=value@example.test';

        $this->assertTrue(
            $this->record(
                'orders',
                $secret
            )
        );

        $audits = $this->readAudits();

        $this->assertCount(1, $audits);

        $this->assertNull(
            $audits[0]['resourceId']
        );
    }

    public function test_error_audit_does_not_copy_exception_message(): void
    {
        $this->assertTrue(
            $this->record(
                'orders',
                null
            )
        );

        $audits = $this->readAudits();

        $this->assertCount(1, $audits);

        $audit = $audits[0];

        $this->assertSame(
            RuntimeException::class,
            $audit['errorType']
        );

        $this->assertArrayNotHasKey(
            'exceptionMessage',
            $audit
        );

        $this->assertArrayNotHasKey(
            'requestBody',
            $audit
        );

        $this->assertStringNotContainsString(
            'private-exception-message',
            json_encode(
                $audit,
                JSON_THROW_ON_ERROR
            )
        );
    }

    public function test_missing_event_cannot_link_existing_order(): void
    {
        $eventId = $this->prefix . '-event';
        $orderId = $this->prefix . '-order';
        $missingEventId = $this->prefix . '-missing-event';

        $this->seedDocument(
            'events',
            $eventId,
            ['name' => 'Evento autorizado']
        );

        $this->seedDocument(
            'orders',
            $orderId,
            [
                'eventId' => $eventId,
                'status' => 'pending',
            ]
        );

        $this->assertTrue(
            $this->record(
                'orders',
                $orderId,
                $missingEventId
            )
        );

        $audits = $this->readAudits();

        $this->assertCount(1, $audits);

        $this->assertNull($audits[0]['resourceId']);
        $this->assertNull($audits[0]['eventId']);

        $this->assertSame(
            'error',
            $audits[0]['result']
        );
    }

    protected function tearDown(): void
    {
        try {
            if (
                $this->firestore !== null &&
                isset($this->prefix) &&
                app()->environment('testing') &&
                getenv('FIRESTORE_EMULATOR_HOST') ===
                    '127.0.0.1:8080' &&
                getenv('GOOGLE_CLOUD_PROJECT') ===
                    'demo-bluepass-hu04' &&
                str_starts_with(
                    $this->prefix,
                    'hu16-security-'
                )
            ) {
                foreach (
                    $this->firestore
                        ->collection('audit_logs')
                        ->where(
                            'actorId',
                            '=',
                            $this->prefix . '-actor'
                        )
                        ->documents() as $document
                ) {
                    $document->reference()->delete();
                }

                foreach (
                    array_reverse($this->documents)
                    as $document
                ) {
                    $document->delete();
                }
            }
        } finally {
            parent::tearDown();
        }
    }
}
