<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FieldPath;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;

class RefundService
{
    private const STATUSES = [
        'requested',
        'approved',
        'rejected',
        'completed',
    ];

    public function __construct(
        private FirestoreTransactionService $transactions
    ) {
    }

    /**
     * Habilitar exclusivamente el flujo de pruebas.
     */
    public function ensureEnabled(
        FirestoreClient $firestore
    ): void {
        RefundEnvironment::ensureCustomer($firestore);
    }

    private function ensureReadEnabled(
        FirestoreClient $firestore,
        string $role
    ): void {
        if ($role === 'admin') {
            RefundEnvironment::ensureAdminRead($firestore);

            return;
        }

        $this->ensureEnabled($firestore);
    }

    /**
     * Consultar la elegibilidad tecnica de un pedido.
     *
     * No representa una politica comercial aprobada.
     */
    public function eligibility(
        FirestoreClient $firestore,
        string $uid,
        string $orderId
    ): array {
        $this->ensureEnabled($firestore);

        $this->requireId($orderId);

        return $this->transactions->run(
            $firestore,
            function (Transaction $transaction) use (
                $firestore,
                $uid,
                $orderId
            ): array {
                $this->authorize(
                    $transaction,
                    $firestore,
                    $uid,
                    'customer'
                );

                $order = $this->read(
                    $transaction,
                    $firestore,
                    'orders',
                    $orderId
                );

                if (($order['userId'] ?? null) !== $uid) {
                    throw new DomainException(
                        'El pedido no existe.',
                        404
                    );
                }

                $refundId = $this->refundId($orderId);

                $existing = $transaction->snapshot(
                    $firestore
                        ->collection('refunds')
                        ->document($refundId)
                );

                if ($existing->exists()) {
                    $refund = $existing->data();

                    if (
                        ($refund['userId'] ?? null) !== $uid ||
                        ($refund['orderId'] ?? null) !== $orderId
                    ) {
                        throw new DomainException(
                            'Existe una solicitud inconsistente.',
                            409
                        );
                    }

                    return [
                        'orderId' => $orderId,
                        'eligible' => false,
                        'reason' => 'EXISTING_REQUEST',
                        'refundId' => $refundId,
                        'refundStatus' =>
                            $refund['status'] ?? null,
                        'simulation' => true,
                        'commercialPolicyConfirmed' => false,
                    ];
                }

                try {
                    $context = $this->orderContext(
                        $transaction,
                        $firestore,
                        $orderId,
                        $order
                    );

                    $this->requireUnusedTickets(
                        $context['tickets']
                    );

                } catch (DomainException $exception) {
                    if ($exception->getCode() !== 409) {
                        throw $exception;
                    }

                    return [
                        'orderId' => $orderId,
                        'eligible' => false,
                        'reason' => 'ORDER_NOT_ELIGIBLE',
                        'message' => $exception->getMessage(),
                        'simulation' => true,
                        'commercialPolicyConfirmed' => false,
                    ];
                }

                return [
                    'orderId' => $orderId,
                    'eligible' => true,
                    'reason' => null,
                    'amount' => $context['order']['total'],
                    'currency' => 'MXN',
                    'tickets' => $context['tickets'],
                    'simulation' => true,
                    'commercialPolicyConfirmed' => false,
                    'providerReconciled' => false,
                ];
            }
        );
    }

    /**
     * Registrar una solicitud de devolucion.
     */
    public function create(
        FirestoreClient $firestore,
        string $uid,
        string $orderId,
        string $reason
    ): array {
        $this->ensureEnabled($firestore);

        $this->requireId($orderId);

        $reason = trim($reason);

        if (
            mb_strlen($reason) < 10 ||
            mb_strlen($reason) > 2000
        ) {
            throw new DomainException(
                'El motivo debe contener entre 10 y 2000 caracteres.',
                422
            );
        }

        $refundId = $this->refundId($orderId);

        $refundRef = $firestore
            ->collection('refunds')
            ->document($refundId);

        $auditRef = $firestore
            ->collection('audit_logs')
            ->document(
                hash('sha256', 'refund-created:' . $refundId)
            );

        return $this->transactions->run(
            $firestore,
            function (Transaction $transaction) use (
                $firestore,
                $uid,
                $orderId,
                $reason,
                $refundId,
                $refundRef,
                $auditRef
            ): array {
                $this->authorize(
                    $transaction,
                    $firestore,
                    $uid,
                    'customer'
                );

                $order = $this->read(
                    $transaction,
                    $firestore,
                    'orders',
                    $orderId
                );

                if (($order['userId'] ?? null) !== $uid) {
                    throw new DomainException(
                        'El pedido no existe.',
                        404
                    );
                }

                $existing = $transaction->snapshot(
                    $refundRef
                );

                if ($existing->exists()) {
                    $data = $existing->data();

                    if (
                        ($data['userId'] ?? null) !== $uid ||
                        ($data['orderId'] ?? null) !== $orderId ||
                        ($data['reason'] ?? null) !== $reason
                    ) {
                        throw new DomainException(
                            'Ya existe una solicitud para este pedido.',
                            409
                        );
                    }

                    return [
                        'code' => 200,
                        'idempotent' => true,
                        'refund' => $this->formatRefund(
                            $refundId,
                            $data
                        ),
                    ];
                }

                $context = $this->orderContext(
                    $transaction,
                    $firestore,
                    $orderId,
                    $order
                );

                $this->requireUnusedTickets(
                    $context['tickets']
                );

                if (
                    $transaction->snapshot($auditRef)->exists()
                ) {
                    throw new DomainException(
                        'La auditoria de la solicitud es inconsistente.',
                        409
                    );
                }

                $now = new Timestamp(
                    new DateTimeImmutable()
                );

                $refund = [
                    'orderId' => $orderId,
                    'paymentId' =>
                        $context['payment']['id'],
                    'paymentSource' =>
                        $context['payment']['source'],
                    'userId' => $uid,
                    'eventId' => $order['eventId'],
                    'sellerId' => $order['sellerId'],
                    'reason' => $reason,
                    'status' => 'requested',
                    'amount' => $order['total'],
                    'currency' => 'MXN',
                    'ticketIds' => array_column(
                        $context['tickets'],
                        'id'
                    ),
                    'reference' => null,
                    'decisionReason' => null,
                    'decidedBy' => null,
                    'decidedAt' => null,
                    'completedAt' => null,
                    'refundConfirmed' => false,
                    'commercialPolicyConfirmed' => false,
                    'simulation' => true,
                    'createdAt' => $now,
                    'updatedAt' => $now,
                ];

                $adminRecipients = RefundEnvironment::usesDemoCollections($firestore)
                    ? []
                    : AdminNotificationService::activeRecipients(
                        $firestore,
                        $transaction
                    );

                $transaction->create(
                    $refundRef,
                    $refund
                );

                if (!RefundEnvironment::usesDemoCollections($firestore)) {
                    CustomerRefundNotificationService::create(
                        $firestore,
                        $transaction,
                        $uid,
                        $orderId,
                        $refundId,
                        'requested',
                        $now
                    );
                }

                AdminNotificationService::notifyRecipients(
                    $firestore,
                    $transaction,
                    $adminRecipients,
                    $refundId,
                    'refund_requested',
                    [
                        'refundId' => $refundId,
                        'orderId' => $orderId,
                        'eventId' => $order['eventId'],
                    ],
                    $now
                );

                $transaction->create(
                    $auditRef,
                    [
                        'action' => 'created',
                        'resourceType' => 'refunds',
                        'resourceId' => $refundId,
                        'actorId' => $uid,
                        'actorRole' => 'customer',
                        'orderId' => $orderId,
                        'eventId' => $order['eventId'],
                        'sellerId' => $order['sellerId'],
                        'newStatus' => 'requested',
                        'changedFields' => [
                            'status',
                            'amount',
                            'ticketIds',
                        ],
                        'result' => 'success',
                        'schemaVersion' => 1,
                        'simulation' => true,
                        'createdAt' => $now,
                    ]
                );

                return [
                    'code' => 201,
                    'idempotent' => false,
                    'refund' => $this->formatRefund(
                        $refundId,
                        $refund
                    ),
                ];
            }
        );
    }

    /**
     * Consultar solicitudes con paginacion.
     */
    public function listing(
        FirestoreClient $firestore,
        string $uid,
        string $role,
        int $limit = 20,
        ?string $cursor = null
    ): array {
        $this->ensureReadEnabled($firestore, $role);

        return $this->transactions->run(
            $firestore,
            function (Transaction $transaction) use (
                $firestore,
                $uid,
                $role,
                $limit,
                $cursor
            ): array {
                $this->authorize(
                    $transaction,
                    $firestore,
                    $uid,
                    $role
                );

                $collection = $firestore
                    ->collection(
                        RefundEnvironment::collection($firestore)
                    );

                $query = $collection;

                if ($role === 'customer') {
                    $query = $query->where(
                        'userId',
                        '=',
                        $uid
                    );
                }

                $query = $query->orderBy(
                    FieldPath::documentId()
                );

                if ($cursor !== null) {
                    $this->requireId($cursor);

                    $snapshot = $transaction->snapshot(
                        $collection->document($cursor)
                    );

                    if (!$snapshot->exists()) {
                        throw new DomainException(
                            'El cursor no es valido.',
                            422
                        );
                    }

                    if (
                        $role === 'customer' &&
                        ($snapshot->data()['userId'] ?? null)
                            !== $uid
                    ) {
                        throw new DomainException(
                            'El cursor no es valido.',
                            422
                        );
                    }

                    RefundEnvironment::ensureDemoRecord(
                        $firestore,
                        $snapshot->data()
                    );

                    RefundEnvironment::ensureDemoDocument(
                        $firestore,
                        $snapshot->data()
                    );

                    $this->validateRefund(
                        $snapshot->data()
                    );

                    $query = $query->startAfter(
                        $snapshot
                    );
                }

                $results = [];

                foreach (
                    $transaction->runQuery(
                        $query->limit($limit + 1)
                    ) as $snapshot
                ) {
                    if (!$snapshot->exists()) {
                        continue;
                    }

                    $data = $snapshot->data();

                    if (
                        $role === 'customer' &&
                        ($data['userId'] ?? null) !== $uid
                    ) {
                        throw new DomainException(
                            'Solicitud no autorizada.',
                            403
                        );
                    }

                    RefundEnvironment::ensureDemoRecord(
                        $firestore,
                        $data
                    );

                    RefundEnvironment::ensureDemoDocument(
                        $firestore,
                        $data
                    );

                    $this->validateRefund($data);

                    $results[] = $this->formatRefund(
                        $snapshot->id(),
                        $data
                    );
                }

                $hasNextPage = count($results) > $limit;

                if ($hasNextPage) {
                    array_pop($results);
                }

                // Enriquecer exclusivamente la pagina administrativa.
                if ($role === 'admin') {
                    foreach ($results as &$row) {
                        try {
                            $order = $this->read(
                                $transaction,
                                $firestore,
                                'orders',
                                $row['orderId']
                            );

                            $context = $this->orderContext(
                                $transaction,
                                $firestore,
                                $row['orderId'],
                                $order,
                                false
                            );

                            $this->validateRelationship(
                                $row,
                                $context
                            );

                            $row['order'] = $context['order'];
                            $row['payment'] = $context['payment'];
                            $row['tickets'] = $context['tickets'];
                            $row['contextAvailable'] = true;

                            $row = array_merge(
                                $row,
                                $this->displayNames(
                                    $transaction,
                                    $firestore,
                                    $order
                                )
                            );

                        } catch (DomainException $exception) {
                            if (!in_array(
                                $exception->getCode(),
                                [404, 409],
                                true
                            )) {
                                throw $exception;
                            }

                            // Conservar visible la solicitud sin
                            // exponer relaciones inconsistentes.
                            $row['order'] = null;
                            $row['payment'] = null;
                            $row['tickets'] = [];
                            $row['contextAvailable'] = false;
                            $row['buyerName'] = null;
                            $row['eventName'] = null;
                        }
                    }

                    unset($row);
                }

                $last = end($results);

                return [
                    'refunds' => $results,
                    'count' => count($results),
                    'pagination' => [
                        'limit' => $limit,
                        'hasNextPage' => $hasNextPage,
                        'nextCursor' =>
                            $hasNextPage && is_array($last)
                                ? $last['id']
                                : null,
                    ],
                    'simulation' => true,
                    'mode' => RefundEnvironment::mode(
                        $firestore
                    ),
                ];
            }
        );
    }

    /**
     * Consultar el detalle autorizado de una devolucion.
     */
    public function detail(
        FirestoreClient $firestore,
        string $uid,
        string $role,
        string $refundId
    ): array {
        $this->ensureReadEnabled($firestore, $role);

        $this->requireId($refundId);

        return $this->transactions->run(
            $firestore,
            function (Transaction $transaction) use (
                $firestore,
                $uid,
                $role,
                $refundId
            ): array {
                $this->authorize(
                    $transaction,
                    $firestore,
                    $uid,
                    $role
                );

                $refund = $this->read(
                    $transaction,
                    $firestore,
                    RefundEnvironment::collection($firestore),
                    $refundId
                );

                RefundEnvironment::ensureDemoRecord(
                    $firestore,
                    $refund
                );

                if (
                    $role === 'customer' &&
                    ($refund['userId'] ?? null) !== $uid
                ) {
                    throw new DomainException(
                        'La solicitud no existe.',
                        404
                    );
                }

                $this->validateRefund($refund);

                $order = $this->read(
                    $transaction,
                    $firestore,
                    'orders',
                    $refund['orderId']
                );

                if (
                    ($order['userId'] ?? null)
                        !== $refund['userId']
                ) {
                    throw new DomainException(
                        'El pedido asociado es inconsistente.',
                        409
                    );
                }

                $context = $this->orderContext(
                    $transaction,
                    $firestore,
                    $refund['orderId'],
                    $order,
                    false
                );

                $this->validateRelationship(
                    $refund,
                    $context
                );

                $formatted = $this->formatRefund(
                    $refundId,
                    $refund
                );

                if ($role === 'admin') {
                    $formatted = array_merge(
                        $formatted,
                        $this->displayNames(
                            $transaction,
                            $firestore,
                            $order
                        )
                    );
                }

                return [
                    'refund' => $formatted,
                    'order' => $context['order'],
                    'payment' => $context['payment'],
                    'tickets' => $context['tickets'],
                    'simulation' => true,
                    'mode' => RefundEnvironment::mode(
                        $firestore
                    ),
                ];
            }
        );
    }

    /**
     * Aprobar o rechazar una solicitud.
     */
    public function decide(
        FirestoreClient $firestore,
        string $adminId,
        string $refundId,
        string $status,
        string $reason
    ): array {
        RefundEnvironment::ensureAdminDecision($firestore);

        $this->requireId($refundId);

        $reason = trim($reason);

        if (
            !in_array(
                $status,
                ['approved', 'rejected'],
                true
            ) ||
            mb_strlen($reason) < 10 ||
            mb_strlen($reason) > 2000
        ) {
            throw new DomainException(
                'La decision administrativa no es valida.',
                422
            );
        }

        $refundRef = $firestore
            ->collection(
                RefundEnvironment::collection($firestore)
            )
            ->document($refundId);

        $auditRef = $firestore
            ->collection(
                RefundEnvironment::auditCollection($firestore)
            )
            ->document(
                hash(
                    'sha256',
                    'refund-decision:' . $refundId
                )
            );

        return $this->transactions->run(
            $firestore,
            function (Transaction $transaction) use (
                $firestore,
                $adminId,
                $refundId,
                $status,
                $reason,
                $refundRef,
                $auditRef
            ): array {
                $this->authorize(
                    $transaction,
                    $firestore,
                    $adminId,
                    'admin'
                );

                $refund = $this->read(
                    $transaction,
                    $firestore,
                    RefundEnvironment::collection($firestore),
                    $refundId
                );

                RefundEnvironment::ensureDemoRecord(
                    $firestore,
                    $refund
                );

                $this->validateRefund($refund);

                if (
                    ($refund['simulation'] ?? null) !== true ||
                    ($refund['refundConfirmed'] ?? null)
                        !== false ||
                    ($refund['reference'] ?? null) !== null
                ) {
                    throw new DomainException(
                        'La solicitud no pertenece al flujo de pruebas.',
                        409
                    );
                }

                if (
                    $refund['status'] === $status &&
                    ($refund['decidedBy'] ?? null)
                        === $adminId &&
                    ($refund['decisionReason'] ?? null)
                        === $reason
                ) {
                    return [
                        'changed' => false,
                        'simulation' => true,
                        'mode' => RefundEnvironment::mode(
                            $firestore
                        ),
                        'refund' => $this->formatRefund(
                            $refundId,
                            $refund
                        ),
                    ];
                }

                if ($refund['status'] !== 'requested') {
                    throw new DomainException(
                        'La solicitud ya fue revisada.',
                        409
                    );
                }

                $order = $this->read(
                    $transaction,
                    $firestore,
                    'orders',
                    $refund['orderId']
                );

                $context = $this->orderContext(
                    $transaction,
                    $firestore,
                    $refund['orderId'],
                    $order,
                    $status === 'approved'
                );

                $this->validateRelationship(
                    $refund,
                    $context
                );

                if ($status === 'approved') {
                    $this->requireUnusedTickets(
                        $context['tickets']
                    );
                }

                if (
                    $transaction->snapshot($auditRef)->exists()
                ) {
                    throw new DomainException(
                        'Existe una decision administrativa inconsistente.',
                        409
                    );
                }

                $now = new Timestamp(
                    new DateTimeImmutable()
                );

                $changes = [
                    'status' => $status,
                    'decisionReason' => $reason,
                    'decidedBy' => $adminId,
                    'decidedAt' => $now,
                    'updatedAt' => $now,
                ];

                $updates = [];

                foreach ($changes as $field => $value) {
                    $updates[] = [
                        'path' => $field,
                        'value' => $value,
                    ];
                }

                $transaction->update(
                    $refundRef,
                    $updates
                );

                if (!RefundEnvironment::usesDemoCollections($firestore)) {
                    CustomerRefundNotificationService::create(
                        $firestore,
                        $transaction,
                        $refund['userId'],
                        $refund['orderId'],
                        $refundId,
                        $status,
                        $now
                    );
                }

                $transaction->create(
                    $auditRef,
                    [
                        'action' => 'updated',
                        'resourceType' => 'refunds',
                        'resourceId' => $refundId,
                        'actorId' => $adminId,
                        'actorRole' => 'admin',
                        'orderId' => $refund['orderId'],
                        'eventId' => $refund['eventId'],
                        'sellerId' => $refund['sellerId'],
                        'previousStatus' => 'requested',
                        'newStatus' => $status,
                        'changedFields' => array_keys(
                            $changes
                        ),
                        'result' => 'success',
                        'schemaVersion' => 1,
                        'simulation' => true,
                        'createdAt' => $now,
                        ...(
                            RefundEnvironment::usesDemoCollections(
                                $firestore
                            )
                                ? [
                                    'integrationDemo' => true,
                                    'demoDataset' =>
                                        'bp-refund-demo-v1',
                                ]
                                : []
                        ),
                    ]
                );

                // No modificar pedidos, pagos, boletos
                // ni inventario al registrar la decision.

                return [
                    'changed' => true,
                    'simulation' => true,
                    'mode' => RefundEnvironment::mode(
                        $firestore
                    ),
                    'refund' => $this->formatRefund(
                        $refundId,
                        array_replace(
                            $refund,
                            $changes
                        )
                    ),
                ];
            }
        );
    }

    /**
     * Recuperar y verificar el contexto comercial.
     */
    private function orderContext(
        Transaction $transaction,
        FirestoreClient $firestore,
        string $orderId,
        array $order,
        bool $requirePaid = true
    ): array {
        if (
            $requirePaid &&
            ($order['status'] ?? null) !== 'paid'
        ) {
            throw new DomainException(
                'El pedido no se encuentra pagado.',
                409
            );
        }

        $quantity = $order['quantity'] ?? null;
        $total = $order['total'] ?? null;
        $subtotal = $order['subtotal'] ?? null;
        $fees = $order['fees'] ?? null;
        $reference = $order['paymentReference'] ?? null;
        $issuedIds = $order['issuedTicketIds'] ?? null;

        if (
            !$this->validId($order['userId'] ?? null) ||
            !$this->validId($order['eventId'] ?? null) ||
            !$this->validId($order['sellerId'] ?? null) ||
            ($order['currency'] ?? null) !== 'MXN' ||
            !is_int($quantity) ||
            $quantity < 1 ||
            $quantity > 10 ||
            !is_int($total) ||
            $total <= 0 ||
            !is_int($subtotal) ||
            $subtotal < 0 ||
            !is_int($fees) ||
            $fees < 0 ||
            $subtotal > PHP_INT_MAX - $fees ||
            $subtotal + $fees !== $total ||
            !is_array($issuedIds) ||
            !array_is_list($issuedIds) ||
            count($issuedIds) !== $quantity ||
            !is_string($reference) ||
            preg_match(
                '/\A[A-Za-z0-9._-]{8,128}\z/',
                $reference
            ) !== 1
        ) {
            throw new DomainException(
                'Los datos del pedido son inconsistentes.',
                409
            );
        }

        $paidAt = $this->date(
            $order['paidAt'] ?? null
        );

        if (
            $paidAt === null ||
            $paidAt > new DateTimeImmutable()
        ) {
            throw new DomainException(
                'El pedido no tiene una fecha de pago valida.',
                409
            );
        }

        $expectedIds = app(
            TicketIdGenerator::class
        )->generateForOrder(
            $orderId,
            $quantity
        );

        if ($issuedIds !== $expectedIds) {
            throw new DomainException(
                'Los boletos emitidos son inconsistentes.',
                409
            );
        }

        $paymentReferenceId = hash(
            'sha256',
            $reference
        );

        $referenceData = $this->read(
            $transaction,
            $firestore,
            'paymentReferences',
            $paymentReferenceId,
            409
        );

        if (
            ($referenceData['orderId'] ?? null)
                !== $orderId ||
            ($referenceData['paymentReference'] ?? null)
                !== $reference
        ) {
            throw new DomainException(
                'La referencia del pago es inconsistente.',
                409
            );
        }

        $payment = [
            'id' => $paymentReferenceId,
            'source' => 'paymentReferences',
            'status' => 'internally_registered',
            'amount' => $total,
            'currency' => 'MXN',
            'provider' => null,
            'method' => null,
            'providerReconciled' => false,
            'paidAt' => $paidAt->format(
                DateTimeInterface::ATOM
            ),
        ];

        $paymentSnapshot = $transaction->snapshot(
            $firestore
                ->collection(
                    RefundEnvironment::dataCollection(
                        $firestore,
                        'payments'
                    )
                )
                ->document($orderId)
        );

        $requiresPaymentRecord =
            app(PresentialPaymentReportService::class)
                ->requiresPaymentRecord($order);

        if (
            $requiresPaymentRecord &&
            !$paymentSnapshot->exists()
        ) {
            throw new DomainException(
                'No existe el registro del cobro presencial.',
                409
            );
        }

        if ($paymentSnapshot->exists()) {
            $saved = $paymentSnapshot->data();

            if (!is_array($saved)) {
                throw new DomainException(
                    'El registro de pago es inconsistente.',
                    409
                );
            }

            RefundEnvironment::ensureDemoDocument(
                $firestore,
                $saved
            );

            $this->validateManualPayment(
                $orderId,
                $order,
                $saved
            );

            if (
                ($saved['orderId'] ?? null) !== $orderId ||
                ($saved['paymentReference'] ?? null)
                    !== $reference ||
                ($saved['amount'] ?? null) !== $total ||
                ($saved['currency'] ?? null) !== 'MXN' ||
                ($saved['status'] ?? null) !== 'approved'
            ) {
                throw new DomainException(
                    'El registro de pago es inconsistente.',
                    409
                );
            }

            $payment['id'] = $orderId;
            $payment['source'] = 'payments';
            $payment['status'] = 'approved';
            $payment['provider'] =
                $saved['provider'] ?? null;
            $payment['method'] =
                $saved['method'] ?? null;
        }

        // BLUEPASS_COMMERCIAL_REFUND_CONTEXT

        $commercialValidator = null;
        $commercialPlan = [];

        if (($order['source'] ?? null) === 'seat_map') {
            $commercialValidator = app(
                SeatMapRefundValidator::class
            );

            $commercialPlan = $commercialValidator->prepare(
                $transaction,
                $firestore,
                $orderId,
                $order
            );
        }

        $tickets = [];

        foreach ($issuedIds as $position => $ticketId) {
            $ticket = $this->read(
                $transaction,
                $firestore,
                'tickets',
                $ticketId,
                409
            );

            if (
                ($ticket['orderId'] ?? null) !== $orderId ||
                ($ticket['userId'] ?? null)
                    !== $order['userId'] ||
                ($ticket['eventId'] ?? null)
                    !== $order['eventId'] ||
                ($ticket['position'] ?? null)
                    !== $position + 1 ||
                !$this->validId(
                    $ticket['ticketTypeId'] ?? null
                ) ||
                !in_array(
                    $ticket['status'] ?? null,
                    ['valid', 'used', 'cancelled'],
                    true
                )
            ) {
                throw new DomainException(
                    'Una entrada no corresponde al pedido.',
                    409
                );
            }

            $commercialContext = [];

            if ($commercialValidator !== null) {
                if (!isset($commercialPlan[$position])) {
                    throw new DomainException(
                        'La entrada comercial es inconsistente.',
                        409
                    );
                }

                $commercialContext =
                    $commercialValidator->validateTicket(
                        $ticket,
                        $commercialPlan[$position],
                        $order['mapRevision']
                    );

            } elseif (
                ($ticket['source'] ?? null) === 'seat_map'
            ) {
                throw new DomainException(
                    'El origen de la entrada es inconsistente.',
                    409
                );
            }

            $tickets[] = [
                ...$commercialContext,
                'id' => $ticketId,
                'ticketTypeId' => $ticket['ticketTypeId'],
                'position' => $ticket['position'],
                'status' => $ticket['status'],
                'usedAt' => $this->formatDate(
                    $ticket['usedAt'] ?? null
                ),
                'hasUsageRecord' =>
                    ($ticket['usedAt'] ?? null) !== null,
            ];
        }

        return [
            'order' => [
                'id' => $orderId,
                'userId' => $order['userId'],
                'eventId' => $order['eventId'],
                'sellerId' => $order['sellerId'],
                'status' => $order['status'] ?? null,
                'channel' => $order['channel'] ?? null,
                'quantity' => $quantity,
                'subtotal' => $subtotal,
                'fees' => $fees,
                'total' => $total,
                'currency' => 'MXN',
                'paidAt' => $paidAt->format(
                    DateTimeInterface::ATOM
                ),
            ],
            'payment' => $payment,
            'tickets' => $tickets,
        ];
    }

    private function validateManualPayment(
        string $orderId,
        array $order,
        array $payment
    ): void {
        $sellerId = $order['sellerId'] ?? null;
        $eventId = $order['eventId'] ?? null;
        $reference = $order['paymentReference'] ?? null;
        $amount = $payment['amount'] ?? null;
        $received = $payment['amountReceived'] ?? null;
        $change = $payment['change'] ?? null;
        $method = $payment['method'] ?? null;
        $externalReference =
            $payment['externalReference'] ?? null;

        if (
            ($order['channel'] ?? null) !== 'presencial' ||
            ($payment['orderId'] ?? null) !== $orderId ||
            ($payment['sellerId'] ?? null) !== $sellerId ||
            ($payment['eventId'] ?? null) !== $eventId ||
            ($payment['confirmedBy'] ?? null) !== $sellerId ||
            ($payment['channel'] ?? null) !== 'presencial' ||
            ($payment['status'] ?? null) !== 'approved' ||
            ($payment['currency'] ?? null) !== 'MXN' ||
            ($payment['provider'] ?? null) !== 'manual' ||
            ($payment['verificationType'] ?? null)
                !== 'operator_confirmation' ||
            ($payment['paymentReference'] ?? null)
                !== $reference ||
            !is_bool($payment['simulation'] ?? null) ||
            !is_int($amount) ||
            $amount <= 0 ||
            $amount !== ($order['total'] ?? null) ||
            !is_int($received) ||
            $received < $amount ||
            !is_int($change) ||
            $change !== $received - $amount
        ) {
            throw new DomainException(
                'El cobro presencial es inconsistente.',
                409
            );
        }

        if ($method === 'cash') {
            $expected = 'presential-cash-' .
                hash('sha256', $orderId);

            if (
                $reference !== $expected ||
                $externalReference !== null
            ) {
                throw new DomainException(
                    'La referencia del cobro en efectivo es invalida.',
                    409
                );
            }

        } elseif ($method === 'external_terminal') {
            if (
                $change !== 0 ||
                !is_string($externalReference) ||
                preg_match(
                    '/\A[A-Z0-9._-]{8,100}\z/',
                    $externalReference
                ) !== 1
            ) {
                throw new DomainException(
                    'El cobro por terminal es inconsistente.',
                    409
                );
            }

            $expected = 'presential-terminal-' .
                hash(
                    'sha256',
                    $sellerId . ':' . $externalReference
                );

            if ($reference !== $expected) {
                throw new DomainException(
                    'La referencia de la terminal es invalida.',
                    409
                );
            }

        } else {
            throw new DomainException(
                'El metodo de pago no es valido.',
                409
            );
        }

        $confirmedAt = $this->date(
            $payment['confirmedAt'] ?? null
        );

        $paidAt = $this->date(
            $order['paidAt'] ?? null
        );

        if (
            $confirmedAt === null ||
            $paidAt === null ||
            $confirmedAt != $paidAt ||
            $confirmedAt > new DateTimeImmutable()
        ) {
            throw new DomainException(
                'La fecha del cobro presencial es inconsistente.',
                409
            );
        }
    }

    private function requireUnusedTickets(
        array $tickets
    ): void {
        foreach ($tickets as $ticket) {
            if (
                $ticket['status'] !== 'valid' ||
                $ticket['hasUsageRecord'] !== false
            ) {
                throw new DomainException(
                    'El pedido contiene entradas utilizadas o canceladas.',
                    409
                );
            }
        }
    }

    private function validateRelationship(
        array $refund,
        array $context
    ): void {
        if (
            $refund['orderId'] !== $context['order']['id'] ||
            $refund['userId'] !== $context['order']['userId'] ||
            $refund['eventId'] !== $context['order']['eventId'] ||
            $refund['sellerId'] !== $context['order']['sellerId'] ||
            $refund['paymentId'] !== $context['payment']['id'] ||
            $refund['paymentSource']
                !== $context['payment']['source'] ||
            $refund['amount'] !== $context['order']['total'] ||
            $refund['currency'] !== $context['order']['currency'] ||
            $refund['ticketIds'] !== array_column(
                $context['tickets'],
                'id'
            )
        ) {
            throw new DomainException(
                'La solicitud contiene referencias inconsistentes.',
                409
            );
        }
    }

    private function validateRefund(array $refund): void
    {
        foreach ([
            'orderId',
            'paymentId',
            'userId',
            'eventId',
            'sellerId',
        ] as $field) {
            if (!$this->validId($refund[$field] ?? null)) {
                throw new DomainException(
                    'Solicitud de devolucion inconsistente.',
                    409
                );
            }
        }

        if (
            !in_array(
                $refund['status'] ?? null,
                self::STATUSES,
                true
            ) ||
            !in_array(
                $refund['paymentSource'] ?? null,
                ['paymentReferences', 'payments'],
                true
            ) ||
            !is_string($refund['reason'] ?? null) ||
            !is_int($refund['amount'] ?? null) ||
            $refund['amount'] <= 0 ||
            ($refund['currency'] ?? null) !== 'MXN' ||
            !is_array($refund['ticketIds'] ?? null) ||
            !array_is_list($refund['ticketIds']) ||
            count($refund['ticketIds']) < 1 ||
            count($refund['ticketIds']) > 10
        ) {
            throw new DomainException(
                'Solicitud de devolucion inconsistente.',
                409
            );
        }

        foreach ($refund['ticketIds'] as $ticketId) {
            if (!$this->validId($ticketId)) {
                throw new DomainException(
                    'Solicitud de devolucion inconsistente.',
                    409
                );
            }
        }
    }

    private function authorize(
        Transaction $transaction,
        FirestoreClient $firestore,
        string $uid,
        string $role
    ): void {
        $this->requireId($uid);

        if (!in_array(
            $role,
            ['customer', 'admin'],
            true
        )) {
            throw new DomainException(
                'Usuario no autorizado.',
                403
            );
        }

        $profile = $this->read(
            $transaction,
            $firestore,
            'users',
            $uid,
            403,
            true
        );

        if (
            ($profile['authSubject'] ?? null) !== $uid ||
            ($profile['role'] ?? null) !== $role ||
            ($profile['status'] ?? null) !== 'active'
        ) {
            throw new DomainException(
                'Usuario no autorizado.',
                403
            );
        }
    }

    private function read(
        Transaction $transaction,
        FirestoreClient $firestore,
        string $collection,
        string $id,
        int $code = 404,
        bool $authorizationProfile = false
    ): array {
        $this->requireId($id);

        if ($authorizationProfile) {
            if ($collection !== 'users') {
                throw new DomainException(
                    'Coleccion de autorizacion invalida.',
                    409
                );
            }

            $resolvedCollection = 'users';

        } elseif (
            $collection === RefundEnvironment::collection(
                $firestore
            )
        ) {
            $resolvedCollection = $collection;

        } else {
            $resolvedCollection =
                RefundEnvironment::dataCollection(
                    $firestore,
                    $collection
                );
        }

        $snapshot = $transaction->snapshot(
            $firestore
                ->collection($resolvedCollection)
                ->document($id)
        );

        if (!$snapshot->exists()) {
            throw new DomainException(
                'El registro solicitado no esta disponible.',
                $code
            );
        }

        $data = $snapshot->data();

        if (!is_array($data)) {
            throw new DomainException(
                'El registro solicitado es inconsistente.',
                409
            );
        }

        if (!$authorizationProfile) {
            RefundEnvironment::ensureDemoDocument(
                $firestore,
                $data
            );
        }

        return $data;
    }

    private function refundId(
        string $orderId
    ): string {
        return hash(
            'sha256',
            'refund:' . $orderId
        );
    }

    private function validId(mixed $id): bool
    {
        return is_string($id) &&
            preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $id
            ) === 1;
    }

    private function requireId(mixed $id): void
    {
        if (!$this->validId($id)) {
            throw new DomainException(
                'Identificador no valido.',
                422
            );
        }
    }

    private function date(
        mixed $value
    ): ?DateTimeImmutable {
        if ($value instanceof Timestamp) {
            $value = $value->get();
        }

        return $value instanceof DateTimeInterface
            ? DateTimeImmutable::createFromInterface(
                $value
            )
            : null;
    }

    private function formatDate(
        mixed $value
    ): ?string {
        return $this->date($value)?->format(
            DateTimeInterface::ATOM
        );
    }

    private function displayNames(
        Transaction $transaction,
        FirestoreClient $firestore,
        array $order
    ): array {
        $buyerName = null;
        $eventName = null;

        $buyer = $order['buyer'] ?? null;

        if (is_array($buyer)) {
            $buyerName = $this->displayName(
                $buyer['name'] ?? null
            );
        }

        $userId = $order['userId'] ?? null;

        if (
            $buyerName === null &&
            $this->validId($userId)
        ) {
            $snapshot = $transaction->snapshot(
                $firestore
                    ->collection(
                        RefundEnvironment::dataCollection(
                            $firestore,
                            'users'
                        )
                    )
                    ->document($userId)
            );

            if ($snapshot->exists()) {
                $profile = $snapshot->data();

                RefundEnvironment::ensureDemoDocument(
                    $firestore,
                    $profile
                );

                if (
                    is_array($profile) &&
                    ($profile['authSubject'] ?? null)
                        === $userId &&
                    ($profile['role'] ?? null)
                        === 'customer'
                ) {
                    $buyerName = $this->displayName(
                        $profile['name'] ?? null
                    );
                }
            }
        }

        $eventId = $order['eventId'] ?? null;

        if ($this->validId($eventId)) {
            $snapshot = $transaction->snapshot(
                $firestore
                    ->collection(
                        RefundEnvironment::dataCollection(
                            $firestore,
                            'events'
                        )
                    )
                    ->document($eventId)
            );

            if ($snapshot->exists()) {
                $event = $snapshot->data();

                RefundEnvironment::ensureDemoDocument(
                    $firestore,
                    $event
                );

                if (is_array($event)) {
                    $eventName = $this->displayName(
                        $event['name'] ?? null
                    );
                }
            }
        }

        return [
            'buyerName' => $buyerName,
            'eventName' => $eventName,
        ];
    }

    private function displayName(
        mixed $value
    ): ?string {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        if (
            $value === '' ||
            mb_strlen($value) > 250 ||
            preg_match('/[\x00-\x1F\x7F]/', $value)
        ) {
            return null;
        }

        return $value;
    }

    private function formatRefund(
        string $id,
        array $refund
    ): array {
        return [
            'id' => $id,
            'orderId' => $refund['orderId'],
            'paymentId' => $refund['paymentId'],
            'paymentSource' => $refund['paymentSource'],
            'userId' => $refund['userId'],
            'eventId' => $refund['eventId'],
            'sellerId' => $refund['sellerId'],
            'reason' => $refund['reason'],
            'status' => $refund['status'],
            'amount' => $refund['amount'],
            'currency' => $refund['currency'],
            'ticketIds' => $refund['ticketIds'],
            'reference' => $refund['reference'] ?? null,
            'decisionReason' =>
                $refund['decisionReason'] ?? null,
            'decidedAt' => $this->formatDate(
                $refund['decidedAt'] ?? null
            ),
            'createdAt' => $this->formatDate(
                $refund['createdAt'] ?? null
            ),
            'updatedAt' => $this->formatDate(
                $refund['updatedAt'] ?? null
            ),
            'completedAt' => $this->formatDate(
                $refund['completedAt'] ?? null
            ),
            'refundConfirmed' =>
                ($refund['refundConfirmed'] ?? false) === true,
            'simulation' =>
                ($refund['simulation'] ?? false) === true,
            'commercialPolicyConfirmed' =>
                ($refund['commercialPolicyConfirmed'] ?? false)
                    === true,
        ];
    }
}