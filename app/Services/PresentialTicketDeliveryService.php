<?php

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;

class PresentialTicketDeliveryService
{
    public function __construct(
        private FirestoreClient $firestore,
        private FirestoreTransactionService $transactions,
        private TicketPdfService $pdfService,
        private TicketIdGenerator $idGenerator
    ) {
    }

    /**
     * Descargar boletos de una venta presencial autorizada.
     */
    public function download(
        string $sellerId,
        string $eventId,
        string $orderId,
        bool $includeClaimCode = false
    ): string {
        if (
            !PresentialSalesEnvironment::isEnabled() &&
            !PresentialSalesEnvironment::purchaseRecoveryEnabled()
        ) {
            throw new DomainException(
                'La entrega de boletos no esta habilitada.',
                503
            );
        }

        foreach ([$sellerId, $eventId, $orderId] as $id) {
            if (!$this->validId($id)) {
                throw new DomainException(
                    'Identificador invalido.',
                    422
                );
            }
        }

        $data = $this->transactions->run(
            $this->firestore,
            function (Transaction $transaction) use (
                $sellerId,
                $eventId,
                $orderId,
                $includeClaimCode
            ): array {
                $seller = $this->read(
                    $transaction,
                    $this->firestore
                        ->collection('users')
                        ->document($sellerId)
                );

                if (
                    ($seller['authSubject'] ?? null) !== $sellerId ||
                    ($seller['role'] ?? null) !== 'seller' ||
                    ($seller['status'] ?? null) !== 'active' ||
                    !PresentialPaymentService::sellerAllowed($seller)
                ) {
                    throw new DomainException(
                        'Vendedor no autorizado.',
                        403
                    );
                }

                $eventRef = $this->firestore
                    ->collection('events')
                    ->document($eventId);

                $event = $this->read(
                    $transaction,
                    $eventRef
                );

                $order = $this->read(
                    $transaction,
                    $this->firestore
                        ->collection('orders')
                        ->document($orderId)
                );

                if (
                    ($event['sellerId'] ?? null) !== $sellerId ||
                    ($order['sellerId'] ?? null) !== $sellerId ||
                    ($order['createdBy'] ?? null) !== $sellerId ||
                    ($order['eventId'] ?? null) !== $eventId ||
                    ($order['channel'] ?? null) !== 'presencial'
                ) {
                    throw new DomainException(
                        'El pedido no existe.',
                        404
                    );
                }

                if (
                    ($order['buyerMode'] ?? 'registered') !== 'registered' &&
                    !PresentialSalesEnvironment::purchaseRecoveryEnabled()
                ) {
                    throw new DomainException(
                        'La modalidad aun no esta habilitada.',
                        503
                    );
                }

                if (
                    ($order['status'] ?? null) !== 'paid' ||
                    ($event['status'] ?? null) !== 'published'
                ) {
                    throw new DomainException(
                        'El pedido no esta disponible para imprimir.',
                        409
                    );
                }

                $endAt = $event['endAt'] ?? null;

                if ($endAt instanceof Timestamp) {
                    $endAt = $endAt->get();
                }

                if (
                    !$endAt instanceof DateTimeInterface ||
                    new DateTimeImmutable() >= $endAt
                ) {
                    throw new DomainException(
                        'El evento ya no esta disponible.',
                        409
                    );
                }

                $paidAt = $order['paidAt'] ?? null;

                if (
                    !$paidAt instanceof Timestamp &&
                    !$paidAt instanceof DateTimeInterface
                ) {
                    throw new DomainException(
                        'El pedido no contiene un pago valido.',
                        409
                    );
                }

                $paymentReference = $order['paymentReference'] ?? null;

                if (
                    !is_string($paymentReference) ||
                    preg_match(
                        '/\A[A-Za-z0-9._-]{8,128}\z/',
                        $paymentReference
                    ) !== 1
                ) {
                    throw new DomainException(
                        'Referencia de pago invalida.',
                        409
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
                    ($payment['sellerId'] ?? null) !== $sellerId ||
                    ($payment['channel'] ?? null) !== 'presencial' ||
                    ($payment['amount'] ?? null) !==
                        ($order['total'] ?? null) ||
                    ($payment['paymentReference'] ?? null) !==
                        $paymentReference ||
                    ($reference['orderId'] ?? null) !== $orderId ||
                    ($reference['paymentReference'] ?? null) !==
                        $paymentReference
                ) {
                    throw new DomainException(
                        'No existe una confirmacion de cobro valida.',
                        409
                    );
                }

                $quantity = $order['quantity'] ?? null;
                $ticketIds = $order['issuedTicketIds'] ?? null;

                if (
                    !is_int($quantity) ||
                    $quantity < 1 ||
                    $quantity > 10 ||
                    !is_array($ticketIds) ||
                    $ticketIds !== $this->idGenerator
                        ->generateForOrder($orderId, $quantity)
                ) {
                    throw new DomainException(
                        'El pedido contiene boletos inconsistentes.',
                        409
                    );
                }

                $tickets = [];

                foreach ($ticketIds as $index => $ticketId) {
                    $ticket = $this->read(
                        $transaction,
                        $this->firestore
                            ->collection('tickets')
                            ->document($ticketId)
                    );

                    if (
                        ($ticket['orderId'] ?? null) !== $orderId ||
                        ($ticket['eventId'] ?? null) !== $eventId ||
                        ($ticket['userId'] ?? null) !==
                            ($order['userId'] ?? null) ||
                        ($ticket['position'] ?? null) !== $index + 1
                    ) {
                        throw new DomainException(
                            'El boleto no pertenece al pedido.',
                            409
                        );
                    }

                    // No volver a entregar QR de boletos usados.
                    if (
                        ($ticket['status'] ?? null) !== 'valid' ||
                        ($ticket['usedAt'] ?? null) !== null
                    ) {
                        continue;
                    }

                    $typeId = $ticket['ticketTypeId'] ?? null;

                    if (!$this->validId($typeId)) {
                        throw new DomainException(
                            'El tipo de boleto es invalido.',
                            409
                        );
                    }

                    $type = $this->read(
                        $transaction,
                        $eventRef
                            ->collection('ticketTypes')
                            ->document($typeId)
                    );

                    $tickets[] = [
                        'id' => $ticketId,
                        'ticket' => $ticket,
                        'typeName' => $type['name'] ?? $typeId,
                    ];
                }

                if ($tickets === []) {
                    throw new DomainException(
                        'No hay boletos validos para imprimir.',
                        409
                    );
                }

                // Registrar la autorizacion de exportacion.
                $transaction->create(
                    $this->firestore
                        ->collection('audit_logs')
                        ->newDocument(),
                    [
                        'action' => 'presential_pdf_authorized',
                        'result' => 'success',
                        'schemaVersion' => 1,
                        'resourceType' => 'orders',
                        'resourceId' => $orderId,
                        'orderId' => $orderId,
                        'eventId' => $eventId,
                        'sellerId' => $sellerId,
                        'actorId' => $sellerId,
                        'actorRole' => 'seller',
                        'ticketCount' => count($tickets),
                        'claimCodeRequested' => $includeClaimCode,
                        'simulation' =>
                            PresentialSalesEnvironment::isSimulation(),
                        'createdAt' => new Timestamp(
                            new DateTimeImmutable()
                        ),
                    ]
                );

                return [
                    'order' => $order,
                    'event' => $event,
                    'tickets' => $tickets,
                ];
            }
        );

        return $this->pdfService->generate(
            $orderId,
            $data['order'],
            $data['event'],
            $data['tickets'],
            $includeClaimCode
        );
    }

    private function read(
        Transaction $transaction,
        $reference
    ): array {
        $snapshot = $transaction->snapshot($reference);

        if (!$snapshot->exists()) {
            throw new DomainException(
                'El registro solicitado no existe.',
                404
            );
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

    private function validId(mixed $value): bool
    {
        return is_string($value) &&
            preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $value
            ) === 1;
    }
}
