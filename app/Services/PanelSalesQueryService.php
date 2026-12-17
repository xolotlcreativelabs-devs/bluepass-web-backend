<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeInterface;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Generator;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use InvalidArgumentException;
use OutOfBoundsException;
use OverflowException;

class PanelSalesQueryService
{
    private const MAX_DOCUMENTS = 10000;

    public const TICKET_STATUSES = [
        'valid',
        'used',
        'cancelled',
        'unknown',
    ];

    public function __construct(
        private SalesReportService $reports,
        private ReportFilterService $filters,
        private FirestoreTransactionService $transactions
    ) {
    }

    public function tickets(
        FirestoreClient $firestore,
        ?string $sellerId,
        array $filters
    ): array {
        return $this->transactions->run(
            $firestore,
            function (Transaction $transaction) use (
                $firestore,
                $sellerId,
                $filters
            ): array {
                return $this->buildTicketsReport(
                    $transaction,
                    $firestore,
                    $sellerId,
                    $filters
                );
            }
        );
    }

    private function buildTicketsReport(
        Transaction $transaction,
        FirestoreClient $firestore,
        ?string $sellerId,
        array $filters
    ): array {
        $eventId = $filters['eventId'] ?? null;

        $this->filters->authorizeEvent(
            $firestore,
            $eventId,
            $sellerId,
            $transaction
        );

        $records = [];
        $contexts = [];
        $rejectedOrders = [];
        $scanned = 0;

        foreach (
            $this->ticketDocuments(
                $transaction,
                $firestore,
                $sellerId,
                $eventId
            ) as $document
        ) {
            if (!$document->exists()) {
                continue;
            }

            if (++$scanned > self::MAX_DOCUMENTS) {
                throw new OverflowException(
                    'La consulta supera el limite permitido.'
                );
            }

            $ticket = $document->data();

            if (!is_array($ticket)) {
                continue;
            }

            if (
                !$this->filters->matchesEventId(
                    $ticket['eventId'] ?? null,
                    $filters
                ) ||
                !$this->filters->matchesTimestamp(
                    $ticket['issuedAt'] ?? null,
                    $filters
                )
            ) {
                continue;
            }

            $status = $this->ticketStatus($ticket);

            if (
                ($filters['status'] ?? null) !== null &&
                $status !== $filters['status']
            ) {
                continue;
            }

            $orderId = $ticket['orderId'] ?? null;

            if (
                !$this->validId($orderId) ||
                isset($rejectedOrders[$orderId])
            ) {
                continue;
            }

            if (!isset($contexts[$orderId])) {
                try {
                    $contexts[$orderId] =
                        $this->orderContext(
                            $transaction,
                            $firestore,
                            $sellerId,
                            $orderId
                        );

                } catch (
                    OutOfBoundsException |
                    DomainException $exception
                ) {
                    $rejectedOrders[$orderId] = true;

                    continue;
                }
            }

            $context = $contexts[$orderId];

            try {
                $this->validateTicket(
                    $document->id(),
                    $ticket,
                    $context['raw'],
                    $orderId
                );

            } catch (OutOfBoundsException $exception) {
                continue;
            }

            $records[] = $this->formatTicket(
                $document->id(),
                $ticket,
                $context['order'],
                $context['payment']
            );
        }

        usort(
            $records,
            static fn (array $a, array $b): int =>
                strcmp(
                    $b['issuedAt'] ?? '',
                    $a['issuedAt'] ?? ''
                ) ?: strcmp($a['id'], $b['id'])
        );

        $page = $filters['page'];
        $limit = $filters['limit'];

        $matched = count($records);
        $offset = ($page - 1) * $limit;

        $items = array_slice(
            $records,
            $offset,
            $limit
        );

        $hasMore =
            $offset + count($items) < $matched;

        return [
            'scope' => $sellerId === null
                ? 'admin'
                : 'seller',

            'records' => $items,
            'count' => count($items),

            'filters' => $this->filters->publicFilters(
                $filters,
                true
            ),

            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'matched' => $matched,
                'hasMore' => $hasMore,
                'nextPage' => $hasMore
                    ? $page + 1
                    : null,
            ],

            'paymentVerification' => [
                'source' => 'internal_records',
                'providerReconciled' => false,
            ],
        ];
    }

    private function ticketDocuments(
        Transaction $transaction,
        FirestoreClient $firestore,
        ?string $sellerId,
        ?string $eventId
    ): Generator {
        $tickets = $firestore->collection('tickets');

        // Consulta de un evento especifico.
        if ($eventId !== null) {
            yield from $transaction->runQuery(
                $tickets
                    ->where('eventId', '=', $eventId)
                    ->limit(self::MAX_DOCUMENTS + 1)
            );

            return;
        }

        // Administracion puede consultar todos los eventos.
        if ($sellerId === null) {
            yield from $transaction->runQuery(
                $tickets->limit(
                    self::MAX_DOCUMENTS + 1
                )
            );

            return;
        }

        // El vendedor solo explora boletos de eventos propios.
        $events = $transaction->runQuery(
            $firestore
                ->collection('events')
                ->where('sellerId', '=', $sellerId)
                ->limit(self::MAX_DOCUMENTS + 1)
        );

        $eventCount = 0;

        foreach ($events as $event) {
            if (!$event->exists()) {
                continue;
            }

            if (++$eventCount > self::MAX_DOCUMENTS) {
                throw new OverflowException(
                    'La cantidad de eventos supera el limite permitido.'
                );
            }

            $data = $event->data();

            if (
                !is_array($data) ||
                ($data['sellerId'] ?? null) !== $sellerId ||
                !$this->validId($event->id())
            ) {
                continue;
            }

            yield from $transaction->runQuery(
                $tickets
                    ->where(
                        'eventId',
                        '=',
                        $event->id()
                    )
                    ->limit(
                        self::MAX_DOCUMENTS + 1
                    )
            );
        }
    }

    public function ticket(
        FirestoreClient $firestore,
        ?string $sellerId,
        string $ticketId
    ): array {
        return $this->transactions->run(
            $firestore,
            function (Transaction $transaction) use (
                $firestore,
                $sellerId,
                $ticketId
            ): array {
                $ticket = $this->read(
                    $transaction,
                    $firestore,
                    'tickets',
                    $ticketId
                );

                $orderId = $ticket['orderId'] ?? null;

                if (!$this->validId($orderId)) {
                    throw new OutOfBoundsException();
                }

                $context = $this->orderContext(
                    $transaction,
                    $firestore,
                    $sellerId,
                    $orderId
                );

                $this->validateTicket(
                    $ticketId,
                    $ticket,
                    $context['raw'],
                    $orderId
                );

                return $this->formatTicket(
                    $ticketId,
                    $ticket,
                    $context['order'],
                    $context['payment']
                );
            }
        );
    }

    public function order(
        FirestoreClient $firestore,
        ?string $sellerId,
        string $orderId
    ): array {
        return $this->transactions->run(
            $firestore,
            function (Transaction $transaction) use (
                $firestore,
                $sellerId,
                $orderId
            ): array {
                $context = $this->orderContext(
                    $transaction,
                    $firestore,
                    $sellerId,
                    $orderId
                );

                $tickets = [];

                $issuedIds =
                    $context['raw']['issuedTicketIds']
                    ?? [];

                if (
                    !is_array($issuedIds) ||
                    !array_is_list($issuedIds) ||
                    count($issuedIds) > 10
                ) {
                    throw new DomainException(
                        'El pedido contiene entradas inconsistentes.',
                        409
                    );
                }

                foreach ($issuedIds as $ticketId) {
                    try {
                        $ticket = $this->read(
                            $transaction,
                            $firestore,
                            'tickets',
                            $ticketId
                        );

                        $this->validateTicket(
                            $ticketId,
                            $ticket,
                            $context['raw'],
                            $orderId
                        );

                    } catch (
                        OutOfBoundsException $exception
                    ) {
                        throw new DomainException(
                            'El pedido contiene entradas inconsistentes.',
                            409
                        );
                    }

                    $tickets[] = $this->formatTicket(
                        $ticketId,
                        $ticket,
                        $context['order'],
                        $context['payment']
                    );
                }

                return [
                    'order' => $context['order'],
                    'payment' => $context['payment'],
                    'tickets' => $tickets,
                ];
            }
        );
    }

    public function receipt(
        FirestoreClient $firestore,
        ?string $sellerId,
        string $orderId
    ): array {
        return $this->transactions->run(
            $firestore,
            function (Transaction $transaction) use (
                $firestore,
                $sellerId,
                $orderId
            ): array {
                $context = $this->orderContext(
                    $transaction,
                    $firestore,
                    $sellerId,
                    $orderId
                );

                if (
                    $context['order']['orderStatus']
                        !== 'paid' ||
                    $context['payment']['status']
                        !== 'confirmed'
                ) {
                    throw new DomainException(
                        'El comprobante no tiene evidencia interna de pago valida.',
                        409
                    );
                }

                $receipt = app(
                    OrderReceiptService::class
                )->build(
                    $orderId,
                    $context['raw']
                );

                unset($receipt['buyer']);

                $receipt['sellerId'] =
                    $context['order']['sellerId'];

                $receipt['channel'] =
                    $context['order']['channel'];

                $receipt['payment'] =
                    $context['payment'];

                $receipt['paymentVerification'] = [
                    'source' => 'internal_records',
                    'providerReconciled' => false,
                ];

                return $receipt;
            }
        );
    }

    private function orderContext(
        Transaction $transaction,
        FirestoreClient $firestore,
        ?string $sellerId,
        string $orderId
    ): array {
        $order = $this->read(
            $transaction,
            $firestore,
            'orders',
            $orderId
        );

        if (
            $sellerId !== null &&
            ($order['sellerId'] ?? null) !== $sellerId
        ) {
            throw new OutOfBoundsException();
        }

        $eventId = $order['eventId'] ?? null;

        if (!$this->validId($eventId)) {
            throw new OutOfBoundsException();
        }

        $this->filters->authorizeEvent(
            $firestore,
            $eventId,
            $sellerId,
            $transaction
        );

        $record = $this->reports->describeOrder(
            $firestore,
            $orderId,
            $order,
            $transaction
        );

        $payment = [
            'status' => $record['paymentStatus'],

            'amount' =>
                $record['paymentStatus'] === 'confirmed'
                    ? $record['total']
                    : null,

            'currency' => $record['currency'],
            'paidAt' => $record['paidAt'],
            'source' => 'internal_records',
            'providerReconciled' => false,

            'details' =>
                $record['paymentDetails'] ?? null,
        ];

        return [
            'raw' => $order,
            'order' => $record,
            'payment' => $payment,
        ];
    }

    private function validateTicket(
        string $ticketId,
        array $ticket,
        array $order,
        string $orderId
    ): void {
        $ids = $order['issuedTicketIds'] ?? null;
        $position = $ticket['position'] ?? null;
        $quantity = $order['quantity'] ?? null;

        if (
            ($ticket['orderId'] ?? null) !== $orderId ||
            ($ticket['eventId'] ?? null) !==
                ($order['eventId'] ?? null) ||
            !$this->validId($order['userId'] ?? null) ||
            ($ticket['userId'] ?? null) !==
                $order['userId'] ||
            !$this->validId(
                $ticket['ticketTypeId'] ?? null
            ) ||
            !is_int($quantity) ||
            $quantity < 1 ||
            $quantity > 10 ||
            !is_array($ids) ||
            !array_is_list($ids) ||
            count($ids) !== $quantity ||
            !is_int($position) ||
            $position < 1 ||
            $position > $quantity ||
            ($ids[$position - 1] ?? null) !== $ticketId
        ) {
            throw new OutOfBoundsException();
        }

        // BLUEPASS_PANEL_ACCESS_PRESENTATION

        try {
            app(
                CommercialAccessPresenter::class
            )->validateTicketOrder($ticket, $order);
        } catch (DomainException $exception) {
            throw new OutOfBoundsException();
        }

        $issuedAt = $this->readDate(
            $ticket['issuedAt'] ?? null
        );

        if (
            $issuedAt === null ||
            $issuedAt > new DateTimeImmutable()
        ) {
            throw new OutOfBoundsException();
        }

        $expected = app(TicketIdGenerator::class)
            ->generateForOrder(
                $orderId,
                $quantity
            );

        if ($ids !== $expected) {
            throw new OutOfBoundsException();
        }

        try {
            $items = app(ReservationItems::class)
                ->fromReservation($order);

        } catch (InvalidArgumentException $exception) {
            throw new OutOfBoundsException();
        }

        $expectedTypes = [];

        foreach ($items as $item) {
            for (
                $i = 0;
                $i < $item['quantity'];
                $i++
            ) {
                $expectedTypes[] =
                    $item['ticketTypeId'];
            }
        }

        if (
            ($expectedTypes[$position - 1] ?? null)
                !== $ticket['ticketTypeId']
        ) {
            throw new OutOfBoundsException();
        }

        if (
            array_key_exists('ticketTypeId', $order) &&
            (
                !$this->validId(
                    $order['ticketTypeId']
                ) ||
                count($items) !== 1 ||
                $items[0]['ticketTypeId']
                    !== $order['ticketTypeId']
            )
        ) {
            throw new OutOfBoundsException();
        }
    }

    private function formatTicket(
        string $ticketId,
        array $ticket,
        array $order,
        array $payment
    ): array {
        return [
            ...app(
                CommercialAccessPresenter::class
            )->ticket($ticket),

            'id' => $ticketId,
            'orderId' => $ticket['orderId'],
            'eventId' => $ticket['eventId'],
            'ticketTypeId' => $ticket['ticketTypeId'],
            'position' => $ticket['position'],
            'status' => $this->ticketStatus($ticket),

            'issuedAt' => $this->formatDate(
                $ticket['issuedAt'] ?? null
            ),

            'usedAt' => $this->formatDate(
                $ticket['usedAt'] ?? null
            ),

            'order' => $order,
            'payment' => $payment,
        ];
    }

    private function ticketStatus(array $ticket): string
    {
        $status = $ticket['status'] ?? null;

        return in_array(
            $status,
            self::TICKET_STATUSES,
            true
        ) ? $status : 'unknown';
    }

    private function read(
        Transaction $transaction,
        FirestoreClient $firestore,
        string $collection,
        mixed $id
    ): array {
        if (!$this->validId($id)) {
            throw new OutOfBoundsException();
        }

        $snapshot = $transaction->snapshot(
            $firestore
                ->collection($collection)
                ->document($id)
        );

        if (!$snapshot->exists()) {
            throw new OutOfBoundsException();
        }

        $data = $snapshot->data();

        if (!is_array($data)) {
            throw new OutOfBoundsException();
        }

        return $data;
    }

    private function validId(mixed $id): bool
    {
        return is_string($id) &&
            preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $id
            ) === 1;
    }

    private function readDate(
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
        return $this->readDate($value)
            ?->setTimezone(new DateTimeZone('UTC'))
            ->format(DateTimeInterface::ATOM);
    }
}