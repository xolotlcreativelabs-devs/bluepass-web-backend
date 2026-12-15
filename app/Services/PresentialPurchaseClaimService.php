<?php

namespace App\Services;

use DateTimeImmutable;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use InvalidArgumentException;
use RuntimeException;

class PresentialPurchaseClaimService
{
    private const MAX_ORDERS = 20;

    public function __construct(
        private FirestoreClient $firestore,
        private FirestoreTransactionService $transactions,
        private PresentialBuyerService $buyers,
        private TicketIdGenerator $idGenerator,
        private PurchaseNotificationService $notifications
    ) {
    }

    /**
     * Buscar compras pendientes de asociar al correo verificado.
     */
    public function claimForVerifiedEmail(
        string $uid,
        string $verifiedEmail
    ): array {
        if (
            !PresentialSalesEnvironment::purchaseRecoveryEnabled() ||
            !$this->validId($uid) ||
            PresentialBuyerService::isInternalId($uid)
        ) {
            return [
                'claimedOrders' => 0,
                'claimedTickets' => 0,
            ];
        }

        try {
            $email = $this->buyers->normalizeEmail($verifiedEmail);
        } catch (InvalidArgumentException) {
            return [
                'claimedOrders' => 0,
                'claimedTickets' => 0,
            ];
        }

        $orders = $this->firestore
            ->collection('orders')
            ->where('guestClaimEmail', '=', $email)
            ->limit(self::MAX_ORDERS)
            ->documents();

        $claimedOrders = 0;
        $claimedTickets = 0;

        foreach ($orders as $snapshot) {
            if (!$snapshot->exists()) {
                continue;
            }

            $count = $this->claimOrder(
                $uid,
                $email,
                $snapshot->id()
            );

            if ($count > 0) {
                $claimedOrders++;
                $claimedTickets += $count;
            }
        }

        return [
            'claimedOrders' => $claimedOrders,
            'claimedTickets' => $claimedTickets,
        ];
    }

    /**
     * Asociar el pedido y todos sus boletos en una transaccion.
     */
    public function claimAnonymous(
        string $uid,
        string $orderId,
        string $code
    ): int {
        if (
            !PresentialSalesEnvironment::purchaseRecoveryEnabled() ||
            !$this->validId($uid) ||
            !$this->validId($orderId) ||
            PresentialBuyerService::isInternalId($uid) ||
            (new PresentialClaimCodeService())->normalize($code) === null
        ) {
            return 0;
        }

        return $this->claimOrder(
            $uid,
            '',
            $orderId,
            $code
        );
    }

    private function claimOrder(
        string $uid,
        string $email,
        string $orderId,
        ?string $privateCode = null
    ): int {
        return $this->transactions->run(
            $this->firestore,
            function (Transaction $transaction) use (
                $uid,
                $email,
                $orderId,
                $privateCode
            ): int {
                $userRef = $this->firestore
                    ->collection('users')
                    ->document($uid);

                $orderRef = $this->firestore
                    ->collection('orders')
                    ->document($orderId);

                $snapshots = (new FirestoreBatchReadService())
                    ->transaction($transaction, [
                        'user' => $userRef,
                        'order' => $orderRef,
                    ]);

                $userSnapshot = $snapshots['user'];
                $orderSnapshot = $snapshots['order'];

                if (
                    !$userSnapshot->exists() ||
                    !$orderSnapshot->exists()
                ) {
                    return 0;
                }

                $user = $userSnapshot->data();
                $order = $orderSnapshot->data();

                if (
                    ($user['authSubject'] ?? null) !== $uid ||
                    ($user['role'] ?? null) !== 'customer' ||
                    ($user['status'] ?? null) !== 'active'
                ) {
                    return 0;
                }

                if (
                    ($order['channel'] ?? null) !== 'presencial' ||
                    ($order['status'] ?? null) !== 'paid' ||
                    !$this->buyers->validUnassignedOrder(
                        $order,
                        $orderId
                    )
                ) {
                    return 0;
                }

                $claimMethod = 'verified_email';

                if ($privateCode !== null) {
                    $claimCodes = new PresentialClaimCodeService();

                    if (
                        ($order['buyerMode'] ?? null) !== 'anonymous' ||
                        !$claimCodes->verify(
                            $privateCode,
                            $order['claimCodeHash'] ?? null
                        )
                    ) {
                        return 0;
                    }

                    $claimMethod = 'private_code';
                } else {
                    if (
                        ($order['buyerMode'] ?? null) !== 'guest' ||
                        ($order['guestClaimEmail'] ?? null) !== $email ||
                        ($order['guestEmailNormalized'] ?? null) !== $email ||
                        ($order['buyer']['email'] ?? null) !== $email
                    ) {
                        return 0;
                    }
                }

                $oldUid = $order['userId'];

                $eventId = $order['eventId'] ?? null;
                $reservationId = $order['reservationId'] ?? null;
                $paymentReference = $order['paymentReference'] ?? null;
                $quantity = $order['quantity'] ?? null;
                $ticketIds = $order['issuedTicketIds'] ?? null;

                if (
                    !$this->validId($eventId) ||
                    !$this->validId($reservationId) ||
                    !is_string($paymentReference) ||
                    preg_match(
                        '/\A[A-Za-z0-9._-]{8,128}\z/',
                        $paymentReference
                    ) !== 1 ||
                    !is_int($quantity) ||
                    $quantity < 1 ||
                    $quantity > 10 ||
                    !is_array($ticketIds) ||
                    $ticketIds !== $this->idGenerator
                        ->generateForOrder($orderId, $quantity)
                ) {
                    throw new RuntimeException(
                        'El pedido contiene referencias inconsistentes.'
                    );
                }

                $payment = $this->read(
                    $transaction,
                    $this->firestore
                        ->collection('payments')
                        ->document($orderId)
                );

                $reference = $this->read(
                    $transaction,
                    $this->firestore
                        ->collection('paymentReferences')
                        ->document(
                            hash('sha256', $paymentReference)
                        )
                );

                if (
                    ($payment['status'] ?? null) !== 'approved' ||
                    ($payment['orderId'] ?? null) !== $orderId ||
                    ($payment['eventId'] ?? null) !== $eventId ||
                    ($payment['sellerId'] ?? null) !==
                        ($order['sellerId'] ?? null) ||
                    ($payment['channel'] ?? null) !== 'presencial' ||
                    ($payment['amount'] ?? null) !==
                        ($order['total'] ?? null) ||
                    ($payment['paymentReference'] ?? null) !==
                        $paymentReference ||
                    ($reference['orderId'] ?? null) !== $orderId ||
                    ($reference['paymentReference'] ?? null) !==
                        $paymentReference
                ) {
                    throw new RuntimeException(
                        'El pedido no contiene un cobro valido.'
                    );
                }

                $reservationRef = $this->firestore
                    ->collection('events')
                    ->document($eventId)
                    ->collection('reservations')
                    ->document($reservationId);

                $reservation = $this->read(
                    $transaction,
                    $reservationRef
                );

                if (
                    ($reservation['status'] ?? null) !== 'confirmed' ||
                    ($reservation['orderId'] ?? null) !== $orderId ||
                    ($reservation['eventId'] ?? null) !== $eventId ||
                    ($reservation['userId'] ?? null) !== $oldUid
                ) {
                    throw new RuntimeException(
                        'La reserva no coincide con el pedido.'
                    );
                }

                $ticketRefs = [];

                foreach ($ticketIds as $index => $ticketId) {
                    $ticketRef = $this->firestore
                        ->collection('tickets')
                        ->document($ticketId);

                    $ticket = $this->read(
                        $transaction,
                        $ticketRef
                    );

                    if (
                        ($ticket['orderId'] ?? null) !== $orderId ||
                        ($ticket['eventId'] ?? null) !== $eventId ||
                        ($ticket['userId'] ?? null) !== $oldUid ||
                        ($ticket['position'] ?? null) !== $index + 1 ||
                        !in_array(
                            $ticket['status'] ?? null,
                            ['valid', 'used', 'cancelled'],
                            true
                        )
                    ) {
                        throw new RuntimeException(
                            'El boleto no coincide con el pedido.'
                        );
                    }

                    $ticketRefs[] = $ticketRef;
                }

                $notificationRef = $this->firestore
                    ->collection('notifications')
                    ->document(
                        hash(
                            'sha256',
                            'purchase_confirmed:' . $orderId
                        )
                    );

                $notificationSnapshot = $transaction
                    ->snapshot($notificationRef);

                $outboxRef = $this->firestore
                    ->collection('purchaseEmailOutbox')
                    ->document(
                        hash(
                            'sha256',
                            'purchase_confirmation:' . $orderId
                        )
                    );

                $outboxSnapshot = $transaction
                    ->snapshot($outboxRef);

                $auditRef = $this->firestore
                    ->collection('audit_logs')
                    ->document(
                        hash(
                            'sha256',
                            'presential-claimed:' . $orderId
                        )
                    );

                $auditSnapshot = $transaction
                    ->snapshot($auditRef);

                if (
                    $auditSnapshot->exists() ||
                    $notificationSnapshot->exists()
                ) {
                    throw new RuntimeException(
                        'La compra contiene registros de vinculacion inconsistentes.'
                    );
                }

                if ($outboxSnapshot->exists()) {
                    $outbox = $outboxSnapshot->data();

                    if (
                        ($outbox['orderId'] ?? null) !== $orderId ||
                        ($outbox['userId'] ?? null) !== $oldUid ||
                        ($outbox['recipientEmail'] ?? null) !== $email
                    ) {
                        throw new RuntimeException(
                            'El destinatario del correo es inconsistente.'
                        );
                    }
                }

                // Todas las lecturas terminaron antes de escribir.
                $timestamp = new Timestamp(
                    new DateTimeImmutable()
                );

                $transaction->update($orderRef, [
                    [
                        'path' => 'userId',
                        'value' => $uid,
                    ],
                    [
                        'path' => 'buyer.id',
                        'value' => $uid,
                    ],
                    [
                        'path' => 'guestClaimEmail',
                        'value' => null,
                    ],
                    [
                        'path' => 'claimedAt',
                        'value' => $timestamp,
                    ],
                    [
                        'path' => 'claimMethod',
                        'value' => $claimMethod,
                    ],
                    [
                        'path' => 'claimCodeHash',
                        'value' => null,
                    ],
                    [
                        'path' => 'claimCodeEncrypted',
                        'value' => null,
                    ],
                    [
                        'path' => 'updatedAt',
                        'value' => $timestamp,
                    ],
                ]);

                $transaction->update($reservationRef, [
                    [
                        'path' => 'userId',
                        'value' => $uid,
                    ],
                    [
                        'path' => 'updatedAt',
                        'value' => $timestamp,
                    ],
                ]);

                foreach ($ticketRefs as $ticketRef) {
                    $transaction->update($ticketRef, [
                        [
                            'path' => 'userId',
                            'value' => $uid,
                        ],
                        [
                            'path' => 'updatedAt',
                            'value' => $timestamp,
                        ],
                    ]);
                }

                if ($outboxSnapshot->exists()) {
                    $transaction->update($outboxRef, [
                        [
                            'path' => 'userId',
                            'value' => $uid,
                        ],
                        [
                            'path' => 'updatedAt',
                            'value' => $timestamp,
                        ],
                    ]);
                }

                $this->notifications->createConfirmedPurchase(
                    $transaction,
                    $orderId,
                    $uid,
                    $ticketIds,
                    $timestamp
                );

                $transaction->create($auditRef, [
                    'action' => 'presential_purchase_claimed',
                    'result' => 'success',
                    'schemaVersion' => 1,
                    'resourceType' => 'orders',
                    'resourceId' => $orderId,
                    'actorId' => $uid,
                    'actorRole' => 'customer',
                    'eventId' => $eventId,
                    'sellerId' => $order['sellerId'] ?? null,
                    'claimMethod' => $claimMethod,
                    'ticketCount' => $quantity,
                    'createdAt' => $timestamp,
                ]);

                return $quantity;
            }
        );
    }

    private function read(
        Transaction $transaction,
        $reference
    ): array {
        $snapshot = $transaction->snapshot($reference);

        if (!$snapshot->exists()) {
            throw new RuntimeException(
                'No se encontro un registro asociado.'
            );
        }

        $data = $snapshot->data();

        if (!is_array($data)) {
            throw new RuntimeException(
                'Registro inconsistente.'
            );
        }

        return $data;
    }

    private function validId(mixed $value): bool
    {
        return is_string($value) &&
            preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $value
            ) === 1;
    }
}
