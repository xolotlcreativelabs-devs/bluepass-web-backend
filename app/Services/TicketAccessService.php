<?php

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use InvalidArgumentException;
use Throwable;

class TicketAccessService
{
    public function __construct(
        private FirestoreTransactionService $transactions,
        private TicketQrToken $qrToken,
        private TicketIdGenerator $idGenerator,
        private ReservationItems $reservationItems,
        private AccessReportService $reports
    ) {
    }

    /**
     * Validar una entrada y registrar su uso una sola vez.
     */
    public function validate(
        FirestoreClient $firestore,
        string $staffId,
        string $eventId,
        string $token
    ): array {
        if (
            !$this->validId($staffId) ||
            !$this->validId($eventId)
        ) {
            return $this->reject(
                422,
                'INVALID_IDENTIFIER',
                'Los identificadores no son validos.'
            );
        }

        // Comprobar los permisos antes de buscar el QR.
        $authorization = $this->transactions->run(
            $firestore,
            fn (Transaction $transaction): array =>
                $this->authorizeEvent(
                    $transaction,
                    $firestore,
                    $staffId,
                    $eventId
                )
        );

        if ($authorization['code'] !== 200) {
            return $authorization;
        }

        if (preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1) {
            return $this->withCounts(
                $firestore,
                $staffId,
                $eventId,
                $this->reject(
                    422,
                    'INVALID_QR',
                    'El codigo QR no tiene un formato valido.'
                )
            );
        }

        $hash = $this->qrToken->hash($token);

        // Buscar la credencial por su huella, nunca por el token.
        $matches = [];

        foreach (
            $firestore->collection('tickets')
                ->where('qrTokenHash', '=', $hash)
                ->limit(2)
                ->documents() as $snapshot
        ) {
            if ($snapshot->exists()) {
                $matches[] = $snapshot->reference();
            }
        }

        if (count($matches) !== 1) {
            return $this->withCounts(
                $firestore,
                $staffId,
                $eventId,
                $this->reject(
                    404,
                    'TICKET_NOT_FOUND',
                    'No se encontro una entrada autentica.'
                )
            );
        }

        $ticketRef = $matches[0];

        $result = $this->transactions->run(
            $firestore,
            function (Transaction $transaction) use (
                $firestore,
                $staffId,
                $eventId,
                $ticketRef,
                $token
            ): array {
                // Revalidar los permisos dentro de la transaccion.
                $authorization = $this->authorizeEvent(
                    $transaction,
                    $firestore,
                    $staffId,
                    $eventId
                );

                if ($authorization['code'] !== 200) {
                    return $authorization;
                }

                $event = $authorization['event'];
                $sellerId = $event['sellerId'];

                $snapshot = $transaction->snapshot($ticketRef);

                if (!$snapshot->exists()) {
                    return $this->reject(
                        404,
                        'TICKET_NOT_FOUND',
                        'La entrada no existe.'
                    );
                }

                $ticket = $snapshot->data();

                $storedHash = $ticket['qrTokenHash'] ?? null;

                if (
                    !is_string($storedHash) ||
                    !$this->qrToken->verify($token, $storedHash)
                ) {
                    return $this->reject(
                        404,
                        'INVALID_QR',
                        'La credencial QR no es autentica.'
                    );
                }

                if (($ticket['eventId'] ?? null) !== $eventId) {
                    return $this->reject(
                        409,
                        'WRONG_EVENT',
                        'La entrada pertenece a otro evento.'
                    ) + ['_auditTicketId' => $snapshot->id()];
                }

                $status = $ticket['status'] ?? null;

                if ($status === 'used') {
                    return $this->reject(
                        409,
                        'ALREADY_USED',
                        'La entrada ya fue utilizada.'
                    ) + ['_auditTicketId' => $snapshot->id()];
                }

                if ($status === 'cancelled') {
                    return $this->reject(
                        409,
                        'TICKET_CANCELLED',
                        'La entrada esta cancelada.'
                    ) + ['_auditTicketId' => $snapshot->id()];
                }

                if (
                    $status !== 'valid' ||
                    ($ticket['usedAt'] ?? null) !== null
                ) {
                    return $this->reject(
                        409,
                        'INVALID_TICKET_STATUS',
                        'La entrada no se encuentra disponible.'
                    ) + ['_auditTicketId' => $snapshot->id()];
                }

                // Comprobar la vigencia del evento.
                $now = new DateTimeImmutable();

                $start = $this->readDate($event['date'] ?? null);
                $end = $this->readDate($event['endAt'] ?? null);

                if (
                    ($event['status'] ?? null) !== 'published' ||
                    $start === null ||
                    $end === null ||
                    $end <= $start
                ) {
                    return $this->reject(
                        409,
                        'EVENT_UNAVAILABLE',
                        'El evento no esta disponible para accesos.'
                    ) + ['_auditTicketId' => $snapshot->id()];
                }

                if ($now < $start) {
                    return $this->reject(
                        409,
                        'ACCESS_NOT_STARTED',
                        'El periodo de acceso aun no comienza.'
                    ) + ['_auditTicketId' => $snapshot->id()];
                }

                if ($now >= $end) {
                    return $this->reject(
                        409,
                        'ACCESS_EXPIRED',
                        'El periodo de acceso ha finalizado.'
                    ) + ['_auditTicketId' => $snapshot->id()];
                }

                $orderId = $ticket['orderId'] ?? null;
                $typeId = $ticket['ticketTypeId'] ?? null;
                $userId = $ticket['userId'] ?? null;
                $position = $ticket['position'] ?? null;

                if (
                    !$this->validId($orderId) ||
                    !$this->validId($typeId) ||
                    !$this->validId($userId) ||
                    !is_int($position) ||
                    $position < 1 ||
                    $position > 10 ||
                    (
                        array_key_exists('sellerId', $ticket) &&
                        $ticket['sellerId'] !== $sellerId
                    )
                ) {
                    return $this->inconsistentTicket() + ['_auditTicketId' => $snapshot->id()];
                }

                $ticketId = $snapshot->id();

                if (
                    $this->idGenerator->generate(
                        $orderId,
                        $position
                    ) !== $ticketId
                ) {
                    return $this->inconsistentTicket() + ['_auditTicketId' => $snapshot->id()];
                }

                // Verificar el pedido asociado.
                $orderSnapshot = $transaction->snapshot(
                    $firestore->collection('orders')
                        ->document($orderId)
                );

                if (!$orderSnapshot->exists()) {
                    return $this->inconsistentTicket() + ['_auditTicketId' => $snapshot->id()];
                }

                $order = $orderSnapshot->data();

                if (
                    ($order['status'] ?? null) !== 'paid' ||
                    ($order['eventId'] ?? null) !== $eventId ||
                    ($order['sellerId'] ?? null) !== $sellerId ||
                    ($order['userId'] ?? null) !== $userId
                ) {
                    return $this->reject(
                        409,
                        'ORDER_NOT_ELIGIBLE',
                        'El pedido no autoriza el acceso.'
                    ) + ['_auditTicketId' => $snapshot->id()];
                }

                $quantity = $order['quantity'] ?? null;
                $issuedIds = $order['issuedTicketIds'] ?? null;

                if (
                    !is_int($quantity) ||
                    $quantity < 1 ||
                    $quantity > 10 ||
                    !is_array($issuedIds) ||
                    !array_is_list($issuedIds) ||
                    $issuedIds !== $this->idGenerator
                        ->generateForOrder($orderId, $quantity) ||
                    ($issuedIds[$position - 1] ?? null) !== $ticketId
                ) {
                    return $this->inconsistentTicket() + ['_auditTicketId' => $snapshot->id()];
                }

                // Verificar que la referencia de pago este registrada.
                $paymentReference = $order['paymentReference'] ?? null;

                if (
                    !is_string($paymentReference) ||
                    preg_match(
                        '/\A[A-Za-z0-9._-]{8,128}\z/',
                        $paymentReference
                    ) !== 1
                ) {
                    return $this->inconsistentTicket() + ['_auditTicketId' => $snapshot->id()];
                }

                $paymentSnapshot = $transaction->snapshot(
                    $firestore->collection('paymentReferences')
                        ->document(hash('sha256', $paymentReference))
                );

                if (!$paymentSnapshot->exists()) {
                    return $this->inconsistentTicket() + ['_auditTicketId' => $snapshot->id()];
                }

                $payment = $paymentSnapshot->data();

                if (
                    ($payment['orderId'] ?? null) !== $orderId ||
                    ($payment['paymentReference'] ?? null)
                        !== $paymentReference
                ) {
                    return $this->inconsistentTicket() + ['_auditTicketId' => $snapshot->id()];
                }

                // Comprobar las categorias compradas.
                try {
                    $items = $this->reservationItems
                        ->fromReservation($order);
                } catch (InvalidArgumentException $exception) {
                    return $this->inconsistentTicket() + ['_auditTicketId' => $snapshot->id()];
                }

                // Comprobar la categoria exacta de cada posicion.
                $expectedTypes = [];

                foreach ($items as $item) {
                    for ($i = 0; $i < $item['quantity']; $i++) {
                        $expectedTypes[] = $item['ticketTypeId'];
                    }
                }

                if (
                    count($expectedTypes) !== $quantity ||
                    ($expectedTypes[$position - 1] ?? null) !== $typeId
                ) {
                    return $this->inconsistentTicket() + ['_auditTicketId' => $snapshot->id()];
                }

                // Comprobar la compatibilidad del formato tradicional.
                if (
                    array_key_exists('ticketTypeId', $order) &&
                    (
                        count($items) !== 1 ||
                        $order['ticketTypeId'] !== $typeId
                    )
                ) {
                    return $this->inconsistentTicket() + ['_auditTicketId' => $snapshot->id()];
                }

                // Comprobar que exista el tipo de boleto.
                $typeSnapshot = $transaction->snapshot(
                    $firestore->collection('events')
                        ->document($eventId)
                        ->collection('ticketTypes')
                        ->document($typeId)
                );

                if (!$typeSnapshot->exists()) {
                    return $this->inconsistentTicket() + ['_auditTicketId' => $snapshot->id()];
                }

                $issuedAt = $this->readDate(
                    $ticket['issuedAt'] ?? null
                );

                $paidAt = $this->readDate(
                    $order['paidAt'] ?? null
                );

                if (
                    $issuedAt === null ||
                    $paidAt === null ||
                    $issuedAt > $now ||
                    $paidAt > $issuedAt
                ) {
                    return $this->inconsistentTicket() + ['_auditTicketId' => $snapshot->id()];
                }

                // Preparar una auditoria unica por entrada.
                $auditRef = $firestore
                    ->collection('audit_logs')
                    ->document(
                        hash(
                            'sha256',
                            'ticket-access:' . $ticketId
                        )
                    );

                if ($transaction->snapshot($auditRef)->exists()) {
                    return $this->inconsistentTicket();
                }

                $timestamp = new Timestamp($now);

                // Registrar el acceso sin modificar inventario.
                $transaction->update($ticketRef, [
                    [
                        'path' => 'status',
                        'value' => 'used',
                    ],
                    [
                        'path' => 'usedAt',
                        'value' => $timestamp,
                    ],
                    [
                        'path' => 'usedBy',
                        'value' => $staffId,
                    ],
                    [
                        'path' => 'updatedAt',
                        'value' => $timestamp,
                    ],
                ]);

                // Registrar el escaneo en la misma transaccion.
                $scanId = (new TicketScanService())->recordAccepted(
                    $transaction,
                    $firestore,
                    $eventId,
                    $staffId,
                    $ticketId,
                    $auditRef->id()
                );

                // Guardar la auditoria en la misma transaccion.
                $transaction->create($auditRef, [
                    'action' => 'access_confirmed',
                    'scanId' => $scanId,
                    'result' => 'success',
                    'schemaVersion' => 1,
                    'resourceType' => 'tickets',
                    'resourceId' => $ticketId,
                    'actorId' => $staffId,
                    'actorRole' => 'staff',
                    'eventId' => $eventId,
                    'sellerId' => $sellerId,
                    'previousStatus' => 'valid',
                    'newStatus' => 'used',
                    'changedFields' => [
                        'status',
                        'usedAt',
                        'usedBy',
                    ],
                    'createdAt' => $timestamp,
                ]);

                return [
                    'code' => 200,
                    'accepted' => true,
                    'reason' => 'ACCESS_GRANTED',
                    'message' => 'Acceso confirmado correctamente.',
                    'eventId' => $eventId,
                    'ticket' => [
                        'id' => $ticketId,
                        'ticketTypeId' => $typeId,
                        'status' => 'used',
                        'usedAt' => $now->format(
                            DateTimeInterface::ATOM
                        ),
                    ],
                ];
            }
        );

        // La transaccion ya termino antes de confirmar el acceso.
        return $this->withCounts(
            $firestore,
            $staffId,
            $eventId,
            $result
        );
    }

    /**
     * Consultar los conteos del evento autorizado.
     */
    public function counts(
        FirestoreClient $firestore,
        string $staffId,
        string $eventId
    ): array {
        if (
            !$this->validId($staffId) ||
            !$this->validId($eventId)
        ) {
            return $this->reject(
                422,
                'INVALID_IDENTIFIER',
                'Los identificadores no son validos.'
            );
        }

        $authorization = $this->transactions->run(
            $firestore,
            fn (Transaction $transaction): array =>
                $this->authorizeEvent(
                    $transaction,
                    $firestore,
                    $staffId,
                    $eventId
                )
        );

        if ($authorization['code'] !== 200) {
            return $authorization;
        }

        $sellerId = $authorization['event']['sellerId'];

        // Reutilizar los criterios del reporte de accesos.
        $report = $this->reports->generate(
            $firestore,
            $sellerId,
            1,
            1,
            ['eventId' => $eventId, 'strictScanner' => true]
        );

        $summary = $report['summary'];

        // Comprobar nuevamente los permisos antes de responder.
        $current = $this->transactions->run(
            $firestore,
            fn (Transaction $transaction): array =>
                $this->authorizeEvent(
                    $transaction,
                    $firestore,
                    $staffId,
                    $eventId
                )
        );

        if ($current['code'] !== 200) {
            return $current;
        }

        if (
            $current['event']['sellerId'] !== $sellerId
        ) {
            return $this->reject(
                403,
                'EVENT_NOT_AUTHORIZED',
                'No tienes acceso a este evento.'
            );
        }

        return [
            'code' => 200,
            'message' => 'Conteos consultados correctamente.',
            'eventId' => $eventId,
            'counts' => [
                'sold' => $summary['eligibleTickets'],
                'used' => $summary['usedTickets'],
                'pending' => $summary['validTickets'],
                'cancelled' => $summary['cancelledTickets'],
                'inconsistent' => $summary['inconsistentTickets'],
                'unknown' => $summary['unknownTickets'],
                'isConsistent' => $summary['isConsistent'],
            ],
            'generatedAt' => $report['generatedAt'],
            'atomicSnapshot' => false,
        ];
    }

    /**
     * Verificar identidad, evento y asignacion activa.
     */
    public function scanHistory(
        FirestoreClient $firestore,
        string $staffId,
        string $eventId,
        int $limit = 20,
        ?string $cursor = null
    ): array {
        if (
            !$this->validId($staffId) ||
            !$this->validId($eventId)
        ) {
            return $this->reject(
                422,
                'INVALID_IDENTIFIER',
                'Los identificadores no son validos.'
            );
        }

        $authorization = $this->transactions->run(
            $firestore,
            fn (Transaction $transaction): array =>
                $this->authorizeEvent(
                    $transaction,
                    $firestore,
                    $staffId,
                    $eventId
                )
        );

        if ($authorization['code'] !== 200) {
            return $authorization;
        }

        $sellerId = $authorization['event']['sellerId'];

        $history = (new TicketScanHistoryService())
            ->listing(
                $firestore,
                $eventId,
                $limit,
                $cursor
            );

        $current = $this->transactions->run(
            $firestore,
            fn (Transaction $transaction): array =>
                $this->authorizeEvent(
                    $transaction,
                    $firestore,
                    $staffId,
                    $eventId
                )
        );

        if ($current['code'] !== 200) {
            return $current;
        }

        if ($current['event']['sellerId'] !== $sellerId) {
            return $this->reject(
                403,
                'EVENT_NOT_AUTHORIZED',
                'No tienes acceso a este evento.'
            );
        }

        return ['code' => 200] + $history;
    }

    private function authorizeEvent(
        Transaction $transaction,
        FirestoreClient $firestore,
        string $staffId,
        string $eventId
    ): array {
        $staffSnapshot = $transaction->snapshot(
            $firestore->collection('users')->document($staffId)
        );

        $staff = $staffSnapshot->exists()
            ? $staffSnapshot->data()
            : [];

        if (
            ($staff['authSubject'] ?? null) !== $staffId ||
            ($staff['role'] ?? null) !== 'staff' ||
            ($staff['status'] ?? null) !== 'active'
        ) {
            return $this->reject(
                403,
                'STAFF_NOT_AUTHORIZED',
                'Personal de acceso no autorizado.'
            );
        }

        $eventRef = $firestore
            ->collection('events')
            ->document($eventId);

        $eventSnapshot = $transaction->snapshot($eventRef);

        $assignmentSnapshot = $transaction->snapshot(
            $eventRef->collection('staffAssignments')
                ->document($staffId)
        );

        if (
            !$eventSnapshot->exists() ||
            !$assignmentSnapshot->exists()
        ) {
            return $this->reject(
                403,
                'EVENT_NOT_AUTHORIZED',
                'No tienes acceso a este evento.'
            );
        }

        $event = $eventSnapshot->data();
        $assignment = $assignmentSnapshot->data();
        $sellerId = $event['sellerId'] ?? null;

        if (
            !$this->validId($sellerId) ||
            ($assignment['eventId'] ?? null) !== $eventId ||
            ($assignment['sellerId'] ?? null) !== $sellerId ||
            ($assignment['staffId'] ?? null) !== $staffId ||
            ($assignment['status'] ?? null) !== 'active' ||
            !$this->validId($assignment['assignedBy'] ?? null)
        ) {
            return $this->reject(
                403,
                'EVENT_NOT_AUTHORIZED',
                'No tienes una asignacion activa.'
            );
        }

        $sellerSnapshot = $transaction->snapshot(
            $firestore->collection('users')
                ->document($sellerId)
        );

        $seller = $sellerSnapshot->exists()
            ? $sellerSnapshot->data()
            : [];

        if (
            ($seller['authSubject'] ?? null) !== $sellerId ||
            ($seller['role'] ?? null) !== 'seller' ||
            ($seller['status'] ?? null) !== 'active'
        ) {
            return $this->reject(
                403,
                'EVENT_NOT_AUTHORIZED',
                'El organizador no esta activo.'
            );
        }

        return [
            'code' => 200,
            'event' => $event,
        ];
    }

    /**
     * Incorporar conteos sin alterar el resultado del acceso.
     */
    private function withCounts(
        FirestoreClient $firestore,
        string $staffId,
        string $eventId,
        array $result
    ): array {
        $result['counts'] = null;
        $result['countsAvailable'] = false;

        // Registrar intentos rechazados de personal autorizado.
        if (
            ($result['accepted'] ?? null) === false &&
            in_array($result['code'], [404, 409, 422], true)
        ) {
            (new TicketScanService())->recordRejected(
                $firestore,
                $eventId,
                $staffId,
                $this->validId($result['_auditTicketId'] ?? null)
                    ? $result['_auditTicketId']
                    : null,
                $result['reason'] ?? 'INVALID_QR'
            );
        }

        // No exponer identificadores internos en la respuesta.
        unset($result['_auditTicketId']);

        if (in_array($result['code'], [401, 403], true)) {
            return $result;
        }

        try {
            $counts = $this->counts(
                $firestore,
                $staffId,
                $eventId
            );

            if ($counts['code'] === 200) {
                $result['counts'] = $counts['counts'];
                $result['countsAvailable'] = true;
                $result['countsGeneratedAt'] =
                    $counts['generatedAt'];
            }
        } catch (Throwable $exception) {
            // No convertir un acceso registrado en un rechazo.
            // El cliente podra consultar los conteos nuevamente.
            \Illuminate\Support\Facades\Log::warning(
                'No fue posible actualizar los conteos de acceso',
                ['exception' => get_class($exception)]
            );
        }

        return $result;
    }

    private function inconsistentTicket(): array
    {
        return $this->reject(
            409,
            'INCONSISTENT_TICKET',
            'La entrada requiere revision.'
        );
    }

    private function reject(
        int $code,
        string $reason,
        string $message
    ): array {
        return [
            'code' => $code,
            'accepted' => false,
            'reason' => $reason,
            'message' => $message,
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

    private function readDate(mixed $value): ?DateTimeImmutable
    {
        if ($value instanceof Timestamp) {
            $value = $value->get();
        }

        return $value instanceof DateTimeInterface
            ? DateTimeImmutable::createFromInterface($value)
            : null;
    }
}