<?php

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;

class PresentialPaymentService
{
    public function __construct(
        private FirestoreTransactionService $transactions
    ) {
    }

    public static function ensureEnabled(): void
    {
        PresentialSalesEnvironment::ensureEnabled();
    }

    public static function sellerAllowed(array $seller): bool
    {
        return ($seller['presentialPaymentsAllowed'] ?? true) === true;
    }

    public static function eventSettings(array $event): array
    {
        $settings = $event['presentialSales'] ?? [];

        if (!is_array($settings)) {
            return [
                'enabled' => false,
                'cash' => false,
                'externalTerminal' => false,
            ];
        }

        return [
            'enabled' => ($settings['enabled'] ?? true) === true,
            'cash' => ($settings['cash'] ?? true) === true,
            'externalTerminal' =>
                ($settings['externalTerminal'] ?? false) === true,
        ];
    }

    public function settings(
        FirestoreClient $firestore,
        string $sellerId,
        string $eventId,
        ?array $input = null
    ): array {
        self::ensureEnabled();

        $this->requireId($sellerId);
        $this->requireId($eventId);

        if ($input !== null) {
            $this->validateSettings($input);
        }

        return $this->transactions->run(
            $firestore,
            function (Transaction $transaction) use (
                $firestore,
                $sellerId,
                $eventId,
                $input
            ): array {
                $seller = $this->profile(
                    $transaction,
                    $firestore,
                    $sellerId,
                    'seller'
                );

                $eventRef = $firestore
                    ->collection('events')
                    ->document($eventId);

                $event = $this->read(
                    $transaction,
                    $eventRef,
                    'El evento no existe.'
                );

                if (($event['sellerId'] ?? null) !== $sellerId) {
                    throw new DomainException(
                        'El evento no existe.',
                        404
                    );
                }

                $allowed = self::sellerAllowed($seller);

                $current = self::eventSettings($event);

                if ($input === null) {
                    return [
                        'eventId' => $eventId,
                        'sellerAllowed' => $allowed,
                        'settings' => $current,
                        'effectiveEnabled' =>
                            $allowed && $current['enabled'],
                        'simulation' => PresentialSalesEnvironment::isSimulation(),
                    ];
                }

                if (!$allowed) {
                    throw new DomainException(
                        'El vendedor no tiene permiso para configurar cobros.',
                        403
                    );
                }

                $next = [
                    'enabled' => $input['enabled'],
                    'cash' => $input['cash'],
                    'externalTerminal' => $input['externalTerminal'],
                ];

                $changed = $current !== $next;

                if ($changed) {
                    $now = new Timestamp(
                        new DateTimeImmutable()
                    );

                    $transaction->update(
                        $eventRef,
                        [
                            [
                                'path' => 'presentialSales',
                                'value' => $next,
                            ],
                            [
                                'path' => 'updatedAt',
                                'value' => $now,
                            ],
                        ]
                    );

                    $transaction->create(
                        $firestore
                            ->collection('audit_logs')
                            ->newDocument(),
                        [
                            'action' => 'presential_settings_updated',
                            'result' => 'success',
                            'schemaVersion' => 1,
                            'resourceType' => 'events',
                            'resourceId' => $eventId,
                            'actorId' => $sellerId,
                            'actorRole' => 'seller',
                            'sellerId' => $sellerId,
                            'eventId' => $eventId,
                            'previousSettings' => $current,
                            'newSettings' => $next,
                            'changedFields' => ['presentialSales'],
                            'simulation' => PresentialSalesEnvironment::isSimulation(),
                            'createdAt' => $now,
                        ]
                    );
                }

                return [
                    'message' => 'Configuracion actualizada.',
                    'eventId' => $eventId,
                    'sellerAllowed' => $allowed,
                    'settings' => $next,
                    'effectiveEnabled' =>
                        $allowed && $next['enabled'],
                    'changed' => $changed,
                    'simulation' => PresentialSalesEnvironment::isSimulation(),
                ];
            }
        );
    }

    public function setSellerPermission(
        FirestoreClient $firestore,
        string $adminId,
        string $sellerId,
        bool $allowed
    ): array {
        self::ensureEnabled();

        $this->requireId($adminId);
        $this->requireId($sellerId);

        return $this->transactions->run(
            $firestore,
            function (Transaction $transaction) use (
                $firestore,
                $adminId,
                $sellerId,
                $allowed
            ): array {
                $this->profile(
                    $transaction,
                    $firestore,
                    $adminId,
                    'admin'
                );

                $sellerRef = $firestore
                    ->collection('users')
                    ->document($sellerId);

                $seller = $this->read(
                    $transaction,
                    $sellerRef,
                    'El vendedor no existe.'
                );

                if (
                    ($seller['role'] ?? null) !== 'seller' ||
                    ($seller['authSubject'] ?? null) !== $sellerId
                ) {
                    throw new DomainException(
                        'El vendedor no existe.',
                        404
                    );
                }

                $previous = self::sellerAllowed($seller);
                $changed = $previous !== $allowed;

                if ($changed) {
                    $now = new Timestamp(
                        new DateTimeImmutable()
                    );

                    $transaction->update(
                        $sellerRef,
                        [
                            [
                                'path' => 'presentialPaymentsAllowed',
                                'value' => $allowed,
                            ],
                            [
                                'path' => 'updatedAt',
                                'value' => $now,
                            ],
                        ]
                    );

                    $transaction->create(
                        $firestore
                            ->collection('audit_logs')
                            ->newDocument(),
                        [
                            'action' => 'presential_permission_updated',
                            'result' => 'success',
                            'schemaVersion' => 1,
                            'resourceType' => 'users',
                            'resourceId' => $sellerId,
                            'actorId' => $adminId,
                            'actorRole' => 'admin',
                            'sellerId' => $sellerId,
                            'previousAllowed' => $previous,
                            'newAllowed' => $allowed,
                            'changedFields' => [
                                'presentialPaymentsAllowed',
                            ],
                            'simulation' => PresentialSalesEnvironment::isSimulation(),
                            'createdAt' => $now,
                        ]
                    );
                }

                return [
                    'message' => 'Permiso actualizado.',
                    'sellerId' => $sellerId,
                    'presentialPaymentsAllowed' => $allowed,
                    'changed' => $changed,
                    'simulation' => PresentialSalesEnvironment::isSimulation(),
                ];
            }
        );
    }

    public function confirm(
        string $sellerId,
        string $eventId,
        string $orderId,
        array $input,
        MultiTicketIssuanceService $issuer
    ): array {
        self::ensureEnabled();

        $this->requireId($sellerId);
        $this->requireId($eventId);
        $this->requireId($orderId);

        $this->validatePayment($input);

        $method = $input['paymentMethod'];

        $externalReference = $method === 'external_terminal'
            ? strtoupper(trim($input['externalReference']))
            : null;

        // Generar referencias estables para evitar duplicados.
        $reference = $method === 'cash'
            ? 'presential-cash-' . hash('sha256', $orderId)
            : 'presential-terminal-' . hash(
                'sha256',
                $sellerId . ':' . $externalReference
            );

        $result = $issuer->issueForVerifiedPayment(
            $orderId,
            $reference,
            [
                'sellerId' => $sellerId,
                'eventId' => $eventId,
                'method' => $method,
                'amountReceived' => $input['amountReceived'],
                'currency' => $input['currency'],
                'externalReference' => $externalReference,
            ]
        );

        $result['paymentMethod'] = $method;
        $result['verificationType'] = 'operator_confirmation';
        $result['simulation'] = PresentialSalesEnvironment::isSimulation();

        return $result;
    }

    /**
     * Comprobar el cobro dentro de la misma transaccion
     * que confirma el inventario y emite los boletos.
     */
    public function authorize(
        Transaction $transaction,
        FirestoreClient $firestore,
        string $orderId,
        array $order,
        string $paymentReference,
        array $context
    ): array {
        self::ensureEnabled();

        $sellerId = $context['sellerId'] ?? null;
        $eventId = $context['eventId'] ?? null;
        $method = $context['method'] ?? null;
        $received = $context['amountReceived'] ?? null;
        $currency = $context['currency'] ?? null;
        $externalReference = $context['externalReference'] ?? null;

        $this->requireId($sellerId);
        $this->requireId($eventId);
        $this->requireId($orderId);

        $input = [
            'paymentMethod' => $method,
            'amountReceived' => $received,
            'currency' => $currency,
        ];

        if ($method === 'external_terminal') {
            $input['externalReference'] = $externalReference;
        }

        $this->validatePayment($input);

        $expectedReference = $method === 'cash'
            ? 'presential-cash-' . hash('sha256', $orderId)
            : 'presential-terminal-' . hash(
                'sha256',
                $sellerId . ':' .
                    strtoupper(trim($externalReference))
            );

        if ($expectedReference !== $paymentReference) {
            throw new DomainException(
                'Referencia de cobro invalida.',
                409
            );
        }

        $seller = $this->profile(
            $transaction,
            $firestore,
            $sellerId,
            'seller'
        );

        if (!self::sellerAllowed($seller)) {
            throw new DomainException(
                'El vendedor no tiene permiso para registrar cobros.',
                403
            );
        }

        if (
            ($order['sellerId'] ?? null) !== $sellerId ||
            ($order['createdBy'] ?? null) !== $sellerId ||
            ($order['eventId'] ?? null) !== $eventId ||
            ($order['channel'] ?? null) !== 'presencial'
        ) {
            throw new DomainException(
                'El pedido presencial no existe.',
                404
            );
        }

        $eventRef = $firestore
            ->collection('events')
            ->document($eventId);

        $event = $this->read(
            $transaction,
            $eventRef,
            'El evento no existe.'
        );

        if (($event['sellerId'] ?? null) !== $sellerId) {
            throw new DomainException(
                'El evento no existe.',
                404
            );
        }

        $settings = self::eventSettings($event);

        if (
            !$settings['enabled'] ||
            ($method === 'cash' && !$settings['cash']) ||
            (
                $method === 'external_terminal' &&
                !$settings['externalTerminal']
            )
        ) {
            throw new DomainException(
                'La modalidad de cobro no esta habilitada.',
                409
            );
        }

        $total = $order['total'] ?? null;

        if (
            !is_int($total) ||
            $total <= 0 ||
            ($order['currency'] ?? null) !== 'MXN' ||
            $currency !== 'MXN'
        ) {
            throw new DomainException(
                'El importe del pedido no es valido.',
                409
            );
        }

        if ($received < $total) {
            throw new DomainException(
                'El importe recibido es insuficiente.',
                422
            );
        }

        if (
            $method === 'external_terminal' &&
            $received !== $total
        ) {
            throw new DomainException(
                'El importe de la terminal debe coincidir con el total.',
                422
            );
        }

        $paymentRef = $firestore
            ->collection('payments')
            ->document($orderId);

        $auditRef = $firestore
            ->collection('audit_logs')
            ->document(
                hash('sha256', 'presential-payment:' . $orderId)
            );

        $paymentSnapshot = $transaction->snapshot($paymentRef);
        $auditSnapshot = $transaction->snapshot($auditRef);

        $payment = [
            'orderId' => $orderId,
            'eventId' => $eventId,
            'sellerId' => $sellerId,
            'channel' => 'presencial',
            'method' => $method,
            'provider' => 'manual',
            'verificationType' => 'operator_confirmation',
            'paymentReference' => $paymentReference,
            'externalReference' => $externalReference,
            'amount' => $total,
            'amountReceived' => $received,
            'change' => $received - $total,
            'currency' => 'MXN',
            'status' => 'approved',
            'confirmedBy' => $sellerId,
            'simulation' => PresentialSalesEnvironment::isSimulation(),
        ];

        // Comprobar que una solicitud repetida corresponde
        // exactamente al cobro previamente registrado.
        if (($order['status'] ?? null) === 'paid') {
            if (
                !$paymentSnapshot->exists() ||
                !$auditSnapshot->exists() ||
                ($order['paymentReference'] ?? null) !== $paymentReference
            ) {
                throw new DomainException(
                    'El pedido ya fue procesado con otros datos.',
                    409
                );
            }

            $saved = $paymentSnapshot->data();

            foreach ($payment as $key => $value) {
                if (
                    !array_key_exists($key, $saved) ||
                    $saved[$key] !== $value
                ) {
                    throw new DomainException(
                        'El cobro ya fue registrado con otros datos.',
                        409
                    );
                }
            }

            return [
                'alreadyConfirmed' => true,
                'payment' => $payment,
            ];
        }

        if (($order['status'] ?? null) !== 'pending') {
            throw new DomainException(
                'El pedido no esta pendiente.',
                409
            );
        }

        if ($paymentSnapshot->exists() || $auditSnapshot->exists()) {
            throw new DomainException(
                'Existen registros de cobro inconsistentes.',
                409
            );
        }

        $now = new DateTimeImmutable();

        $eventStart = $this->date(
            $event['date'] ?? null
        );

        if (
            ($event['status'] ?? null) !== 'published' ||
            $eventStart === null ||
            $now >= $eventStart
        ) {
            throw new DomainException(
                'El evento no esta disponible para venta.',
                409
            );
        }

        $buyerId = $order['userId'] ?? null;
        $reservationId = $order['reservationId'] ?? null;

        $this->requireId($buyerId);
        $this->requireId($reservationId);

        $buyerMode = $order['buyerMode'] ?? 'registered';

        if ($buyerMode === PresentialBuyerService::REGISTERED) {
            if (PresentialBuyerService::isInternalId($buyerId)) {
                throw new DomainException(
                    'Comprador no autorizado.',
                    409
                );
            }

            $this->profile(
                $transaction,
                $firestore,
                $buyerId,
                'customer'
            );
        } else {
            if (!PresentialSalesEnvironment::guestSalesEnabled()) {
                throw new DomainException(
                    'La modalidad de comprador aun no esta habilitada.',
                    503
                );
            }

            $buyerService = new PresentialBuyerService();

            if (!$buyerService->validUnassignedOrder($order, $orderId)) {
                throw new DomainException(
                    'Los datos del comprador no son validos.',
                    409
                );
            }
        }

        $reservation = $this->read(
            $transaction,
            $eventRef
                ->collection('reservations')
                ->document($reservationId),
            'La reserva no existe.'
        );

        $orderExpiration = $this->date(
            $order['expiresAt'] ?? null
        );

        $reservationExpiration = $this->date(
            $reservation['expiresAt'] ?? null
        );

        if (
            ($reservation['status'] ?? null) !== 'active' ||
            ($reservation['sellerId'] ?? null) !== $sellerId ||
            ($reservation['channel'] ?? null) !== 'presencial' ||
            ($reservation['orderId'] ?? null) !== $orderId ||
            ($reservation['userId'] ?? null) !== $buyerId ||
            ($reservation['buyerMode'] ?? 'registered') !== $buyerMode ||
            ($reservation['eventId'] ?? null) !== $eventId ||
            $orderExpiration === null ||
            $reservationExpiration === null ||
            $orderExpiration != $reservationExpiration ||
            $now >= $reservationExpiration
        ) {
            throw new DomainException(
                'La reserva no es valida o ya vencio.',
                409
            );
        }

        return [
            'alreadyConfirmed' => false,
            'payment' => $payment,
            'paymentRef' => $paymentRef,
            'auditRef' => $auditRef,
        ];
    }

    /**
     * Registrar el cobro una vez terminadas todas las
     * lecturas de la transaccion de emision.
     */
    public function persist(
        Transaction $transaction,
        array $authorized,
        Timestamp $timestamp
    ): void {
        self::ensureEnabled();

        if ($authorized['alreadyConfirmed'] === true) {
            return;
        }

        $payment = $authorized['payment'];

        $payment['confirmedAt'] = $timestamp;
        $payment['createdAt'] = $timestamp;
        $payment['updatedAt'] = $timestamp;

        $transaction->create(
            $authorized['paymentRef'],
            $payment
        );

        $transaction->create(
            $authorized['auditRef'],
            [
                'action' => 'presential_payment_confirmed',
                'result' => 'success',
                'schemaVersion' => 1,
                'resourceType' => 'payments',
                'resourceId' => $payment['orderId'],
                'orderId' => $payment['orderId'],
                'eventId' => $payment['eventId'],
                'sellerId' => $payment['sellerId'],
                'actorId' => $payment['confirmedBy'],
                'actorRole' => 'seller',
                'channel' => 'presencial',
                'method' => $payment['method'],
                'amount' => $payment['amount'],
                'currency' => 'MXN',
                'verificationType' => 'operator_confirmation',
                'newStatus' => 'approved',
                'simulation' => PresentialSalesEnvironment::isSimulation(),
                'createdAt' => $timestamp,
            ]
        );
    }

    private function validateSettings(array $input): void
    {
        $keys = [
            'enabled',
            'cash',
            'externalTerminal',
        ];

        if (
            count($input) !== count($keys) ||
            array_diff(array_keys($input), $keys) !== []
        ) {
            throw new DomainException(
                'Configuracion invalida.',
                422
            );
        }

        foreach ($keys as $key) {
            if (!is_bool($input[$key] ?? null)) {
                throw new DomainException(
                    'La configuracion requiere valores booleanos.',
                    422
                );
            }
        }

        if (
            $input['enabled'] &&
            !$input['cash'] &&
            !$input['externalTerminal']
        ) {
            throw new DomainException(
                'Debes habilitar al menos una modalidad de cobro.',
                422
            );
        }
    }

    private function validatePayment(array $input): void
    {
        $method = $input['paymentMethod'] ?? null;

        $allowed = [
            'paymentMethod',
            'amountReceived',
            'currency',
        ];

        if ($method === 'external_terminal') {
            $allowed[] = 'externalReference';
        }

        if (
            count($input) !== count($allowed) ||
            array_diff(array_keys($input), $allowed) !== [] ||
            !in_array(
                $method,
                ['cash', 'external_terminal'],
                true
            ) ||
            !is_int($input['amountReceived'] ?? null) ||
            $input['amountReceived'] <= 0 ||
            $input['amountReceived'] > 1000000000 ||
            ($input['currency'] ?? null) !== 'MXN'
        ) {
            throw new DomainException(
                'Los datos del cobro no son validos.',
                422
            );
        }

        if ($method === 'external_terminal') {
            $reference = $input['externalReference'] ?? null;

            if (
                !is_string($reference) ||
                preg_match(
                    '/\A[A-Za-z0-9._-]{8,100}\z/',
                    trim($reference)
                ) !== 1
            ) {
                throw new DomainException(
                    'La referencia de la terminal no es valida.',
                    422
                );
            }
        }
    }

    private function profile(
        Transaction $transaction,
        FirestoreClient $firestore,
        string $id,
        string $role
    ): array {
        $profile = $this->read(
            $transaction,
            $firestore
                ->collection('users')
                ->document($id),
            'Usuario no autorizado.',
            403
        );

        if (
            ($profile['authSubject'] ?? null) !== $id ||
            ($profile['role'] ?? null) !== $role ||
            ($profile['status'] ?? null) !== 'active'
        ) {
            throw new DomainException(
                'Usuario no autorizado.',
                403
            );
        }

        return $profile;
    }

    private function read(
        Transaction $transaction,
        $reference,
        string $message,
        int $code = 404
    ): array {
        $snapshot = $transaction->snapshot($reference);

        if (!$snapshot->exists()) {
            throw new DomainException($message, $code);
        }

        $data = $snapshot->data();

        if (!is_array($data)) {
            throw new DomainException(
                'Registro inconsistente.',
                409
            );
        }

        return $data;
    }

    private function requireId(mixed $value): void
    {
        if (
            !is_string($value) ||
            preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $value
            ) !== 1
        ) {
            throw new DomainException(
                'Identificador invalido.',
                422
            );
        }
    }

    private function date(mixed $value): ?DateTimeImmutable
    {
        if ($value instanceof Timestamp) {
            $value = $value->get();
        }

        return $value instanceof DateTimeInterface
            ? DateTimeImmutable::createFromInterface($value)
            : null;
    }
}
