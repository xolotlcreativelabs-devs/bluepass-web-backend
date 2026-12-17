<?php

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use OverflowException;

class SalesReportService
{
    private const MAX_DOCUMENTS = 10000;

    /**
     * Preparar el resumen comercial de un pedido autorizado.
     * El servicio que llama debe comprobar previamente su acceso.
     */
    public function describeOrder(
        FirestoreClient $firestore,
        string $orderId,
        array $order,
        ?Transaction $transaction = null
    ): array {
        $now = new DateTimeImmutable();

        $orderStatus = $this->orderStatus(
            $order,
            $now
        );

        $paymentStatus = $this->paymentStatus(
            $firestore,
            $orderId,
            $order,
            $orderStatus,
            $now,
            $transaction
        );

        $manualReports = new PresentialPaymentReportService();
        $paymentDetails = null;

        if (
            $paymentStatus === 'confirmed' &&
            $manualReports->requiresPaymentRecord($order)
        ) {
            $paymentDetails = $manualReports->details(
                $firestore,
                $orderId,
                $order,
                $transaction
            );

            if ($paymentDetails === null) {
                $paymentStatus = 'inconsistent';
            }
        }

        $record = $this->formatRecord(
            $orderId,
            $order,
            $orderStatus,
            $paymentStatus
        );

        if ($paymentDetails !== null) {
            $record['paymentDetails'] = $paymentDetails;
        }

        return $record;
    }

    /**
     * Consultar los pedidos dentro del alcance autorizado.
     */
    public function orders(
        FirestoreClient $firestore,
        ?string $sellerId,
        ?string $status,
        int $page,
        int $limit,
        array $filters = []
    ): array {
        return $this->generate(
            $firestore,
            $sellerId,
            'orders',
            $status,
            $page,
            $limit,
            $filters
        );
    }

    /**
     * Consultar los pagos registrados internamente.
     */
    public function payments(
        FirestoreClient $firestore,
        ?string $sellerId,
        ?string $status,
        int $page,
        int $limit,
        array $filters = []
    ): array {
        return $this->generate(
            $firestore,
            $sellerId,
            'payments',
            $status,
            $page,
            $limit,
            $filters
        );
    }

    /**
     * Generar el reporte solicitado.
     */
    private function generate(
        FirestoreClient $firestore,
        ?string $sellerId,
        string $type,
        ?string $status,
        int $page,
        int $limit,
        array $filters
    ): array {
        $now = new DateTimeImmutable();

        $filterService = new ReportFilterService();

        $filters['status'] = $status;

        $requestedEvent = $filters['eventId'] ?? null;

        // Comprobar la autorizacion del evento solicitado.
        $filterService->authorizeEvent(
            $firestore,
            $requestedEvent,
            $sellerId
        );

        $states = $type === 'orders'
            ? [
                'pending',
                'paid',
                'cancelled',
                'expired',
                'unknown',
            ]
            : [
                'confirmed',
                'pending',
                'cancelled',
                'expired',
                'inconsistent',
                'unknown',
            ];

        $summary = [
            'total' => 0,
            'byStatus' => array_fill_keys($states, 0),
            'confirmedOrders' => 0,
            'confirmedTicketQuantity' => 0,
            'confirmedGeneralQuantity' => 0,
            'confirmedNumberedQuantity' => 0,
            'confirmedLegacyQuantity' => 0,
            'inconsistentAccessQuantity' => 0,
            'currency' => 'MXN',
            'subtotal' => 0,
            'fees' => 0,
            'totalAmount' => 0,
        ];

        $records = [];
        $eventCache = [];

        $manualPaymentReports = new PresentialPaymentReportService();

        $query = $firestore->collection('orders');

        // Reducir la consulta mediante el evento solicitado.
        if ($requestedEvent !== null) {
            $query = $query->where(
                'eventId',
                '=',
                $requestedEvent
            );
        } elseif ($sellerId !== null) {
            $query = $query->where(
                'sellerId',
                '=',
                $sellerId
            );
        }

        $documents = $query
            ->limit(self::MAX_DOCUMENTS + 1)
            ->documents();

        $scanned = 0;

        foreach (
            $this->orderBatches($documents, $scanned)
            as $batch
        ) {
            $this->preloadReportEvents(
                $firestore,
                $batch,
                $sellerId,
                $filters,
                $filterService,
                $eventCache
            );

            $paymentSnapshots = $this->preloadReportPayments(
                $firestore,
                $batch,
                $sellerId,
                $type,
                $filters,
                $filterService,
                $eventCache,
                $now
            );

            foreach ($batch as $document) {

                $order = $document->data();

                if (!is_array($order)) {
                    continue;
                }

                // Comprobar nuevamente el evento solicitado.
                if (!$filterService->matchesEventId(
                    $order['eventId'] ?? null,
                    $filters
                )) {
                    continue;
                }

                // Mantener la restriccion por vendedor.
                if (
                    $sellerId !== null &&
                    !$this->belongsToSeller(
                        $firestore,
                        $order,
                        $sellerId,
                        $eventCache
                    )
                ) {
                    continue;
                }

                // Los pedidos se filtran por su fecha de creacion.
                if (
                    $type === 'orders' &&
                    !$filterService->matchesTimestamp(
                        $order['createdAt'] ?? null,
                        $filters
                    )
                ) {
                    continue;
                }

                $orderStatus = $this->orderStatus(
                    $order,
                    $now
                );

                $paymentStatus = $this->paymentStatus(
                    $firestore,
                    $document->id(),
                    $order,
                    $orderStatus,
                    $now,
                    null,
                    $paymentSnapshots
                );

                // Comprobar los nuevos registros de cobro manual.
                $paymentDetails = null;

                if (
                    $paymentStatus === 'confirmed' &&
                    $manualPaymentReports->requiresPaymentRecord($order)
                ) {
                    $paymentDetails = $manualPaymentReports->details(
                        $firestore,
                        $document->id(),
                        $order
                    );

                    if ($paymentDetails === null) {
                        $paymentStatus = 'inconsistent';
                    }
                }

                // Los pagos utilizan la fecha correspondiente
                // segun la evidencia registrada.
                if (
                    $type === 'payments' &&
                    !$this->matchesPaymentPeriod(
                        $order,
                        $paymentStatus,
                        $filters,
                        $filterService,
                        $now
                    )
                ) {
                    continue;
                }

                $currentStatus = $type === 'orders'
                    ? $orderStatus
                    : $paymentStatus;

                // El resumen incluye todo el evento y periodo
                // autorizados, independientemente de la paginacion.
                $summary['total']++;

                $summary['byStatus'][$currentStatus]++;

                if ($paymentStatus === 'confirmed') {
                    $summary['confirmedOrders']++;

                    $summary['confirmedTicketQuantity'] =
                        $this->safeAdd(
                            $summary['confirmedTicketQuantity'],
                            $order['quantity']
                        );

                    if (($order['source'] ?? null) === 'seat_map') {
                        try {
                            $access = app(
                                CommercialAccessPresenter::class
                            )->order($order);

                            $summary['confirmedGeneralQuantity'] =
                                $this->safeAdd(
                                    $summary['confirmedGeneralQuantity'],
                                    $access['generalQuantity']
                                );

                            $summary['confirmedNumberedQuantity'] =
                                $this->safeAdd(
                                    $summary['confirmedNumberedQuantity'],
                                    $access['numberedQuantity']
                                );

                        } catch (\DomainException $exception) {
                            $summary['inconsistentAccessQuantity'] =
                                $this->safeAdd(
                                    $summary['inconsistentAccessQuantity'],
                                    $order['quantity']
                                );
                        }
                    } else {
                        $summary['confirmedLegacyQuantity'] =
                            $this->safeAdd(
                                $summary['confirmedLegacyQuantity'],
                                $order['quantity']
                            );
                    }

                    foreach (['subtotal', 'fees'] as $field) {
                        $summary[$field] = $this->safeAdd(
                            $summary[$field],
                            $order[$field]
                        );
                    }

                    $summary['totalAmount'] = $this->safeAdd(
                        $summary['totalAmount'],
                        $order['total']
                    );
                }

                // El filtro de estado afecta solamente la lista.
                if (
                    $status !== null &&
                    $currentStatus !== $status
                ) {
                    continue;
                }

                $record = $this->formatRecord(
                    $document->id(),
                    $order,
                    $orderStatus,
                    $paymentStatus
                );

                if ($paymentDetails !== null) {
                    $record['paymentDetails'] = $paymentDetails;
                }

                $records[] = $record;
            }
        }

        // Volver a comprobar la autorizacion del evento.
        $filterService->authorizeEvent(
            $firestore,
            $requestedEvent,
            $sellerId
        );

        // Ordenar de forma determinista antes de paginar.
        usort(
            $records,
            static function (
                array $first,
                array $second
            ): int {
                return strcmp(
                    $first['orderId'],
                    $second['orderId']
                );
            }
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
            'type' => $type,
            'summary' => $summary,
            'records' => $items,
            'count' => count($items),
            'filters' => $filterService->publicFilters(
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
            'periodPolicy' => [
                'timezone' => $filters['timezone']
                    ?? 'America/Mexico_City',
                'startInclusive' => true,
                'endDateInclusive' => true,
                'orderDateField' => 'createdAt',
                'confirmedPaymentDateField' => 'paidAt',
                'unpaidOrderDateField' => 'createdAt',
                'inconsistentPaymentDateField' => 'paidAt',
                'statusAffectsSummary' => false,
                'historicalStatusSnapshot' => false,
            ],
            'paymentVerification' => [
                'source' => 'internal_records',
                'providerReconciled' => false,
            ],
        ];
    }

    /**
     * Comprobar la fecha correspondiente al reporte de pagos.
     */
    private function matchesPaymentPeriod(
        array $order,
        string $paymentStatus,
        array $filters,
        ReportFilterService $filterService,
        DateTimeImmutable $now
    ): bool {
        if (!$filterService->hasPeriod($filters)) {
            return true;
        }

        // Los pagos confirmados se clasifican por paidAt.
        if ($paymentStatus === 'confirmed') {
            return $filterService->matchesTimestamp(
                $order['paidAt'] ?? null,
                $filters
            );
        }

        // Los pagos inconsistentes requieren una fecha
        // interpretable para incluirse en un periodo.
        if ($paymentStatus === 'inconsistent') {
            $paidAt = $this->readTimestamp(
                $order['paidAt'] ?? null
            );

            if ($paidAt === null || $paidAt > $now) {
                return false;
            }

            return $filterService->matchesTimestamp(
                $paidAt,
                $filters
            );
        }

        // Los pedidos sin pago utilizan su fecha de creacion.
        return $filterService->matchesTimestamp(
            $order['createdAt'] ?? null,
            $filters
        );
    }

    /**
     * Comprobar la propiedad del pedido y su evento.
     */
    /**
     * Procesar documentos en lotes limitados.
     */
    private function orderBatches(
        iterable $documents,
        int &$scanned
    ): iterable {
        $batch = [];

        foreach ($documents as $document) {
            if (!$document->exists()) {
                continue;
            }

            $scanned++;

            if ($scanned > self::MAX_DOCUMENTS) {
                throw new OverflowException(
                    'El reporte supera el limite permitido.'
                );
            }

            $batch[] = $document;

            if (count($batch) === 100) {
                yield $batch;

                $batch = [];
            }
        }

        if ($batch !== []) {
            yield $batch;
        }
    }

    /**
     * Consultar eventos asociados dentro del alcance
     * del vendedor autenticado.
     */
    private function preloadReportEvents(
        FirestoreClient $firestore,
        array $batch,
        ?string $sellerId,
        array $filters,
        ReportFilterService $filterService,
        array &$eventCache
    ): void {
        if ($sellerId === null) {
            return;
        }

        $references = [];
        $collection = null;

        foreach ($batch as $document) {
            $order = $document->data();

            if (!is_array($order)) {
                continue;
            }

            if (
                ($order['sellerId'] ?? null) !== $sellerId
            ) {
                continue;
            }

            $eventId = $order['eventId'] ?? null;

            if (!$this->validId($eventId)) {
                continue;
            }

            if (!$filterService->matchesEventId(
                $eventId,
                $filters
            )) {
                continue;
            }

            if (
                array_key_exists($eventId, $eventCache) ||
                array_key_exists($eventId, $references)
            ) {
                continue;
            }

            $collection ??= $firestore->collection('events');

            $references[$eventId] = $collection
                ->document($eventId);
        }

        if ($references === []) {
            return;
        }

        $snapshots = (new FirestoreBatchReadService())
            ->query($firestore, $references);

        foreach ($snapshots as $eventId => $snapshot) {
            $event = $snapshot->exists()
                ? $snapshot->data()
                : null;

            $eventCache[$eventId] =
                is_array($event) &&
                ($event['sellerId'] ?? null) === $sellerId;
        }
    }

    /**
     * Consultar exclusivamente referencias de pago
     * de pedidos previamente autorizados.
     */
    private function preloadReportPayments(
        FirestoreClient $firestore,
        array $batch,
        ?string $sellerId,
        string $type,
        array $filters,
        ReportFilterService $filterService,
        array &$eventCache,
        DateTimeImmutable $now
    ): array {
        $references = [];
        $collection = null;

        foreach ($batch as $document) {
            $order = $document->data();

            if (!is_array($order)) {
                continue;
            }

            if (!$filterService->matchesEventId(
                $order['eventId'] ?? null,
                $filters
            )) {
                continue;
            }

            if (
                $sellerId !== null &&
                !$this->belongsToSeller(
                    $firestore,
                    $order,
                    $sellerId,
                    $eventCache
                )
            ) {
                continue;
            }

            if (
                $type === 'orders' &&
                !$filterService->matchesTimestamp(
                    $order['createdAt'] ?? null,
                    $filters
                )
            ) {
                continue;
            }

            if (!$this->validPaidOrder($order, $now)) {
                continue;
            }

            $referenceId = hash(
                'sha256',
                $order['paymentReference']
            );

            if (array_key_exists(
                $referenceId,
                $references
            )) {
                continue;
            }

            $collection ??= $firestore
                ->collection('paymentReferences');

            $references[$referenceId] = $collection
                ->document($referenceId);
        }

        if ($references === []) {
            return [];
        }

        return (new FirestoreBatchReadService())
            ->query($firestore, $references);
    }

    private function belongsToSeller(
        FirestoreClient $firestore,
        array $order,
        string $sellerId,
        array &$eventCache
    ): bool {
        if (($order['sellerId'] ?? null) !== $sellerId) {
            return false;
        }

        $eventId = $order['eventId'] ?? null;

        if (!$this->validId($eventId)) {
            return false;
        }

        if (!array_key_exists($eventId, $eventCache)) {
            $event = $firestore
                ->collection('events')
                ->document($eventId)
                ->snapshot();

            $eventData = $event->exists()
                ? $event->data()
                : null;

            $eventCache[$eventId] =
                is_array($eventData) &&
                ($eventData['sellerId'] ?? null)
                    === $sellerId;
        }

        return $eventCache[$eventId];
    }

    /**
     * Obtener el estado efectivo del pedido.
     */
    private function orderStatus(
        array $order,
        DateTimeImmutable $now
    ): string {
        $status = $order['status'] ?? null;

        if (!in_array($status, [
            'pending',
            'paid',
            'cancelled',
            'expired',
        ], true)) {
            return 'unknown';
        }

        $expiresAt = $this->readTimestamp(
            $order['expiresAt'] ?? null
        );

        if (
            $status === 'pending' &&
            $expiresAt !== null &&
            $now >= $expiresAt
        ) {
            return 'expired';
        }

        return $status;
    }

    /**
     * Clasificar la evidencia interna de pago.
     */
    private function paymentStatus(
        FirestoreClient $firestore,
        string $orderId,
        array $order,
        string $orderStatus,
        DateTimeImmutable $now,
        ?Transaction $transaction = null,
        ?array $paymentSnapshots = null
    ): string {
        $reference = $order['paymentReference'] ?? null;

        $paidAt = $order['paidAt'] ?? null;

        if ($orderStatus !== 'paid') {
            // Detectar datos de pago en pedidos no pagados.
            if ($reference !== null || $paidAt !== null) {
                return 'inconsistent';
            }

            return $orderStatus;
        }

        if (!$this->validPaidOrder($order, $now)) {
            return 'inconsistent';
        }

        $referenceId = hash('sha256', $reference);

        if ($paymentSnapshots !== null && $transaction === null) {
            if (!array_key_exists(
                $referenceId,
                $paymentSnapshots
            )) {
                throw new \RuntimeException(
                    'No se encontro la referencia consultada.'
                );
            }

            $payment = $paymentSnapshots[$referenceId];

        } else {
            $document = $firestore
                ->collection('paymentReferences')
                ->document($referenceId);

            $payment = $transaction !== null
                ? $transaction->snapshot($document)
                : $document->snapshot();
        }

        if (!$payment->exists()) {
            return 'inconsistent';
        }

        $data = $payment->data();

        if (
            !is_array($data) ||
            ($data['orderId'] ?? null) !== $orderId ||
            ($data['paymentReference'] ?? null) !== $reference
        ) {
            return 'inconsistent';
        }

        return 'confirmed';
    }

    /**
     * Validar los importes y datos de un pedido pagado.
     */
    private function validPaidOrder(
        array $order,
        DateTimeImmutable $now
    ): bool {
        if (
            ($order['status'] ?? null) !== 'paid' ||
            ($order['currency'] ?? null) !== 'MXN'
        ) {
            return false;
        }

        $paidAt = $this->readTimestamp(
            $order['paidAt'] ?? null
        );

        if ($paidAt === null || $paidAt > $now) {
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

        $quantity = $order['quantity'] ?? null;

        if (!is_int($quantity) || $quantity < 1) {
            return false;
        }

        foreach (['subtotal', 'fees', 'total'] as $field) {
            $value = $order[$field] ?? null;

            if (!is_int($value) || $value < 0) {
                return false;
            }
        }

        if (
            $order['subtotal'] >
                PHP_INT_MAX - $order['fees']
        ) {
            return false;
        }

        return $order['subtotal'] + $order['fees']
            === $order['total'];
    }

    /**
     * Preparar los datos permitidos en los reportes.
     */
    private function formatRecord(
        string $orderId,
        array $order,
        string $orderStatus,
        string $paymentStatus
    ): array {
        $currency = $order['currency'] ?? null;

        $channel = $order['channel'] ?? null;

        // BLUEPASS_COMMERCIAL_REPORT_ACCESS

        $access = [];

        try {
            $access = app(
                CommercialAccessPresenter::class
            )->order($order);
        } catch (\DomainException $exception) {
            $access = [
                'source' => 'seat_map',
                'mapRevision' => null,
                'generalQuantity' => null,
                'numberedQuantity' => null,
                'accessDataInconsistent' => true,
            ];
        }

        return [
            ...$access,
            'orderId' => $orderId,
            'eventId' => $this->validId(
                $order['eventId'] ?? null
            ) ? $order['eventId'] : null,
            'sellerId' => $this->validId(
                $order['sellerId'] ?? null
            ) ? $order['sellerId'] : null,
            'channel' => in_array(
                $channel,
                ['online', 'web', 'app', 'presencial'],
                true
            ) ? $channel : null,
            'orderStatus' => $orderStatus,
            'paymentStatus' => $paymentStatus,
            'quantity' => $this->readNonNegativeInt(
                $order['quantity'] ?? null
            ),
            'currency' => $currency === 'MXN'
                ? 'MXN'
                : null,
            'subtotal' => $this->readNonNegativeInt(
                $order['subtotal'] ?? null
            ),
            'fees' => $this->readNonNegativeInt(
                $order['fees'] ?? null
            ),
            'total' => $this->readNonNegativeInt(
                $order['total'] ?? null
            ),
            'createdAt' => $this->formatTimestamp(
                $order['createdAt'] ?? null
            ),
            'paidAt' => $this->formatTimestamp(
                $order['paidAt'] ?? null
            ),
            'expiresAt' => $this->formatTimestamp(
                $order['expiresAt'] ?? null
            ),
        ];
    }

    /**
     * Validar identificadores.
     */
    private function validId(mixed $value): bool
    {
        return is_string($value) &&
            preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $value
            ) === 1;
    }

    private function readNonNegativeInt(
        mixed $value
    ): ?int {
        return is_int($value) && $value >= 0
            ? $value
            : null;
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

    private function formatTimestamp(
        mixed $value
    ): ?string {
        return $this->readTimestamp($value)
            ?->format(DateTimeInterface::ATOM);
    }

    /**
     * Sumar cantidades sin desbordamientos.
     */
    private function safeAdd(
        int $current,
        int $value
    ): int {
        if (
            $value < 0 ||
            $current > PHP_INT_MAX - $value
        ) {
            throw new OverflowException(
                'El total supera el limite permitido.'
            );
        }

        return $current + $value;
    }
}