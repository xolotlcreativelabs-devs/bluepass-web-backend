<?php

namespace App\Services;

use App\Mail\PurchaseConfirmationMail;
use DateTimeImmutable;
use Google\Cloud\Core\Exception\AbortedException;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\DocumentReference;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

class PurchaseEmailProcessorService
{
    private const MAX_TRANSACTION_ATTEMPTS = 8;

    private const MAX_PREPARATION_ATTEMPTS = 3;

    public function __construct(
        private FirestoreClient $firestore
    ) {
    }

    /**
     * Procesar una confirmacion de compra pendiente.
     */
    public function process(
        string $emailId,
        ?string $expectedRecipient = null,
        ?DateTimeImmutable $notBefore = null
    ): array {
        if (preg_match('/^[a-f0-9]{64}$/D', $emailId) !== 1) {
            throw new RuntimeException(
                'El identificador del correo no es valido.'
            );
        }

        if (
            config('bluepass.purchase_emails_enabled', false) !== true
        ) {
            return [
                'emailId' => $emailId,
                'status' => 'disabled',
                'message' => 'El envio de correos no esta habilitado.',
            ];
        }

        $mailer = config('mail.default');

        if (
            !is_string($mailer) ||
            !in_array($mailer, ['smtp', 'array'], true) ||
            ($mailer === 'array' && !app()->environment('testing'))
        ) {
            return [
                'emailId' => $emailId,
                'status' => 'disabled',
                'message' => 'No existe un proveedor de correo habilitado.',
            ];
        }

        $document = $this->firestore
            ->collection('purchaseEmailOutbox')
            ->document($emailId);

        $claimId = bin2hex(random_bytes(16));

        // Reservar el correo mediante una transaccion.
        $claim = $this->runTransactionWithRetry(
            function (Transaction $transaction) use (
                $document,
                $claimId,
                $expectedRecipient,
                $notBefore,
                $emailId
            ): array {
                $snapshot = $transaction->snapshot($document);

                if (!$snapshot->exists()) {
                    throw new RuntimeException(
                        'El correo pendiente no existe.'
                    );
                }

                $email = $snapshot->data();

                if (!is_array($email)) {
                    throw new RuntimeException(
                        'El registro del correo es invalido.'
                    );
                }

                $status = $email['status'] ?? null;

                // Nunca reenviar mensajes aceptados o inciertos.
                if (
                    in_array(
                        $status,
                        ['accepted', 'processing', 'uncertain', 'failed'],
                        true
                    )
                ) {
                    return [
                        'ready' => false,
                        'status' => $status,
                    ];
                }

                if ($status !== 'pending') {
                    throw new RuntimeException(
                        'El estado del correo no es valido.'
                    );
                }

                if (
                    ($email['type'] ?? null) !== 'purchase_confirmation'
                ) {
                    throw new RuntimeException(
                        'El tipo de correo no es valido.'
                    );
                }

                $orderId = $email['orderId'] ?? null;
                $userId = $email['userId'] ?? null;
                $recipientEmail = $email['recipientEmail'] ?? null;
                $recipientName = $email['recipientName'] ?? null;
                $ticketCount = $email['ticketCount'] ?? null;
                $attempts = $email['attempts'] ?? null;

                if (
                    !$this->validId($orderId) ||
                    !$this->validId($userId) ||
                    !is_string($recipientEmail) ||
                    strlen($recipientEmail) > 254 ||
                    filter_var(
                        $recipientEmail,
                        FILTER_VALIDATE_EMAIL
                    ) === false ||
                    !is_string($recipientName) ||
                    mb_strlen($recipientName) > 150 ||
                    !is_int($ticketCount) ||
                    $ticketCount < 1 ||
                    !is_int($attempts) ||
                    $attempts < 0
                ) {
                    throw new RuntimeException(
                        'Los datos del correo son invalidos.'
                    );
                }

                $expectedId = hash(
                    'sha256',
                    'purchase_confirmation:' . $orderId
                );

                if (!hash_equals($expectedId, $emailId)) {
                    throw new RuntimeException(
                        'El identificador no coincide con el pedido.'
                    );
                }

                // Limitar los destinatarios durante las pruebas.
                if (
                    $expectedRecipient !== null &&
                    $recipientEmail !== $expectedRecipient
                ) {
                    return [
                        'ready' => false,
                        'status' => 'excluded',
                    ];
                }

                // No procesar correos anteriores a la activacion.
                if ($notBefore !== null) {
                    $createdAt = $email['createdAt'] ?? null;

                    if (
                        !$createdAt instanceof Timestamp ||
                        $createdAt->get() < $notBefore
                    ) {
                        return [
                            'ready' => false,
                            'status' => 'excluded',
                        ];
                    }
                }

                $nextAttemptAt = $email['nextAttemptAt'] ?? null;

                if (
                    $nextAttemptAt !== null &&
                    !$nextAttemptAt instanceof Timestamp
                ) {
                    throw new RuntimeException(
                        'La fecha de reintento no es valida.'
                    );
                }

                if (
                    $nextAttemptAt instanceof Timestamp &&
                    $nextAttemptAt->get() > new DateTimeImmutable()
                ) {
                    return [
                        'ready' => false,
                        'status' => 'deferred',
                    ];
                }

                if ($attempts >= self::MAX_PREPARATION_ATTEMPTS) {
                    $transaction->update(
                        $document,
                        [
                            [
                                'path' => 'status',
                                'value' => 'failed',
                            ],
                            [
                                'path' => 'lastErrorCode',
                                'value' => 'preparation_attempts_exhausted',
                            ],
                            [
                                'path' => 'updatedAt',
                                'value' => new Timestamp(
                                    new DateTimeImmutable()
                                ),
                            ],
                            [
                                'path' => 'nextAttemptAt',
                                'value' => null,
                            ],
                        ]
                    );

                    return [
                        'ready' => false,
                        'status' => 'failed',
                    ];
                }

                $orderDocument = $this->firestore
                    ->collection('orders')
                    ->document($orderId);

                $orderSnapshot = $transaction->snapshot(
                    $orderDocument
                );

                if (!$orderSnapshot->exists()) {
                    throw new RuntimeException(
                        'El pedido asociado no existe.'
                    );
                }

                $order = $orderSnapshot->data();

                if (
                    !is_array($order) ||
                    ($order['status'] ?? null) !== 'paid' ||
                    ($order['userId'] ?? null) !== $userId
                ) {
                    throw new RuntimeException(
                        'El pedido no esta confirmado.'
                    );
                }

                $ticketIds = $order['issuedTicketIds'] ?? null;

                if (
                    !is_array($ticketIds) ||
                    count($ticketIds) !== $ticketCount ||
                    $ticketIds === []
                ) {
                    throw new RuntimeException(
                        'El pedido no tiene los boletos esperados.'
                    );
                }

                foreach ($ticketIds as $ticketId) {
                    if (!$this->validId($ticketId)) {
                        throw new RuntimeException(
                            'El pedido contiene boletos invalidos.'
                        );
                    }
                }

                if (
                    count(array_unique($ticketIds)) !== count($ticketIds)
                ) {
                    throw new RuntimeException(
                        'El pedido contiene boletos duplicados.'
                    );
                }

                $buyer = $order['buyer'] ?? null;

                if (
                    !is_array($buyer) ||
                    ($buyer['id'] ?? null) !== $userId ||
                    ($buyer['email'] ?? null) !== $recipientEmail
                ) {
                    throw new RuntimeException(
                        'El destinatario no coincide con el pedido.'
                    );
                }

                if (
                    ($order['buyerMode'] ?? null) === 'anonymous'
                ) {
                    throw new RuntimeException(
                        'Una compra anonima no admite correo.'
                    );
                }

                $now = new Timestamp(new DateTimeImmutable());

                $transaction->update(
                    $document,
                    [
                        [
                            'path' => 'status',
                            'value' => 'processing',
                        ],
                        [
                            'path' => 'attempts',
                            'value' => $attempts + 1,
                        ],
                        [
                            'path' => 'processingStartedAt',
                            'value' => $now,
                        ],
                        [
                            'path' => 'updatedAt',
                            'value' => $now,
                        ],
                        [
                            'path' => 'claimId',
                            'value' => $claimId,
                        ],
                        [
                            'path' => 'nextAttemptAt',
                            'value' => null,
                        ],
                    ]
                );

                return [
                    'ready' => true,
                    'status' => 'processing',
                    'attempts' => $attempts + 1,
                    'recipientEmail' => $recipientEmail,
                    'recipientName' => $recipientName,
                    'orderId' => $orderId,
                    'ticketCount' => $ticketCount,
                    'guestPurchase' =>
                        ($order['buyerMode'] ?? null) === 'guest',
                    'presentialPurchase' =>
                        ($order['channel'] ?? null) === 'presencial',
                ];
            }
        );

        if ($claim['ready'] !== true) {
            return [
                'emailId' => $emailId,
                'status' => $claim['status'],
                'alreadyProcessed' => true,
            ];
        }

        // Preparar el PDF antes de contactar al proveedor.
        try {
            $pdf = null;

            if ($claim['presentialPurchase']) {
                $pdf = app(
                    PurchaseTicketAttachmentService::class
                )->generate(
                    $claim['orderId'],
                    $claim['recipientEmail']
                );
            }

            $mail = new PurchaseConfirmationMail(
                $claim['recipientName'],
                $claim['orderId'],
                $claim['ticketCount'],
                $pdf,
                $claim['guestPurchase']
            );

        } catch (Throwable $exception) {
            // Es seguro reintentar porque aun no se envio el correo.
            $exhausted = $claim['attempts']
                >= self::MAX_PREPARATION_ATTEMPTS;

            $status = $exhausted ? 'failed' : 'pending';

            $nextAttemptAt = $exhausted
                ? null
                : new Timestamp(
                    (new DateTimeImmutable())->modify(
                        '+' . ($claim['attempts'] * 5) . ' minutes'
                    )
                );

            $this->finish(
                $document,
                $claimId,
                $status,
                'mail_preparation_exception',
                $nextAttemptAt
            );

            return [
                'emailId' => $emailId,
                'status' => $status,
                'message' => $exhausted
                    ? 'Se agotaron los intentos de preparacion.'
                    : 'El correo se reintentara posteriormente.',
            ];
        }

        // Enviar fuera de la transaccion de Firebase.
        try {
            $sent = Mail::to(
                $claim['recipientEmail']
            )->send($mail);

            if (
                $sent === null &&
                !app()->environment('testing')
            ) {
                throw new RuntimeException(
                    'El transporte no confirmo la aceptacion.'
                );
            }

        } catch (Throwable $exception) {
            // No reenviar automaticamente un correo incierto.
            $this->finish(
                $document,
                $claimId,
                'uncertain',
                'mail_send_exception'
            );

            return [
                'emailId' => $emailId,
                'status' => 'uncertain',
                'message' => 'El resultado del envio requiere revision.',
            ];
        }

        // El transporte acepto el mensaje.
        $this->finish(
            $document,
            $claimId,
            'accepted',
            null
        );

        return [
            'emailId' => $emailId,
            'status' => 'accepted',
            'message' => 'El correo fue aceptado para envio.',
        ];
    }

    /**
     * Reintentar conflictos temporales de Firestore.
     */
    private function runTransactionWithRetry(
        callable $callback
    ): mixed {
        for (
            $attempt = 1;
            $attempt <= self::MAX_TRANSACTION_ATTEMPTS;
            $attempt++
        ) {
            try {
                return \App\Services\FirestoreProtectedTransactionRunner::run($this->firestore,
                    $callback
                );
            } catch (AbortedException $exception) {
                if (
                    $attempt === self::MAX_TRANSACTION_ATTEMPTS
                ) {
                    throw $exception;
                }

                $delay = min(
                    150000 * (2 ** ($attempt - 1)),
                    2000000
                );

                usleep(
                    $delay + random_int(0, 100000)
                );
            }
        }

        throw new RuntimeException(
            'No fue posible completar la transaccion.'
        );
    }

    /**
     * Guardar el resultado del intento autorizado.
     */
    private function finish(
        DocumentReference $document,
        string $claimId,
        string $status,
        ?string $errorCode,
        ?Timestamp $nextAttemptAt = null
    ): void {
        $this->runTransactionWithRetry(
            function (Transaction $transaction) use (
                $document,
                $claimId,
                $status,
                $errorCode,
                $nextAttemptAt
            ): void {
                $snapshot = $transaction->snapshot($document);

                if (!$snapshot->exists()) {
                    throw new RuntimeException(
                        'El registro del correo ya no existe.'
                    );
                }

                $data = $snapshot->data();

                if (
                    !is_array($data) ||
                    ($data['status'] ?? null) !== 'processing' ||
                    ($data['claimId'] ?? null) !== $claimId
                ) {
                    throw new RuntimeException(
                        'El intento de envio ya no es valido.'
                    );
                }

                $timestamp = new Timestamp(
                    new DateTimeImmutable()
                );

                $updates = [
                    [
                        'path' => 'status',
                        'value' => $status,
                    ],
                    [
                        'path' => 'updatedAt',
                        'value' => $timestamp,
                    ],
                    [
                        'path' => 'lastErrorCode',
                        'value' => $errorCode,
                    ],
                    [
                        'path' => 'nextAttemptAt',
                        'value' => $nextAttemptAt,
                    ],
                ];

                if ($status === 'accepted') {
                    $updates[] = [
                        'path' => 'acceptedAt',
                        'value' => $timestamp,
                    ];
                }

                $transaction->update(
                    $document,
                    $updates
                );
            }
        );
    }

    /**
     * Validar identificadores de Firestore.
     */
    private function validId(mixed $value): bool
    {
        return is_string($value) &&
            preg_match(
                '/^[A-Za-z0-9_-]{1,128}$/D',
                $value
            ) === 1;
    }
}