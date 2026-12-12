<?php

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;

class PresentialPaymentReportService
{
    /**
     * Identificar referencias del nuevo sistema
     * de cobros presenciales.
     */
    public function requiresPaymentRecord(
        array $order
    ): bool {
        $reference = $order['paymentReference'] ?? null;

        return is_string($reference) &&
            (
                str_starts_with(
                    $reference,
                    'presential-cash-'
                ) ||
                str_starts_with(
                    $reference,
                    'presential-terminal-'
                )
            );
    }

    /**
     * Comprobar y preparar los datos del cobro manual.
     */
    public function details(
        FirestoreClient $firestore,
        string $orderId,
        array $order,
        ?Transaction $transaction = null
    ): ?array {
        if (!$this->requiresPaymentRecord($order)) {
            return null;
        }

        if (
            ($order['status'] ?? null) !== 'paid' ||
            ($order['channel'] ?? null) !== 'presencial' ||
            ($order['currency'] ?? null) !== 'MXN'
        ) {
            return null;
        }

        $document = $firestore
            ->collection('payments')
            ->document($orderId);

        $snapshot = $transaction !== null
            ? $transaction->snapshot($document)
            : $document->snapshot();

        if (!$snapshot->exists()) {
            return null;
        }

        $payment = $snapshot->data();

        if (!is_array($payment)) {
            return null;
        }

        $sellerId = $order['sellerId'] ?? null;
        $eventId = $order['eventId'] ?? null;
        $reference = $order['paymentReference'] ?? null;

        if (
            !$this->validId($sellerId) ||
            !$this->validId($eventId) ||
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
            !is_bool($payment['simulation'] ?? null)
        ) {
            return null;
        }

        $amount = $payment['amount'] ?? null;

        $received = $payment['amountReceived'] ?? null;

        $change = $payment['change'] ?? null;

        if (
            !is_int($amount) ||
            $amount <= 0 ||
            $amount !== ($order['total'] ?? null) ||
            !is_int($received) ||
            $received < $amount ||
            !is_int($change) ||
            $change !== $received - $amount
        ) {
            return null;
        }

        $method = $payment['method'] ?? null;

        $externalReference =
            $payment['externalReference'] ?? null;

        if ($method === 'cash') {
            $expected = 'presential-cash-' .
                hash('sha256', $orderId);

            if (
                $reference !== $expected ||
                $externalReference !== null
            ) {
                return null;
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
                return null;
            }

            $expected = 'presential-terminal-' .
                hash(
                    'sha256',
                    $sellerId . ':' . $externalReference
                );

            if ($reference !== $expected) {
                return null;
            }
        } else {
            return null;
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
            return null;
        }

        return [
            'method' => $method,
            'provider' => 'manual',
            'verificationType' => 'operator_confirmation',
            'amount' => $amount,
            'amountReceived' => $received,
            'change' => $change,
            'currency' => 'MXN',
            'confirmedBy' => $sellerId,
            'confirmedAt' => $confirmedAt->format(
                DateTimeInterface::ATOM
            ),
            'simulation' => $payment['simulation'],
            'providerReconciled' => false,
        ];
    }

    private function validId(mixed $value): bool
    {
        return is_string($value) &&
            preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $value
            ) === 1;
    }

    private function date(
        mixed $value
    ): ?DateTimeImmutable {
        if ($value instanceof Timestamp) {
            $value = $value->get();
        }

        return $value instanceof DateTimeInterface
            ? DateTimeImmutable::createFromInterface($value)
            : null;
    }
}