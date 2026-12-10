<?php

namespace App\Services;

use Google\Cloud\Firestore\FieldValue;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use Google\Cloud\Firestore\DocumentReference;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

class TicketScanService
{
    public function prepare(
        string $eventId,
        string $staffId,
        ?string $ticketId,
        string $reason,
        ?string $auditLogId = null
    ): array {
        // No relacionar boletos de otros eventos con este evento.
        if ($reason === 'WRONG_EVENT') {
            $ticketId = null;
            $auditLogId = null;
        }

        foreach ([$eventId, $staffId] as $id) {
            if (!$this->validId($id)) {
                throw new InvalidArgumentException(
                    'Identificador de escaneo invalido.'
                );
            }
        }

        if ($ticketId !== null && !$this->validId($ticketId)) {
            throw new InvalidArgumentException(
                'Identificador de boleto invalido.'
            );
        }

        if ($auditLogId !== null && !$this->validId($auditLogId)) {
            throw new InvalidArgumentException(
                'Identificador de auditoria invalido.'
            );
        }

        $result = match ($reason) {
            'ACCESS_GRANTED' => 'accepted',
            'ALREADY_USED' => 'used',
            'TICKET_CANCELLED' => 'cancelled',
            'WRONG_EVENT' => 'wrong_event',
            default => 'invalid',
        };

        $safeReasons = [
            'ACCESS_GRANTED',
            'ALREADY_USED',
            'TICKET_CANCELLED',
            'WRONG_EVENT',
            'INVALID_QR',
            'TICKET_NOT_FOUND',
            'INVALID_TICKET_STATUS',
            'EVENT_UNAVAILABLE',
            'ACCESS_NOT_STARTED',
            'ACCESS_EXPIRED',
            'ORDER_NOT_ELIGIBLE',
            'INCONSISTENT_TICKET',
        ];

        if (
            $result === 'accepted' &&
            ($ticketId === null || $auditLogId === null)
        ) {
            throw new InvalidArgumentException(
                'El acceso confirmado requiere boleto y auditoria.'
            );
        }

        return [
            'ticketId' => $ticketId,
            'eventId' => $eventId,
            'staffId' => $staffId,
            'actorId' => $staffId,
            'actorRole' => 'staff',
            'action' => 'qr_validation',
            'result' => $result,
            'reason' => in_array($reason, $safeReasons, true)
                ? $reason
                : 'INVALID_QR',
            'auditLogId' => $auditLogId,
            'scannedAt' => FieldValue::serverTimestamp(),
            'createdAt' => FieldValue::serverTimestamp(),
            'updatedAt' => FieldValue::serverTimestamp(),
            'schemaVersion' => 1,
        ];
    }

    public function recordAccepted(
        Transaction $transaction,
        FirestoreClient $firestore,
        string $eventId,
        string $staffId,
        string $ticketId,
        string $auditLogId
    ): string {
        $scanId = hash(
            'sha256',
            'accepted-scan:' . $ticketId
        );

        $reference = $firestore
            ->collection('ticket_scans')
            ->document($scanId);

        $transaction->create(
            $reference,
            $this->prepare(
                $eventId,
                $staffId,
                $ticketId,
                'ACCESS_GRANTED',
                $auditLogId
            )
        );

        return $scanId;
    }

    public function recordRejected(
        FirestoreClient $firestore,
        string $eventId,
        string $staffId,
        ?string $ticketId,
        string $reason
    ): bool {
        if ($reason === 'ACCESS_GRANTED') {
            return false;
        }

        try {
            $data = $this->prepare(
                $eventId,
                $staffId,
                $ticketId,
                $reason
            );

            $firestore
                ->collection('ticket_scans')
                ->newDocument()
                ->create($data);

            return true;
        } catch (Throwable $exception) {
            Log::warning(
                'No fue posible registrar el intento de acceso',
                [
                    'exception' => get_class($exception),
                ]
            );

            return false;
        }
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