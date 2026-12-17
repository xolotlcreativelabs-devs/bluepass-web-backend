<?php

namespace App\Services;

use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use RuntimeException;

class PurchaseTicketAttachmentService
{
    public function __construct(
        private FirestoreClient $firestore,
        private TicketPdfService $pdfService,
        private TicketIdGenerator $idGenerator
    ) {
    }

    /**
     * Preparar los boletos autorizados para el correo.
     */
    public function generate(
        string $orderId,
        string $recipientEmail
    ): ?string {
        $data = \App\Services\FirestoreProtectedTransactionRunner::run($this->firestore,
            function (Transaction $transaction) use (
                $orderId,
                $recipientEmail
            ): ?array {
                $order = $this->read(
                    $transaction,
                    $this->firestore
                        ->collection('orders')
                        ->document($orderId)
                );

                // Conservar el comportamiento anterior
                // para las compras realizadas en linea.
                if (($order['channel'] ?? null) !== 'presencial') {
                    return null;
                }

                if (
                    ($order['status'] ?? null) !== 'paid' ||
                    ($order['buyer']['email'] ?? null) !==
                        $recipientEmail ||
                    ($order['buyerMode'] ?? null) === 'anonymous'
                ) {
                    throw new RuntimeException(
                        'El destinatario no esta autorizado.'
                    );
                }

                $eventId = $order['eventId'] ?? null;
                $quantity = $order['quantity'] ?? null;
                $ticketIds = $order['issuedTicketIds'] ?? null;

                if (
                    !$this->validId($eventId) ||
                    !is_int($quantity) ||
                    $quantity < 1 ||
                    $quantity > 10 ||
                    !is_array($ticketIds) ||
                    $ticketIds !== $this->idGenerator
                        ->generateForOrder($orderId, $quantity)
                ) {
                    throw new RuntimeException(
                        'Los datos del pedido son inconsistentes.'
                    );
                }

                $paymentReference =
                    $order['paymentReference'] ?? null;

                if (
                    !is_string($paymentReference) ||
                    preg_match(
                        '/\A[A-Za-z0-9._-]{8,128}\z/',
                        $paymentReference
                    ) !== 1
                ) {
                    throw new RuntimeException(
                        'Referencia de pago invalida.'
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
                        'El pedido no tiene un cobro confirmado.'
                    );
                }

                $eventRef = $this->firestore
                    ->collection('events')
                    ->document($eventId);

                $event = $this->read(
                    $transaction,
                    $eventRef
                );

                // No distribuir entradas de eventos cancelados
                // o que ya terminaron.
                $endAt = $event['endAt'] ?? null;

                if ($endAt instanceof \Google\Cloud\Core\Timestamp) {
                    $endAt = $endAt->get();
                }

                if (
                    ($event['status'] ?? null) !== 'published' ||
                    !$endAt instanceof \DateTimeInterface ||
                    new \DateTimeImmutable() >= $endAt
                ) {
                    return null;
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
                        throw new RuntimeException(
                            'El boleto no pertenece al pedido.'
                        );
                    }

                    // No adjuntar credenciales usadas o canceladas.
                    if (
                        ($ticket['status'] ?? null) !== 'valid' ||
                        ($ticket['usedAt'] ?? null) !== null
                    ) {
                        continue;
                    }

                    $typeId = $ticket['ticketTypeId'] ?? null;

                    if (!$this->validId($typeId)) {
                        throw new RuntimeException(
                            'Tipo de boleto invalido.'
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
                    return null;
                }

                return [
                    'order' => $order,
                    'event' => $event,
                    'tickets' => $tickets,
                ];
            }
        );

        if ($data === null) {
            return null;
        }

        return $this->pdfService->generate(
            $orderId,
            $data['order'],
            $data['event'],
            $data['tickets']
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
