<?php

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use OverflowException;

class DashboardReportService
{
    private const MAX_DOCUMENTS = 10000;

    /**
     * Consultar los indicadores generales de administracion.
     */
    public function administrativeSummary(
        FirestoreClient $firestore,
        array $filters = []
    ): array {
        return $this->generate(
            $firestore,
            null,
            $filters
        );
    }

    /**
     * Consultar los indicadores propios del vendedor.
     */
    public function sellerSummary(
        FirestoreClient $firestore,
        string $sellerId,
        array $filters = []
    ): array {
        return $this->generate(
            $firestore,
            $sellerId,
            $filters
        );
    }

    /**
     * Generar los indicadores dentro del alcance autorizado.
     */
    private function generate(
        FirestoreClient $firestore,
        ?string $sellerId,
        array $filters
    ): array {
        $now = new DateTimeImmutable();

        $filterService = new ReportFilterService();

        $requestedEvent = $filters['eventId'] ?? null;

        $filterService->authorizeEvent(
            $firestore,
            $requestedEvent,
            $sellerId
        );

        $result = [
            'generatedAt' => $now->format(
                DateTimeInterface::ATOM
            ),
            'scope' => $sellerId === null
                ? 'admin'
                : 'seller',
        ];

        if ($sellerId !== null) {
            $result['sellerId'] = $sellerId;
        }

        $result['events'] = $this->eventIndicators(
            $firestore,
            $now,
            $sellerId,
            $filters,
            $filterService
        );

        $result['sales'] = $this->salesIndicators(
            $firestore,
            $sellerId,
            $filters
        );

        // Las incidencias son exclusivas de administracion.
        if ($sellerId === null) {
            $result['incidents'] = $this->incidentIndicators(
                $firestore,
                $filters,
                $filterService
            );
        }

        // Comprobar nuevamente la autorizacion del evento.
        $filterService->authorizeEvent(
            $firestore,
            $requestedEvent,
            $sellerId
        );

        $result['filters'] = $filterService->publicFilters(
            $filters
        );

        $result['periodPolicy'] = [
            'timezone' => $filters['timezone']
                ?? 'America/Mexico_City',
            'startInclusive' => true,
            'endDateInclusive' => true,
            'eventDateFields' => [
                'date',
                'endAt',
            ],
            'includesOverlappingEvents' => true,
            'orderDateField' => 'createdAt',
            'confirmedPaymentDateField' => 'paidAt',
            'incidentDateField' => 'createdAt',
            'incidentEventAssociation' => 'verified_order',
            'eventPeriodRestrictsSales' => false,
            'historicalStatusSnapshot' => false,
            'atomicSnapshot' => false,
        ];

        $result['paymentVerification'] = [
            'source' => 'internal_records',
            'providerReconciled' => false,
        ];

        return $result;
    }

    /**
     * Calcular los indicadores de eventos.
     */
    private function eventIndicators(
        FirestoreClient $firestore,
        DateTimeImmutable $now,
        ?string $sellerId,
        array $filters,
        ReportFilterService $filterService
    ): array {
        $result = [
            'total' => 0,
            'byStatus' => [
                'draft' => 0,
                'published' => 0,
                'unpublished' => 0,
                'cancelled' => 0,
                'unknown' => 0,
            ],
            'publishedByPeriod' => [
                'upcoming' => 0,
                'ongoing' => 0,
                'past' => 0,
                'unknown' => 0,
            ],
        ];

        $requestedEvent = $filters['eventId'] ?? null;

        if ($requestedEvent !== null) {
            // Consultar directamente el evento seleccionado.
            $events = [
                $firestore
                    ->collection('events')
                    ->document($requestedEvent)
                    ->snapshot(),
            ];
        } else {
            $events = $this->documents(
                $firestore,
                'events',
                $sellerId
            );
        }

        foreach ($events as $document) {
            if (!$document->exists()) {
                continue;
            }

            $event = $document->data();

            if (!is_array($event)) {
                continue;
            }

            $eventId = $document->id();

            // Comprobar nuevamente la propiedad.
            if ($sellerId !== null) {
                if (
                    ($event['sellerId'] ?? null) !== $sellerId ||
                    !$this->validId($eventId)
                ) {
                    continue;
                }
            }

            if (!$filterService->matchesEventId(
                $eventId,
                $filters
            )) {
                continue;
            }

            // Incluir eventos que coincidan con el periodo.
            if (!$filterService->matchesEventPeriod(
                $event,
                $filters
            )) {
                continue;
            }

            $result['total']++;

            $status = $event['status'] ?? null;

            if (!in_array($status, [
                'draft',
                'published',
                'unpublished',
                'cancelled',
            ], true)) {
                $status = 'unknown';
            }

            $result['byStatus'][$status]++;

            // Clasificar temporalmente los eventos publicados.
            if ($status !== 'published') {
                continue;
            }

            $start = $this->readTimestamp(
                $event['date'] ?? null
            );

            $end = $this->readTimestamp(
                $event['endAt'] ?? null
            );

            if (
                $start === null ||
                $end === null ||
                $end <= $start
            ) {
                $result['publishedByPeriod']['unknown']++;

                continue;
            }

            if ($now < $start) {
                $result['publishedByPeriod']['upcoming']++;

            } elseif ($now >= $end) {
                $result['publishedByPeriod']['past']++;

            } else {
                $result['publishedByPeriod']['ongoing']++;
            }
        }

        return $result;
    }

    /**
     * Calcular pedidos y ventas mediante el servicio compartido.
     */
    private function salesIndicators(
        FirestoreClient $firestore,
        ?string $sellerId,
        array $filters
    ): array {
        $salesReports = new SalesReportService();

        // Los pedidos utilizan su fecha de creacion.
        $ordersReport = $salesReports->orders(
            $firestore,
            $sellerId,
            null,
            1,
            1,
            $filters
        );

        // Los pagos confirmados utilizan su fecha de pago.
        $paymentsReport = $salesReports->payments(
            $firestore,
            $sellerId,
            null,
            1,
            1,
            $filters
        );

        $orders = $ordersReport['summary'];

        $payments = $paymentsReport['summary'];

        // Los pedidos pagados sin confirmacion interna
        // pertenecen al conjunto de pedidos creados.
        $inconsistentPaidOrders =
            $orders['byStatus']['paid'] -
            $orders['confirmedOrders'];

        return [
            'totalOrders' => $orders['total'],
            'ordersByStatus' => $orders['byStatus'],
            'confirmedOrders' => $payments['confirmedOrders'],
            'inconsistentPaidOrders' => $inconsistentPaidOrders,
            'confirmedTicketQuantity' =>
                $payments['confirmedTicketQuantity'],
            'currency' => $payments['currency'],
            'subtotal' => $payments['subtotal'],
            'fees' => $payments['fees'],
            'total' => $payments['totalAmount'],

            // Diferenciar pedidos creados de pagos registrados.
            'confirmedCreatedOrders' =>
                $orders['confirmedOrders'],
            'paymentRecords' => $payments['total'],
            'paymentsByStatus' => $payments['byStatus'],
            'inconsistentPayments' =>
                $payments['byStatus']['inconsistent'],
        ];
    }

    /**
     * Calcular indicadores de soporte para administracion.
     */
    private function incidentIndicators(
        FirestoreClient $firestore,
        array $filters,
        ReportFilterService $filterService
    ): array {
        $result = [
            'total' => 0,
            'open' => 0,
            'completed' => 0,
            'byStatus' => [
                'pending' => 0,
                'in_progress' => 0,
                'resolved' => 0,
                'closed' => 0,
                'unknown' => 0,
            ],
            'byCategory' => [
                'purchases' => 0,
                'payments' => 0,
                'tickets' => 0,
                'account' => 0,
                'other' => 0,
                'unknown' => 0,
            ],
        ];

        $requestedEvent = $filters['eventId'] ?? null;

        $orderCache = [];
        $scannedOrders = 0;

        $incidents = iterator_to_array(
            $this->documents(
                $firestore,
                'support_requests'
            ),
            false
        );

        if ($requestedEvent !== null) {
            foreach (array_chunk($incidents, 100) as $batch) {
                $this->preloadIncidentOrders(
                    $firestore,
                    $batch,
                    $filters,
                    $filterService,
                    $orderCache,
                    $scannedOrders
                );
            }
        }

        foreach ($incidents as $document) {
            $data = $document->data();

            if (!is_array($data)) {
                continue;
            }

            // Filtrar por fecha de registro de la incidencia.
            if (!$filterService->matchesTimestamp(
                $data['createdAt'] ?? null,
                $filters
            )) {
                continue;
            }

            // Comprobar la asociacion con el evento solicitado.
            if (
                $requestedEvent !== null &&
                !$this->incidentBelongsToEvent(
                    $firestore,
                    $data,
                    $requestedEvent,
                    $orderCache,
                    $scannedOrders
                )
            ) {
                continue;
            }

            $result['total']++;

            $status = $data['status'] ?? null;

            if (!in_array($status, [
                'pending',
                'in_progress',
                'resolved',
                'closed',
            ], true)) {
                $status = 'unknown';
            }

            $result['byStatus'][$status]++;

            if (in_array($status, [
                'pending',
                'in_progress',
            ], true)) {
                $result['open']++;
            }

            if (in_array($status, [
                'resolved',
                'closed',
            ], true)) {
                $result['completed']++;
            }

            $category = $data['category'] ?? null;

            if (!in_array($category, [
                'purchases',
                'payments',
                'tickets',
                'account',
                'other',
            ], true)) {
                $category = 'unknown';
            }

            $result['byCategory'][$category]++;
        }

        return $result;
    }

    /**
     * Verificar la relacion entre una incidencia y un evento.
     */
    /**
     * Agrupar pedidos asociados a incidencias.
     *
     * Los resultados se conservan exclusivamente
     * durante la generacion del reporte actual.
     */
    private function preloadIncidentOrders(
        FirestoreClient $firestore,
        array $incidents,
        array $filters,
        ReportFilterService $filterService,
        array &$orderCache,
        int &$scannedOrders
    ): void {
        $references = [];
        $collection = null;

        foreach ($incidents as $document) {
            $incident = $document->data();

            if (!is_array($incident)) {
                continue;
            }

            if (!$filterService->matchesTimestamp(
                $incident['createdAt'] ?? null,
                $filters
            )) {
                continue;
            }

            $orderId = $incident['orderId'] ?? null;
            $userId = $incident['userId'] ?? null;

            if (
                !$this->validId($orderId) ||
                !$this->validId($userId)
            ) {
                continue;
            }

            if (
                array_key_exists($orderId, $orderCache) ||
                array_key_exists($orderId, $references)
            ) {
                continue;
            }

            $scannedOrders++;

            if ($scannedOrders > self::MAX_DOCUMENTS) {
                throw new OverflowException(
                    'El reporte supera el limite de consulta.'
                );
            }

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

    private function incidentBelongsToEvent(
        FirestoreClient $firestore,
        array $incident,
        string $eventId,
        array &$orderCache,
        int &$scannedOrders
    ): bool {
        $orderId = $incident['orderId'] ?? null;

        $userId = $incident['userId'] ?? null;

        // Las incidencias generales no pertenecen a un evento.
        if (
            !$this->validId($orderId) ||
            !$this->validId($userId)
        ) {
            return false;
        }

        // Consultar cada pedido una sola vez.
        if (!array_key_exists($orderId, $orderCache)) {
            $scannedOrders++;

            if ($scannedOrders > self::MAX_DOCUMENTS) {
                throw new OverflowException(
                    'El reporte supera el limite de consulta.'
                );
            }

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
            return false;
        }

        return ($order['eventId'] ?? null) === $eventId &&
            ($order['userId'] ?? null) === $userId;
    }

    /**
     * Consultar documentos dentro del alcance autorizado.
     */
    private function documents(
        FirestoreClient $firestore,
        string $collection,
        ?string $sellerId = null
    ): iterable {
        $query = $firestore->collection($collection);

        if ($sellerId !== null) {
            $query = $query->where(
                'sellerId',
                '=',
                $sellerId
            );
        }

        $documents = $query
            ->limit(self::MAX_DOCUMENTS + 1)
            ->documents();

        $count = 0;

        foreach ($documents as $document) {
            if (!$document->exists()) {
                continue;
            }

            $count++;

            if ($count > self::MAX_DOCUMENTS) {
                throw new OverflowException(
                    'El reporte supera el limite de consulta.'
                );
            }

            yield $document;
        }
    }

    /**
     * Validar identificadores de documentos.
     */
    private function validId(mixed $value): bool
    {
        return is_string($value) &&
            preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $value
            ) === 1;
    }

    /**
     * Convertir fechas almacenadas en Firestore.
     */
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