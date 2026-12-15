<?php

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use InvalidArgumentException;
use OverflowException;

class AccessReportService
{
    private const MAX_DOCUMENTS = 10000;

    /**
     * Generar los indicadores de utilizacion de boletos.
     */
    public function generate(
        FirestoreClient $firestore,
        ?string $sellerId,
        int $page,
        int $limit,
        array $filters = []
    ): array {
        $now = new DateTimeImmutable();

        $filterService = new ReportFilterService();

        $requestedEvent = $filters['eventId'] ?? null;

        $filterService->authorizeEvent(
            $firestore,
            $requestedEvent,
            $sellerId
        );

        $summary = $this->emptyCounters();

        $summary['totalEvents'] = 0;

        $records = [];
        $scanned = 0;

        $query = $firestore->collection('events');

        if ($sellerId !== null) {
            $query = $query->where(
                'sellerId',
                '=',
                $sellerId
            );
        }

        // Consultar directamente el evento seleccionado.
        if ($requestedEvent !== null) {
            $events = [
                $firestore->collection('events')
                    ->document($requestedEvent)
                    ->snapshot(),
            ];

            $this->registerRead($scanned);
        } else {
            $events = $this->documents(
                $query,
                $scanned
            );
        }

        foreach ($events as $eventSnapshot) {
            if (!$eventSnapshot->exists()) {
                continue;
            }

            $eventId = $eventSnapshot->id();
            $event = $eventSnapshot->data();

            if (
                !is_array($event) ||
                !$this->validId($eventId)
            ) {
                continue;
            }

            // Comprobar el alcance autorizado.
            if (
                $sellerId !== null &&
                ($event['sellerId'] ?? null) !== $sellerId
            ) {
                continue;
            }

            if (!$filterService->matchesEventId(
                $eventId,
                $filters
            )) {
                continue;
            }

            $summary['totalEvents']++;

            $eventOwner = $event['sellerId'] ?? null;

            $eventDocument = $firestore
                ->collection('events')
                ->document($eventId);

            $eventRecord = array_merge([
                'eventId' => $eventId,
                'eventName' => is_string(
                    $event['name'] ?? null
                ) ? $event['name'] : null,
                'sellerId' => $this->validId($eventOwner)
                    ? $eventOwner
                    : null,
            ], $this->emptyCounters());

            $types = [];
            $orderCache = [];
            $classifiedTickets = [];
            $recognizedQuantities = [];

            // Preparar los tipos de boleto del evento.
            foreach (
                $this->documents(
                    $eventDocument->collection('ticketTypes'),
                    $scanned
                ) as $typeSnapshot
            ) {
                $typeId = $typeSnapshot->id();
                $type = $typeSnapshot->data();

                if (
                    !$this->validId($typeId) ||
                    !is_array($type)
                ) {
                    continue;
                }

                $types[$typeId] = array_merge([
                    'ticketTypeId' => $typeId,
                    'ticketTypeName' => is_string(
                        $type['name'] ?? null
                    ) ? $type['name'] : null,
                ], $this->emptyCounters());
            }

            // Consultar exclusivamente boletos del evento.
            $ticketQuery = $firestore
                ->collection('tickets')
                ->where('eventId', '=', $eventId);

            $ticketSnapshots = iterator_to_array(
                $this->documents(
                    $ticketQuery,
                    $scanned
                ),
                false
            );

            foreach (array_chunk($ticketSnapshots, 100) as $batch) {
                $this->preloadRelatedOrders(
                    $firestore,
                    $batch,
                    $types,
                    $eventId,
                    $eventOwner,
                    $orderCache,
                    $scanned
                );
            }

            foreach ($ticketSnapshots as $ticketSnapshot) {
                $ticket = $ticketSnapshot->data();

                $ticketId = $ticketSnapshot->id();

                $typeId = $ticket['ticketTypeId'] ?? null;

                $orderId = $ticket['orderId'] ?? null;

                $validType =
                    $this->validId($typeId) &&
                    isset($types[$typeId]);

                $classification = 'inconsistentTickets';

                if ($validType && is_array($ticket)) {
                    $classification = $this->classifyTicket(
                        $firestore,
                        $ticketId,
                        $ticket,
                        $eventId,
                        $eventOwner,
                        $now,
                        $orderCache,
                        $scanned,
                        ($filters['strictScanner'] ?? false) === true
                    );
                }

                // Contar boletos reconocidos por pedido y categoria.
                if (
                    $classification !== 'inconsistentTickets' &&
                    $this->validId($orderId) &&
                    $validType
                ) {
                    $recognizedQuantities[$orderId][$typeId] =
                        ($recognizedQuantities[$orderId][$typeId]
                            ?? 0) + 1;
                }

                $classifiedTickets[] = [
                    'orderId' => $this->validId($orderId)
                        ? $orderId
                        : null,
                    'ticketTypeId' => $validType
                        ? $typeId
                        : null,
                    'classification' => $classification,
                    'usedAt' => $ticket['usedAt'] ?? null,
                ];
            }

            // Detectar categorias con cantidades superiores
            // a las registradas en el pedido.
            $exceededCategories = $this->findExceededCategories(
                $recognizedQuantities,
                $orderCache
            );

            foreach ($classifiedTickets as $ticket) {
                $orderId = $ticket['orderId'];
                $typeId = $ticket['ticketTypeId'];

                $classification =
                    $ticket['classification'];

                if (
                    $orderId !== null &&
                    $typeId !== null &&
                    isset(
                        $exceededCategories[$orderId][$typeId]
                    )
                ) {
                    $classification = 'inconsistentTickets';
                }

                $eventRecord['totalTickets']++;

                $eventRecord[$classification]++;

                if ($typeId !== null) {
                    $types[$typeId]['totalTickets']++;

                    $types[$typeId][$classification]++;
                }

                // El periodo solo afecta el contador de utilizacion.
                if (
                    $classification === 'usedTickets' &&
                    $filterService->matchesTimestamp(
                        $ticket['usedAt'],
                        $filters
                    )
                ) {
                    $eventRecord['usedTicketsInPeriod']++;

                    if ($typeId !== null) {
                        $types[$typeId]['usedTicketsInPeriod']++;
                    }
                }
            }

            // Calcular indicadores por tipo.
            foreach ($types as $typeId => $type) {
                $types[$typeId] = $this->completeCounters(
                    $type
                );
            }

            ksort($types, SORT_STRING);

            $eventRecord['ticketTypes'] = array_values(
                $types
            );

            foreach ($this->counterFields() as $field) {
                $summary[$field] += $eventRecord[$field];
            }

            $records[] = $this->completeCounters(
                $eventRecord
            );
        }

        // Comprobar nuevamente el evento solicitado.
        $filterService->authorizeEvent(
            $firestore,
            $requestedEvent,
            $sellerId
        );

        $summary = $this->completeCounters($summary);

        // Ordenar eventos antes de paginar.
        usort(
            $records,
            static fn (array $first, array $second): int =>
                strcmp(
                    $first['eventId'],
                    $second['eventId']
                )
        );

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
            'generatedAt' => $now->format(
                DateTimeInterface::ATOM
            ),
            'scope' => $sellerId === null
                ? 'admin'
                : 'seller',
            'type' => 'access',
            'summary' => $summary,
            'records' => $items,
            'count' => count($items),
            'filters' => $filterService->publicFilters(
                $filters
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
            'periodPolicy' => [
                'timezone' => $filters['timezone']
                    ?? 'America/Mexico_City',
                'startInclusive' => true,
                'endDateInclusive' => true,
                'usageDateField' => 'usedAt',
                'periodCounter' => 'usedTicketsInPeriod',
                'generalCountersAreLifetime' => true,
                'accessRateIsLifetime' => true,
                'historicalStatusSnapshot' => false,
            ],
            'accessPolicy' => [
                'source' => 'tickets',
                'requiresPaidOrder' => true,
                'requiresValidUsageTimestamp' => true,
                'countsUniqueTicketDocuments' => true,
                'checksRecognizedCategoryQuantities' => true,
                'modifiesInventory' => false,
                'validatesQr' => false,
                'scannerVerified' => false,
                'providerReconciled' => false,
                'atomicSnapshot' => false,
            ],
        ];
    }

    /**
     * Clasificar un boleto segun sus datos registrados.
     */
    /**
     * Recuperar pedidos relacionados mediante lecturas
     * agrupadas exclusivamente durante el reporte actual.
     */
    private function preloadRelatedOrders(
        FirestoreClient $firestore,
        array $tickets,
        array $types,
        string $eventId,
        mixed $eventOwner,
        array &$orderCache,
        int &$scanned
    ): void {
        $references = [];
        $collection = null;

        foreach ($tickets as $snapshot) {
            $ticket = $snapshot->data();

            if (!is_array($ticket)) {
                continue;
            }

            $orderId = $ticket['orderId'] ?? null;
            $userId = $ticket['userId'] ?? null;
            $typeId = $ticket['ticketTypeId'] ?? null;
            $position = $ticket['position'] ?? null;

            if (
                !$this->validId($snapshot->id()) ||
                !$this->validId($eventOwner) ||
                !$this->validId($orderId) ||
                !$this->validId($userId) ||
                !$this->validId($typeId) ||
                !isset($types[$typeId]) ||
                ($ticket['eventId'] ?? null) !== $eventId ||
                !is_int($position) ||
                $position < 1 ||
                $position > 10
            ) {
                continue;
            }

            if (
                array_key_exists('sellerId', $ticket) &&
                $ticket['sellerId'] !== $eventOwner
            ) {
                continue;
            }

            if (
                array_key_exists($orderId, $orderCache) ||
                array_key_exists($orderId, $references)
            ) {
                continue;
            }

            $this->registerRead($scanned);

            $collection ??= $firestore->collection('orders');

            $references[$orderId] = $collection
                ->document($orderId);
        }

        if ($references === []) {
            return;
        }

        $snapshots = (new FirestoreBatchReadService())
            ->query($firestore, $references);

        foreach ($snapshots as $orderId => $snapshot) {
            $orderCache[$orderId] = $snapshot->exists()
                ? $snapshot->data()
                : null;
        }
    }

    private function classifyTicket(
        FirestoreClient $firestore,
        string $ticketId,
        array $ticket,
        string $eventId,
        mixed $eventOwner,
        DateTimeImmutable $now,
        array &$orderCache,
        int &$scanned,
        bool $strictScanner = false
    ): string {
        if (
            !$this->validId($ticketId) ||
            !$this->validId($eventOwner) ||
            ($ticket['eventId'] ?? null) !== $eventId
        ) {
            return 'inconsistentTickets';
        }

        $orderId = $ticket['orderId'] ?? null;
        $userId = $ticket['userId'] ?? null;
        $typeId = $ticket['ticketTypeId'] ?? null;
        $position = $ticket['position'] ?? null;

        if (
            !$this->validId($orderId) ||
            !$this->validId($userId) ||
            !$this->validId($typeId) ||
            !is_int($position) ||
            $position < 1 ||
            $position > 10
        ) {
            return 'inconsistentTickets';
        }

        if (
            array_key_exists('sellerId', $ticket) &&
            $ticket['sellerId'] !== $eventOwner
        ) {
            return 'inconsistentTickets';
        }

        // Consultar cada pedido una sola vez por evento.
        if (!array_key_exists($orderId, $orderCache)) {
            $this->registerRead($scanned);

            $snapshot = $firestore
                ->collection('orders')
                ->document($orderId)
                ->snapshot();

            $orderCache[$orderId] = $snapshot->exists()
                ? $snapshot->data()
                : null;
        }

        $order = $orderCache[$orderId];

        if (!is_array($order)) {
            return 'inconsistentTickets';
        }

        // Comprobar relacion entre boleto, pedido y evento.
        if (
            ($order['status'] ?? null) !== 'paid' ||
            ($order['eventId'] ?? null) !== $eventId ||
            ($order['sellerId'] ?? null) !== $eventOwner ||
            ($order['userId'] ?? null) !== $userId
        ) {
            return 'inconsistentTickets';
        }

        $quantity = $order['quantity'] ?? null;

        $issuedTicketIds =
            $order['issuedTicketIds'] ?? null;

        if (
            !is_int($quantity) ||
            $quantity < 1 ||
            $quantity > 10 ||
            !is_array($issuedTicketIds) ||
            !array_is_list($issuedTicketIds) ||
            count($issuedTicketIds) !== $quantity ||
            $position > $quantity
        ) {
            return 'inconsistentTickets';
        }

        $uniqueIds = [];

        foreach ($issuedTicketIds as $issuedId) {
            if (
                !$this->validId($issuedId) ||
                isset($uniqueIds[$issuedId])
            ) {
                return 'inconsistentTickets';
            }

            $uniqueIds[$issuedId] = true;
        }

        // Comprobar que el boleto fue emitido en el pedido.
        if (
            ($issuedTicketIds[$position - 1] ?? null)
                !== $ticketId
        ) {
            return 'inconsistentTickets';
        }

        if (!$this->orderContainsType(
            $order,
            $typeId
        )) {
            return 'inconsistentTickets';
        }

        if (
            $strictScanner &&
            !$this->validateScannerTicket(
                $firestore,
                $ticketId,
                $ticket,
                $order,
                $orderCache,
                $scanned
            )
        ) {
            return 'inconsistentTickets';
        }

        $issuedAt = $this->readTimestamp(
            $ticket['issuedAt'] ?? null
        );

        $paidAt = $this->readTimestamp(
            $order['paidAt'] ?? null
        );

        if (
            $issuedAt === null ||
            $paidAt === null ||
            $issuedAt > $now ||
            $paidAt > $issuedAt
        ) {
            return 'inconsistentTickets';
        }

        $status = $ticket['status'] ?? null;

        $usedAtValue = $ticket['usedAt'] ?? null;

        // Un boleto valido no debe tener fecha de uso.
        if ($status === 'valid') {
            return $usedAtValue === null
                ? 'validTickets'
                : 'inconsistentTickets';
        }

        // Un boleto utilizado requiere una fecha valida.
        if ($status === 'used') {
            $usedAt = $this->readTimestamp(
                $usedAtValue
            );

            if (
                $usedAt === null ||
                $usedAt < $issuedAt ||
                $usedAt > $now
            ) {
                return 'inconsistentTickets';
            }

            return 'usedTickets';
        }

        if ($status === 'cancelled') {
            return $usedAtValue === null
                ? 'cancelledTickets'
                : 'inconsistentTickets';
        }

        return 'unknownTickets';
    }

    /**
     * Comprobar que el tipo pertenezca al pedido.
     */

    /**
     * Aplicar los criterios de integridad del escaner.
     */
    private function validateScannerTicket(
        FirestoreClient $firestore,
        string $ticketId,
        array $ticket,
        array $order,
        array &$orderCache,
        int &$scanned
    ): bool {
        $orderId = $ticket['orderId'];
        $position = $ticket['position'];
        $quantity = $order['quantity'];
        $typeId = $ticket['ticketTypeId'];

        $generator = new TicketIdGenerator();

        if (
            $generator->generate(
                $orderId,
                $position
            ) !== $ticketId ||
            $generator->generateForOrder(
                $orderId,
                $quantity
            ) !== $order['issuedTicketIds']
        ) {
            return false;
        }

        try {
            $items = (new ReservationItems())
                ->fromReservation($order);
        } catch (InvalidArgumentException $exception) {
            return false;
        }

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
            return false;
        }

        if (
            array_key_exists('ticketTypeId', $order) &&
            (
                count($items) !== 1 ||
                $order['ticketTypeId'] !== $typeId
            )
        ) {
            return false;
        }

        $qrHash = $ticket['qrTokenHash'] ?? null;

        if (
            !is_string($qrHash) ||
            preg_match('/\A[a-f0-9]{64}\z/', $qrHash) !== 1
        ) {
            return false;
        }

        $reference = $order['paymentReference'] ?? null;

        if (
            !is_string($reference) ||
            preg_match(
                '/\A[A-Za-z0-9._-]{8,128}\z/',
                $reference
            ) !== 1
        ) {
            return false;
        }

        // Consultar la referencia una sola vez por pedido.
        $cacheKey = 'payment:' . $orderId;

        if (!array_key_exists($cacheKey, $orderCache)) {
            $this->registerRead($scanned);

            $snapshot = $firestore
                ->collection('paymentReferences')
                ->document(hash('sha256', $reference))
                ->snapshot();

            $payment = $snapshot->exists()
                ? $snapshot->data()
                : [];

            $orderCache[$cacheKey] =
                ($payment['orderId'] ?? null) === $orderId &&
                ($payment['paymentReference'] ?? null) === $reference;
        }

        return $orderCache[$cacheKey] === true;
    }

    private function orderContainsType(
        array $order,
        string $typeId
    ): bool {
        try {
            $items = (new ReservationItems())
                ->fromReservation($order);

        } catch (InvalidArgumentException $exception) {
            return false;
        }

        foreach ($items as $item) {
            if ($item['ticketTypeId'] === $typeId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Detectar cantidades reconocidas superiores a las compradas.
     */
    private function findExceededCategories(
        array $recognizedQuantities,
        array $orderCache
    ): array {
        $exceeded = [];

        $reservationItems = new ReservationItems();

        foreach (
            $recognizedQuantities
            as $orderId => $quantities
        ) {
            $order = $orderCache[$orderId] ?? null;

            if (!is_array($order)) {
                continue;
            }

            try {
                $items = $reservationItems
                    ->fromReservation($order);

            } catch (InvalidArgumentException $exception) {
                foreach ($quantities as $typeId => $quantity) {
                    $exceeded[$orderId][$typeId] = true;
                }

                continue;
            }

            $expected = [];

            foreach ($items as $item) {
                $expected[$item['ticketTypeId']] =
                    $item['quantity'];
            }

            foreach ($quantities as $typeId => $quantity) {
                if (
                    $quantity >
                    ($expected[$typeId] ?? 0)
                ) {
                    $exceeded[$orderId][$typeId] = true;
                }
            }
        }

        return $exceeded;
    }

    /**
     * Preparar los contadores de acceso.
     */
    private function emptyCounters(): array
    {
        return array_fill_keys(
            $this->counterFields(),
            0
        );
    }

    private function counterFields(): array
    {
        return [
            'totalTickets',
            'validTickets',
            'usedTickets',
            'cancelledTickets',
            'unknownTickets',
            'inconsistentTickets',
            'usedTicketsInPeriod',
        ];
    }

    /**
     * Calcular los indicadores derivados.
     */
    private function completeCounters(
        array $counters
    ): array {
        $eligible =
            $counters['validTickets'] +
            $counters['usedTickets'];

        $counters['eligibleTickets'] = $eligible;

        $counters['accessRate'] = $eligible > 0
            ? round(
                $counters['usedTickets'] /
                    $eligible * 100,
                2
            )
            : null;

        $counters['isConsistent'] =
            $counters['inconsistentTickets'] === 0 &&
            $counters['unknownTickets'] === 0;

        return $counters;
    }

    /**
     * Limitar el volumen de documentos consultados.
     */
    private function documents(
        $query,
        int &$scanned
    ): iterable {
        $remaining =
            self::MAX_DOCUMENTS - $scanned;

        $documents = $query
            ->limit($remaining + 1)
            ->documents();

        foreach ($documents as $document) {
            if (!$document->exists()) {
                continue;
            }

            $this->registerRead($scanned);

            yield $document;
        }
    }

    private function registerRead(
        int &$scanned
    ): void {
        $scanned++;

        if ($scanned > self::MAX_DOCUMENTS) {
            throw new OverflowException(
                'El reporte supera el limite permitido.'
            );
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

    private function readTimestamp(
        mixed $value
    ): ?DateTimeImmutable {
        if ($value instanceof Timestamp) {
            $value = $value->get();
        }

        if (!$value instanceof DateTimeInterface) {
            return null;
        }

        return DateTimeImmutable::createFromInterface(
            $value
        );
    }
}