<?php

namespace Tests\Feature;

use App\Services\AuditErrorService;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use RuntimeException;
use Tests\TestCase;

class PresentialPaymentErrorAuditTest extends TestCase
{
    private ?FirestoreClient $firestore = null;

    private string $prefix;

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

        $this->prefix = 'hu16-payment-' .
            bin2hex(random_bytes(10));

        // Crear un evento verificable para las pruebas.
        $this->firestore
            ->collection('events')
            ->document($this->prefix . '-event')
            ->create([
                'name' => 'Evento de auditoria HU16',
                'sellerId' => $this->prefix . '-seller',
                'status' => 'published',
            ]);
    }

    public function test_payment_error_is_linked_to_order(): void
    {
        $eventId = $this->prefix . '-event';
        $orderId = $this->prefix . '-order';
        $sellerId = $this->prefix . '-seller';

        // Crear un pedido real dentro del emulador.
        $this->firestore
            ->collection('orders')
            ->document($orderId)
            ->create([
                'eventId' => $eventId,
                'sellerId' => $sellerId,
                'status' => 'pending',
            ]);

        $result = (new AuditErrorService())->record(
            $this->firestore,
            'payment_processing',
            'orders',
            $orderId,
            $sellerId,
            'seller',
            new RuntimeException(
                'private-payment-error-test'
            ),
            $eventId
        );

        $this->assertTrue($result);

        $documents = $this->readAudits();

        $this->assertCount(1, $documents);

        $audit = $documents[0];

        $this->assertSame(
            'payment_processing',
            $audit['action']
        );

        $this->assertSame('orders', $audit['resourceType']);
        $this->assertSame($orderId, $audit['resourceId']);
        $this->assertSame($sellerId, $audit['actorId']);
        $this->assertSame($eventId, $audit['eventId']);
        $this->assertSame('seller', $audit['actorRole']);
        $this->assertSame('error', $audit['result']);
        $this->assertSame(1, $audit['schemaVersion']);

        $this->assertSame(
            RuntimeException::class,
            $audit['errorType']
        );

        $this->assertInstanceOf(
            Timestamp::class,
            $audit['createdAt']
        );

        $this->assertStringNotContainsString(
            'private-payment-error-test',
            json_encode($audit, JSON_THROW_ON_ERROR)
        );
    }

    public function test_payment_error_excludes_sensitive_data(): void
    {
        $result = (new AuditErrorService())->record(
            $this->firestore,
            'payment_processing',
            'payments',
            $this->prefix . '-payment',
            $this->prefix . '-seller',
            'seller',
            new RuntimeException(
                'cardNumber=private-card-test ' .
                'cvv=private-cvv-test ' .
                'token=private-token-test ' .
                'qrValue=private-qr-test'
            ),
            $this->prefix . '-event'
        );

        $this->assertTrue($result);

        $audits = $this->readAudits();

        $this->assertCount(1, $audits);

        $serialized = json_encode(
            $audits[0],
            JSON_THROW_ON_ERROR
        );

        foreach ([
            'private-card-test',
            'private-cvv-test',
            'private-token-test',
            'private-qr-test',
        ] as $secret) {
            $this->assertStringNotContainsString(
                $secret,
                $serialized
            );
        }

        foreach ([
            'cardNumber',
            'cvv',
            'token',
            'qrValue',
            'exceptionMessage',
            'requestBody',
        ] as $field) {
            $this->assertArrayNotHasKey(
                $field,
                $audits[0]
            );
        }
    }

    public function test_unknown_resource_is_rejected(): void
    {
        $result = (new AuditErrorService())->record(
            $this->firestore,
            'payment_processing',
            'unknown_resource',
            $this->prefix . '-payment',
            $this->prefix . '-seller',
            'seller',
            new RuntimeException('Test failure'),
            $this->prefix . '-event'
        );

        $this->assertFalse($result);
        $this->assertCount(0, $this->readAudits());
    }


    public function test_controller_registers_payment_failure(): void
    {
        $eventId = $this->prefix . '-event';
        $orderId = $this->prefix . '-order';
        $sellerId = $this->prefix . '-seller';

        $secret = 'private-controller-payment-error';

        $service = \Mockery::mock(
            \App\Services\PresentialPaymentService::class
        );

        $service->shouldReceive('confirm')
            ->once()
            ->andThrow(new RuntimeException($secret));

        $issuer = \Mockery::mock(
            \App\Services\MultiTicketIssuanceService::class
        );

        $issuer->shouldNotReceive('issueForVerifiedPayment');

        $request = \Illuminate\Http\Request::create(
            '/',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode([
                'paymentMethod' => 'cash',
                'amountReceived' => 50000,
                'currency' => 'MXN',
            ], JSON_THROW_ON_ERROR)
        );

        $request->attributes->set(
            'firebase_uid',
            $sellerId
        );

        $request->attributes->set(
            'firebase_role',
            'seller'
        );

        $response = app(
            \App\Http\Controllers\Api\PresentialPaymentController::class
        )->confirm(
            $request,
            $eventId,
            $orderId,
            $service,
            $issuer
        );

        $this->assertSame(
            409,
            $response->getStatusCode()
        );

        $this->assertStringNotContainsString(
            $secret,
            $response->getContent()
        );

        $audits = $this->readAudits();

        $this->assertCount(1, $audits);

        $audit = $audits[0];

        $this->assertSame(
            'payment_processing',
            $audit['action']
        );

        $this->assertSame('orders', $audit['resourceType']);
        $this->assertNull($audit['resourceId']);
        $this->assertSame($eventId, $audit['eventId']);
        $this->assertSame($sellerId, $audit['actorId']);
        $this->assertSame('seller', $audit['actorRole']);
        $this->assertSame('error', $audit['result']);

        $this->assertInstanceOf(
            Timestamp::class,
            $audit['createdAt']
        );

        $this->assertStringNotContainsString(
            $secret,
            json_encode($audit, JSON_THROW_ON_ERROR)
        );

        $this->assertFalse(
            $this->firestore
                ->collection('orders')
                ->document($orderId)
                ->snapshot()
                ->exists()
        );
    }

    public function test_unauthorized_payment_does_not_create_error_audit(): void
    {
        $service = \Mockery::mock(
            \App\Services\PresentialPaymentService::class
        );

        $service->shouldNotReceive('confirm');

        $issuer = \Mockery::mock(
            \App\Services\MultiTicketIssuanceService::class
        );

        $issuer->shouldNotReceive('issueForVerifiedPayment');

        $request = \Illuminate\Http\Request::create(
            '/',
            'POST'
        );

        $request->attributes->set(
            'firebase_uid',
            $this->prefix . '-customer'
        );

        $request->attributes->set(
            'firebase_role',
            'customer'
        );

        $response = app(
            \App\Http\Controllers\Api\PresentialPaymentController::class
        )->confirm(
            $request,
            $this->prefix . '-event',
            $this->prefix . '-order',
            $service,
            $issuer
        );

        $this->assertSame(
            403,
            $response->getStatusCode()
        );

        $this->assertCount(
            0,
            $this->readAudits()
        );
    }

    private function readAudits(): array
    {
        $audits = [];

        foreach (
            $this->firestore
                ->collection('audit_logs')
                ->where(
                    'eventId',
                    '=',
                    $this->prefix . '-event'
                )
                ->documents() as $document
        ) {
            $audits[] = $document->data();
        }

        return $audits;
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
                    'hu16-payment-'
                )
            ) {
                foreach (
                    $this->firestore
                        ->collection('audit_logs')
                        ->where(
                            'eventId',
                            '=',
                            $this->prefix . '-event'
                        )
                        ->documents() as $document
                ) {
                    $document->reference()->delete();
                }

                $this->firestore
                    ->collection('orders')
                    ->document($this->prefix . '-order')
                    ->delete();

                $this->firestore
                    ->collection('events')
                    ->document($this->prefix . '-event')
                    ->delete();
            }
        } finally {
            parent::tearDown();
        }
    }
}