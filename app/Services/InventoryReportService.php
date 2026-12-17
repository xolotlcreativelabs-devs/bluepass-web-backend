<?php

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use InvalidArgumentException;
use OverflowException;

class InventoryReportService
{
    private const MAX_DOCUMENTS = 10000;

    public function __construct(
        private ReservationItems $reservationItems
    ) {
    }

    /**
     * Consultar el inventario dentro del alcance autorizado.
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

        $summary = $this->emptyTotals();

        // BLUEPASS_PARTITIONED_INVENTORY_REPORT

        $summary['commercial'] = [
            'ticketTypes' => 0,
            'generalCapacity' => 0,
            'generalSold' => 0,
            'generalReserved' => 0,
            'generalAvailable' => 0,
            'numberedCapacity' => 0,
            'numberedSold' => 0,
            'numberedReserved' => 0,
            'numberedAvailable' => 0,
        ];

        $summary['totalEvents'] = 0;
        $summary['totalTicketTypes'] = 0;
        $summary['inconsistentTicketTypes'] = 0;
        $summary['invalidReservations'] = 0;
        $summary['isConsistent'] = true;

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

            $scanned++;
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

            // Comprobar nuevamente la propiedad.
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

            // Seleccionar eventos que coincidan con el periodo.
            if (!$filterService->matchesEventPeriod(
                $event,
                $filters
            )) {
                continue;
            }

            $summary['totalEvents']++;

            $eventDocument = $firestore
                ->collection('events')
                ->document($eventId);

            $types = [];

            // Consultar tipos activos e inactivos.
            foreach (
                $this->documents(
                    $eventDocument->collection('ticketTypes'),
                    $scanned
                ) as $ticketSnapshot
            ) {
                $typeId = $ticketSnapshot->id();
                $ticket = $ticketSnapshot->data();

                if (
                    !$this->validId($typeId) ||
                    !is_array($ticket)
                ) {
                    throw new DomainException(
                        'El tipo de boleto contiene datos invalidos.'
                    );
                }

                $types[$typeId] = $this->formatInventory(
                    $eventId,
                    $event,
                    $typeId,
                    $ticket
                );
            }

            $reservationResult = $this->readReservations(
                $eventDocument,
                $eventId,
                $types,
                $now,
                $scanned
            );

            $invalidReservations =
                $reservationResult['invalidReservations'];

            $summary['invalidReservations'] +=
                $invalidReservations;

            if ($invalidReservations > 0) {
                $summary['isConsistent'] = false;
            }

            foreach ($types as $typeId => $inventory) {
                $reservationCounts =
                    $reservationResult['counts'][$typeId] ?? [
                        'activeReserved' => 0,
                        'expiredReserved' => 0,
                    ];

                $inventory['activeReserved'] =
                    $reservationCounts['activeReserved'];

                $inventory['expiredReserved'] =
                    $reservationCounts['expiredReserved'];

                $identified = $this->safeAdd(
                    $inventory['activeReserved'],
                    $inventory['expiredReserved']
                );

                $inventory['identifiedReserved'] = $identified;

                $inventory['reservationDifference'] =
                    $inventory['reserved'] - $identified;

                $inventory['reservationDataComplete'] =
                    $invalidReservations === 0;

                $inventory['isConsistent'] =
                    $inventory['reservationDifference'] === 0 &&
                    $inventory['reservationDataComplete'];

                $inventory['availableAfterExpirationRelease'] =
                    $inventory['isConsistent']
                        ? $this->safeAdd(
                            $inventory['available'],
                            $inventory['expiredReserved']
                        )
                        : null;

                $summary['totalTicketTypes']++;

                if (!$inventory['isConsistent']) {
                    $summary['inconsistentTicketTypes']++;
                    $summary['isConsistent'] = false;
                }

                foreach ($this->totalFields() as $field) {
                    $summary[$field] = $this->safeAdd(
                        $summary[$field],
                        $inventory[$field]
                    );
                }

                if (($inventory['source'] ?? null) === 'seat_map') {

                    $summary['commercial']['ticketTypes']++;

                    foreach (
                        [
                            'generalCapacity',
                            'generalSold',
                            'generalReserved',
                            'generalAvailable',
                            'numberedCapacity',
                            'numberedSold',
                            'numberedReserved',
                            'numberedAvailable',
                        ] as $field
                    ) {
                        $summary['commercial'][$field] =
                            $this->safeAdd(
                                $summary['commercial'][$field],
                                $inventory[$field]
                            );
                    }
                }

                $records[] = $inventory;
            }
        }

        // Verificar nuevamente la propiedad del evento solicitado.
        $filterService->authorizeEvent(
            $firestore,
            $requestedEvent,
            $sellerId
        );

        $summary['identifiedReserved'] = $this->safeAdd(
            $summary['activeReserved'],
            $summary['expiredReserved']
        );

        $summary['reservationDifference'] =
            $summary['reserved'] -
            $summary['identifiedReserved'];

        $summary['availableAfterExpirationRelease'] =
            $summary['isConsistent']
                ? $this->safeAdd(
                    $summary['available'],
                    $summary['expiredReserved']
                )
                : null;

        // Ordenar por evento y tipo de boleto.
        usort(
            $records,
            static function (
                array $first,
                array $second
            ): int {
                $comparison = strcmp(
                    $first['eventId'],
                    $second['eventId']
                );

                if ($comparison !== 0) {
                    return $comparison;
                }

                return strcmp(
                    $first['ticketTypeId'],
                    $second['ticketTypeId']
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
            'type' => 'inventory',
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
                'eventDateFields' => [
                    'date',
                    'endAt',
                ],
                'includesOverlappingEvents' => true,
                'currentInventory' => true,
                'historicalInventorySnapshot' => false,
            ],
            'inventoryPolicy' => [
                'source' => 'ticketTypes',
                'expiredReservationsRemainReserved' => true,
                'includesInactiveTicketTypes' => true,
                'modifiesInventory' => false,
                'atomicSnapshot' => false,
            ],
        ];
    }

    /**
     * Preparar los contadores generales.
     */
    private function emptyTotals(): array
    {
        return array_fill_keys(
            $this->totalFields(),
            0
        );
    }

    private function totalFields(): array
    {
        return [
            'capacity',
            'sold',
            'reserved',
            'available',
            'activeReserved',
            'expiredReserved',
        ];
    }

    /**
     * Validar el inventario registrado.
     */
    private function formatInventory(
        string $eventId,
        array $event,
        string $typeId,
        array $ticket
    ): array {
        $capacity = $ticket['capacity'] ?? null;
        $sold = $ticket['sold'] ?? null;

        $reserved = array_key_exists('reserved', $ticket)
            ? $ticket['reserved']
            : 0;

        if (
            !is_int($capacity) ||
            !is_int($sold) ||
            !is_int($reserved) ||
            $capacity < 0 ||
            $sold < 0 ||
            $reserved < 0 ||
            $sold > $capacity ||
            $reserved > $capacity - $sold
        ) {
            throw new DomainException(
                'Los contadores del inventario son inconsistentes.'
            );
        }

        $available = $capacity - $sold - $reserved;

        $name = $ticket['name'] ?? null;
        $eventName = $event['name'] ?? null;

        $eventStatus = $event['status'] ?? null;
        $ticketStatus = $ticket['status'] ?? null;

        $access = app(
            CommercialInventoryPresenter::class
        )->format($ticket);

        return [
            ...$access,

            'eventId' => $eventId,
            'eventName' => is_string($eventName)
                ? $eventName
                : null,
            'sellerId' => $this->validId(
                $event['sellerId'] ?? null
            ) ? $event['sellerId'] : null,
            'eventStatus' => in_array(
                $eventStatus,
                ['draft', 'published', 'unpublished', 'cancelled'],
                true
            ) ? $eventStatus : 'unknown',
            'ticketTypeId' => $typeId,
            'ticketTypeName' => is_string($name)
                ? $name
                : null,
            'ticketTypeStatus' => in_array(
                $ticketStatus,
                ['active', 'inactive'],
                true
            ) ? $ticketStatus : 'unknown',
            'capacity' => $capacity,
            'sold' => $sold,
            'reserved' => $reserved,
            'available' => $available,
            'isSoldOut' => $available === 0,
        ];
    }

    /**
     * Identificar reservas vigentes y vencidas sin liberar.
     */
    private function readReservations(
        $eventDocument,
        string $eventId,
        array $types,
        DateTimeImmutable $now,
        int &$scanned
    ): array {
        $counts = [];
        $invalidReservations = 0;

        $query = $eventDocument
            ->collection('reservations')
            ->where('status', '=', 'active');

        foreach (
            $this->documents($query, $scanned)
            as $snapshot
        ) {
            $reservation = $snapshot->data();

            if (
                !is_array($reservation) ||
                ($reservation['eventId'] ?? null) !== $eventId ||
                ($reservation['status'] ?? null) !== 'active'
            ) {
                $invalidReservations++;

                continue;
            }

            $expiresAt = $this->readTimestamp(
                $reservation['expiresAt'] ?? null
            );

            if ($expiresAt === null) {
                $invalidReservations++;

                continue;
            }

            try {
                $items = $this->reservationItems
                    ->fromReservation($reservation);

            } catch (InvalidArgumentException $exception) {
                $invalidReservations++;

                continue;
            }

            // Validar toda la reserva antes de contar cantidades.
            $valid = true;

            foreach ($items as $item) {
                $typeId = $item['ticketTypeId'];

                if (!isset($types[$typeId])) {
                    $valid = false;

                    break;
                }
            }

            if (!$valid) {
                $invalidReservations++;

                continue;
            }

            $field = $now >= $expiresAt
                ? 'expiredReserved'
                : 'activeReserved';

            foreach ($items as $item) {
                $typeId = $item['ticketTypeId'];

                if (!isset($counts[$typeId])) {
                    $counts[$typeId] = [
                        'activeReserved' => 0,
                        'expiredReserved' => 0,
                    ];
                }

                $counts[$typeId][$field] = $this->safeAdd(
                    $counts[$typeId][$field],
                    $item['quantity']
                );
            }
        }

        return [
            'counts' => $counts,
            'invalidReservations' => $invalidReservations,
        ];
    }

    /**
     * Limitar el volumen total de lectura.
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

            $scanned++;

            if ($scanned > self::MAX_DOCUMENTS) {
                throw new OverflowException(
                    'El reporte supera el limite permitido.'
                );
            }

            yield $document;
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