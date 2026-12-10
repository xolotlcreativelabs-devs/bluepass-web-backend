<?php

namespace Tests\Feature;

use App\Mail\PurchaseConfirmationMail;
use App\Services\PurchaseEmailProcessorService;
use App\Services\PurchaseTicketAttachmentService;
use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\TestCase;

class PurchaseEmailAutomationTest extends TestCase
{
    private FirestoreClient $firestore;

    private array $documents = [];

    private string $recipient;

    private DateTimeImmutable $startAt;

    protected function setUp(): void
    {
        parent::setUp();

        // Trabajar exclusivamente con Firestore Emulator.
        if (
            getenv('FIRESTORE_EMULATOR_HOST') !== '127.0.0.1:8080' ||
            getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-bluepass-hu04'
        ) {
            $this->fail(
                'Estas pruebas requieren Firestore Emulator.'
            );
        }

        $this->firestore = new FirestoreClient([
            'projectId' => 'demo-bluepass-hu04',
            'transport' => 'rest',
        ]);

        $this->app->instance(
            FirestoreClient::class,
            $this->firestore
        );

        // Utilizar un destinatario exclusivo para cada prueba.
        $this->recipient = 'automation-' .
            bin2hex(random_bytes(8)) .
            '@example.com';

        $this->startAt = new DateTimeImmutable(
            '-1 minute'
        );

        // Nunca contactar a Gmail durante las pruebas.
        Mail::fake();

        config([
            'mail.default' => 'array',

            'bluepass.purchase_emails_enabled' => true,

            'bluepass.purchase_email_automation_enabled' => true,

            'bluepass.purchase_email_automation_recipient' =>
                $this->recipient,

            'bluepass.purchase_email_automation_start_at' =>
                $this->startAt->format(DATE_ATOM),
        ]);
    }

    /**
     * Crear un pedido y su correo pendiente.
     */
    private function createEmail(
        array $emailOverrides = [],
        array $orderOverrides = []
    ): array {
        $suffix = bin2hex(random_bytes(12));

        $orderId = 'order-automation-' . $suffix;

        $buyerId = 'buyer-automation-' . $suffix;

        $emailId = hash(
            'sha256',
            'purchase_confirmation:' . $orderId
        );

        $recipient = $emailOverrides['recipientEmail']
            ?? $this->recipient;

        $timestamp = new Timestamp(
            new DateTimeImmutable()
        );

        $orderDocument = $this->firestore
            ->collection('orders')
            ->document($orderId);

        $emailDocument = $this->firestore
            ->collection('purchaseEmailOutbox')
            ->document($emailId);

        $this->documents[] = $orderDocument;

        $this->documents[] = $emailDocument;

        $orderDocument->create(
            array_replace(
                [
                    'userId' => $buyerId,

                    'status' => 'paid',

                    'channel' => 'online',

                    'buyerMode' => 'registered',

                    'issuedTicketIds' => [
                        'ticket-automation-' . $suffix,
                    ],

                    'buyer' => [
                        'id' => $buyerId,
                        'name' => 'Comprador de prueba',
                        'email' => $recipient,
                    ],

                    'paidAt' => $timestamp,
                ],
                $orderOverrides
            )
        );

        $emailDocument->create(
            array_replace(
                [
                    'orderId' => $orderId,

                    'userId' => $buyerId,

                    'type' => 'purchase_confirmation',

                    'recipientName' => 'Comprador de prueba',

                    'recipientEmail' => $recipient,

                    'ticketCount' => 1,

                    'status' => 'pending',

                    'attempts' => 0,

                    'createdAt' => $timestamp,

                    'updatedAt' => $timestamp,

                    'processingStartedAt' => null,

                    'acceptedAt' => null,

                    'lastErrorCode' => null,

                    'nextAttemptAt' => null,
                ],
                $emailOverrides
            )
        );

        return [
            'id' => $emailId,
            'orderId' => $orderId,
            'reference' => $emailDocument,
        ];
    }

    /**
     * Consultar el estado de un correo.
     */
    private function emailData(array $email): array
    {
        $snapshot = $email['reference']->snapshot();

        $this->assertTrue($snapshot->exists());

        return $snapshot->data();
    }

    /**
     * Ejecutar el procesador automatico.
     */
    private function runBatch(
        bool $execute = true,
        string $limit = '10'
    ): int {
        $arguments = [
            '--limit' => $limit,
        ];

        if ($execute) {
            $arguments['--execute'] = true;
        }

        return Artisan::call(
            'bluepass:emails-process',
            $arguments
        );
    }

    /**
     * Deshabilitar la automatizacion debe impedir envios.
     */
    public function test_disabled_automation_does_not_send(): void
    {
        $email = $this->createEmail();

        config([
            'bluepass.purchase_email_automation_enabled' => false,
        ]);

        $this->assertSame(
            0,
            $this->runBatch()
        );

        $saved = $this->emailData($email);

        $this->assertSame('pending', $saved['status']);

        $this->assertSame(0, $saved['attempts']);

        Mail::assertNothingSent();
    }

    /**
     * La configuracion general tambien debe estar habilitada.
     */
    public function test_disabled_email_service_blocks_batch(): void
    {
        $email = $this->createEmail();

        config([
            'bluepass.purchase_emails_enabled' => false,
        ]);

        $this->assertSame(
            1,
            $this->runBatch()
        );

        $this->assertSame(
            'pending',
            $this->emailData($email)['status']
        );

        Mail::assertNothingSent();
    }

    /**
     * La consulta no debe modificar ni enviar correos.
     */
    public function test_preview_does_not_send_emails(): void
    {
        $email = $this->createEmail();

        $this->assertSame(
            0,
            $this->runBatch(false)
        );

        $this->assertStringContainsString(
            $email['id'],
            Artisan::output()
        );

        $saved = $this->emailData($email);

        $this->assertSame('pending', $saved['status']);

        $this->assertSame(0, $saved['attempts']);

        Mail::assertNothingSent();
    }

    /**
     * Procesar un correo autorizado una sola vez.
     */
    public function test_batch_processes_pending_email_once(): void
    {
        $email = $this->createEmail();

        $this->assertSame(
            0,
            $this->runBatch()
        );

        $saved = $this->emailData($email);

        $this->assertSame('accepted', $saved['status']);

        $this->assertSame(1, $saved['attempts']);

        $this->assertInstanceOf(
            Timestamp::class,
            $saved['acceptedAt']
        );

        Mail::assertSent(
            PurchaseConfirmationMail::class,
            function (PurchaseConfirmationMail $mail) use ($email) {
                return $mail->hasTo($this->recipient) &&
                    $mail->orderId === $email['orderId'];
            }
        );

        // Ejecutar nuevamente sin duplicar el correo.
        $this->assertSame(
            0,
            $this->runBatch()
        );

        Mail::assertSentCount(1);

        $this->assertSame(
            1,
            $this->emailData($email)['attempts']
        );
    }

    /**
     * No enviar correos a destinatarios no autorizados.
     */
    public function test_batch_excludes_other_recipients(): void
    {
        $allowed = $this->createEmail();

        $excluded = $this->createEmail([
            'recipientEmail' => 'excluded@example.com',
        ]);

        $this->assertSame(
            0,
            $this->runBatch()
        );

        $this->assertSame(
            'accepted',
            $this->emailData($allowed)['status']
        );

        $this->assertSame(
            'pending',
            $this->emailData($excluded)['status']
        );

        Mail::assertSentCount(1);
    }

    /**
     * No procesar correos anteriores al inicio autorizado.
     */
    public function test_batch_excludes_old_emails(): void
    {
        $oldEmail = $this->createEmail([
            'createdAt' => new Timestamp(
                $this->startAt->modify('-1 day')
            ),
        ]);

        $newEmail = $this->createEmail();

        $this->assertSame(
            0,
            $this->runBatch()
        );

        $this->assertSame(
            'pending',
            $this->emailData($oldEmail)['status']
        );

        $this->assertSame(
            'accepted',
            $this->emailData($newEmail)['status']
        );

        Mail::assertSentCount(1);
    }

    /**
     * No superar el limite solicitado.
     */
    public function test_batch_respects_processing_limit(): void
    {
        $emails = [
            $this->createEmail(),
            $this->createEmail(),
            $this->createEmail(),
        ];

        $this->assertSame(
            0,
            $this->runBatch(true, '2')
        );

        $statuses = [];

        foreach ($emails as $email) {
            $statuses[] =
                $this->emailData($email)['status'];
        }

        $this->assertCount(
            2,
            array_filter(
                $statuses,
                fn ($status) => $status === 'accepted'
            )
        );

        $this->assertCount(
            1,
            array_filter(
                $statuses,
                fn ($status) => $status === 'pending'
            )
        );

        Mail::assertSentCount(2);
    }

    /**
     * No reenviar correos aceptados o inciertos.
     */
    public function test_batch_excludes_terminal_states(): void
    {
        $emails = [];

        foreach (
            ['accepted', 'uncertain', 'processing', 'failed']
            as $status
        ) {
            $emails[$status] = $this->createEmail([
                'status' => $status,
                'attempts' => 1,
            ]);
        }

        $this->assertSame(
            0,
            $this->runBatch()
        );

        foreach ($emails as $status => $email) {
            $this->assertSame(
                $status,
                $this->emailData($email)['status']
            );
        }

        Mail::assertNothingSent();
    }

    /**
     * Respetar las fechas de reintento.
     */
    public function test_batch_skips_deferred_email(): void
    {
        $deferred = $this->createEmail([
            'attempts' => 1,

            'nextAttemptAt' => new Timestamp(
                new DateTimeImmutable('+10 minutes')
            ),
        ]);

        $available = $this->createEmail();

        $this->assertSame(
            0,
            $this->runBatch()
        );

        $saved = $this->emailData($deferred);

        $this->assertSame('pending', $saved['status']);

        $this->assertSame(1, $saved['attempts']);

        $this->assertSame(
            'accepted',
            $this->emailData($available)['status']
        );

        Mail::assertSentCount(1);
    }

    /**
     * Un fallo de preparacion permite reintentar.
     */
    public function test_preparation_failure_schedules_retry(): void
    {
        $email = $this->createEmail(
            [],
            ['channel' => 'presencial']
        );

        $this->mock(
            PurchaseTicketAttachmentService::class,
            function ($mock) {
                $mock->shouldReceive('generate')
                    ->once()
                    ->andThrow(
                        new RuntimeException(
                            'Error simulado preparando PDF.'
                        )
                    );
            }
        );

        $processor = app(
            PurchaseEmailProcessorService::class
        );

        $result = $processor->process($email['id']);

        $this->assertSame(
            'pending',
            $result['status']
        );

        $saved = $this->emailData($email);

        $this->assertSame('pending', $saved['status']);

        $this->assertSame(1, $saved['attempts']);

        $this->assertSame(
            'mail_preparation_exception',
            $saved['lastErrorCode']
        );

        $this->assertInstanceOf(
            Timestamp::class,
            $saved['nextAttemptAt']
        );

        $this->assertGreaterThan(
            time(),
            $saved['nextAttemptAt']->get()->getTimestamp()
        );

        $replay = $processor->process($email['id']);

        $this->assertSame(
            'deferred',
            $replay['status']
        );

        Mail::assertNothingSent();
    }

    /**
     * Un correo puede recuperarse despues de un fallo.
     */
    public function test_retry_can_complete_successfully(): void
    {
        $email = $this->createEmail(
            [
                'attempts' => 1,

                'lastErrorCode' =>
                    'mail_preparation_exception',

                'nextAttemptAt' => new Timestamp(
                    new DateTimeImmutable('-1 minute')
                ),
            ],
            ['channel' => 'presencial']
        );

        $this->mock(
            PurchaseTicketAttachmentService::class,
            function ($mock) {
                $mock->shouldReceive('generate')
                    ->once()
                    ->andReturn('%PDF-1.4 prueba simulada');
            }
        );

        $result = app(
            PurchaseEmailProcessorService::class
        )->process($email['id']);

        $this->assertSame(
            'accepted',
            $result['status']
        );

        $saved = $this->emailData($email);

        $this->assertSame('accepted', $saved['status']);

        $this->assertSame(2, $saved['attempts']);

        $this->assertNull($saved['nextAttemptAt']);

        $this->assertNull($saved['lastErrorCode']);

        Mail::assertSentCount(1);
    }

    /**
     * Agotar los intentos debe bloquear futuros envios.
     */
    public function test_third_preparation_failure_is_terminal(): void
    {
        $email = $this->createEmail(
            [
                'attempts' => 2,

                'nextAttemptAt' => new Timestamp(
                    new DateTimeImmutable('-1 minute')
                ),
            ],
            ['channel' => 'presencial']
        );

        $this->mock(
            PurchaseTicketAttachmentService::class,
            function ($mock) {
                $mock->shouldReceive('generate')
                    ->once()
                    ->andThrow(
                        new RuntimeException(
                            'Error simulado preparando PDF.'
                        )
                    );
            }
        );

        $processor = app(
            PurchaseEmailProcessorService::class
        );

        $result = $processor->process($email['id']);

        $this->assertSame(
            'failed',
            $result['status']
        );

        $saved = $this->emailData($email);

        $this->assertSame('failed', $saved['status']);

        $this->assertSame(3, $saved['attempts']);

        $this->assertNull($saved['nextAttemptAt']);

        $replay = $processor->process($email['id']);

        $this->assertSame(
            'failed',
            $replay['status']
        );

        Mail::assertNothingSent();
    }

    /**
     * Rechazar limites fuera del rango permitido.
     */
    public function test_batch_rejects_invalid_limits(): void
    {
        $this->assertSame(
            2,
            $this->runBatch(true, '0')
        );

        $this->assertSame(
            2,
            $this->runBatch(true, '11')
        );

        $this->assertSame(
            2,
            $this->runBatch(true, 'abc')
        );

        Mail::assertNothingSent();
    }

    /**
     * Exigir un destinatario autorizado.
     */
    public function test_batch_requires_recipient(): void
    {
        config([
            'bluepass.purchase_email_automation_recipient' => null,
        ]);

        $this->assertSame(
            2,
            $this->runBatch()
        );

        Mail::assertNothingSent();
    }

    /**
     * Exigir una fecha de inicio autorizada.
     */
    public function test_batch_requires_valid_start_date(): void
    {
        config([
            'bluepass.purchase_email_automation_start_at' =>
                'fecha-invalida',
        ]);

        $this->assertSame(
            2,
            $this->runBatch()
        );

        Mail::assertNothingSent();
    }

    /**
     * Eliminar exclusivamente los registros de estas pruebas.
     */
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