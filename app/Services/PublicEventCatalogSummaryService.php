<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\FieldPath;
use Google\Cloud\Firestore\Filter;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

final class PublicEventCatalogSummaryService
{
    private const MAX_TICKET_TYPES = 100;

    private const CACHE_TTL = 10;

    private const GROUP_SIZE = 20;

    public function __construct(
        private readonly PublicContentCacheService $cache
    ) {
    }

    public function enrich(
        FirestoreClient $firestore,
        array $events
    ): array {
        $now = new DateTimeImmutable();

        $groupedTickets = $this->prepareGroupedTickets(
            $firestore,
            $events,
            $now
        );

        foreach ($events as &$event) {
            $event = array_merge(
                $event,
                $this->summarize(
                    $firestore,
                    $event,
                    $now,
                    $groupedTickets
                )
            );
        }

        unset($event);

        return $events;
    }

    private function summarize(
        FirestoreClient $firestore,
        array $event,
        DateTimeImmutable $now,
        array $groupedTickets = []
    ): array {
        $eventId = $event['id'] ?? null;

        if (
            !is_string($eventId) ||
            !preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $eventId
            )
        ) {
            return $this->unknown();
        }

        $eventStart = $this->readDate(
            $event['date'] ?? null
        );

        if ($eventStart === null) {
            return $this->unknown();
        }

        if ($now >= $eventStart) {
            return $this->result(null, 0);
        }

        try {
            $identifier = $this->cacheIdentifier(
                $eventId,
                $eventStart
            );

            $cached = $this->cache->get(
                'events',
                $identifier
            );

            $cacheHit = is_array($cached) &&
                isset($cached['tickets']) &&
                is_array($cached['tickets']) &&
                array_is_list($cached['tickets']) &&
                count($cached['tickets']) <=
                    self::MAX_TICKET_TYPES;

            if ($cacheHit) {
                $tickets = $cached['tickets'];
            } else {
                $tickets = array_key_exists(
                    $eventId,
                    $groupedTickets
                )
                    ? $groupedTickets[$eventId]
                    : $this->readTickets(
                        $firestore,
                        $eventId
                    );
            }

            $minimumPrice = null;
            $availableQuantity = 0;

            foreach ($tickets as $ticket) {
                if (
                    !is_array($ticket) ||
                    ($ticket['status'] ?? null) !== 'active'
                ) {
                    return $this->unknown();
                }

                $price = $ticket['price'] ?? null;
                $currency = $ticket['currency'] ?? 'MXN';

                $capacity = $ticket['capacity'] ?? null;
                $sold = $ticket['sold'] ?? null;
                $reserved = $ticket['reserved'] ?? 0;

                $saleStart = $this->readDate(
                    $ticket['saleStartAt'] ?? null
                );

                $saleEnd = $this->readDate(
                    $ticket['saleEndAt'] ?? null
                );

                if (
                    !is_int($price) ||
                    $price < 0 ||
                    $price > 10000000 ||
                    $currency !== 'MXN' ||
                    !is_int($capacity) ||
                    !is_int($sold) ||
                    !is_int($reserved) ||
                    $capacity < 1 ||
                    $capacity > 1000000 ||
                    $sold < 0 ||
                    $reserved < 0 ||
                    $sold > $capacity ||
                    $reserved > ($capacity - $sold) ||
                    $saleStart === null ||
                    $saleEnd === null ||
                    $saleStart >= $saleEnd
                ) {
                    $this->cache->forget(
                        'events',
                        $identifier
                    );

                    return $this->unknown();
                }

                // Recalcular la vigencia en cada solicitud,
                // incluso si los documentos vienen de caché.
                if (
                    $now < $saleStart ||
                    $now >= $saleEnd
                ) {
                    continue;
                }

                // Las reservas todavía no liberadas
                // continúan comprometiendo inventario.
                $available =
                    $capacity - $sold - $reserved;

                if ($available === 0) {
                    continue;
                }

                $availableQuantity += $available;

                $minimumPrice = $minimumPrice === null
                    ? $price
                    : min($minimumPrice, $price);
            }

            // Almacenar únicamente consultas completas
            // y previamente verificadas.
            if (!$cacheHit) {
                $this->cache->put(
                    'events',
                    $identifier,
                    [
                        'tickets' => $tickets,
                    ],
                    self::CACHE_TTL
                );
            }

            return $this->result(
                $minimumPrice,
                $availableQuantity
            );

        } catch (Throwable $exception) {
            Log::warning(
                'No fue posible enriquecer el evento publico.',
                [
                    'eventId' => $eventId,
                    'exception' => get_class($exception),
                ]
            );

            return $this->unknown();
        }
    }

    private function cacheIdentifier(
        string $eventId,
        DateTimeImmutable $eventStart
    ): string {
        return 'catalog-ticket-summary-v1:' .
            hash('sha256', serialize([
                $eventId,
                $eventStart->format(
                    DateTimeInterface::ATOM
                ),
            ]));
    }

    /**
     * Agrupar exclusivamente eventos vigentes sin cache.
     */
    private function prepareGroupedTickets(
        FirestoreClient $firestore,
        array $events,
        DateTimeImmutable $now
    ): array {
        $pending = [];

        foreach ($events as $event) {
            $eventId = $event['id'] ?? null;

            if (
                !is_string($eventId) ||
                !preg_match(
                    '/\A[A-Za-z0-9_-]{1,128}\z/',
                    $eventId
                )
            ) {
                continue;
            }

            $eventStart = $this->readDate(
                $event['date'] ?? null
            );

            if (
                $eventStart === null ||
                $now >= $eventStart
            ) {
                continue;
            }

            $identifier = $this->cacheIdentifier(
                $eventId,
                $eventStart
            );

            $cached = $this->cache->get(
                'events',
                $identifier
            );

            if (
                is_array($cached) &&
                isset($cached['tickets']) &&
                is_array($cached['tickets']) &&
                array_is_list($cached['tickets']) &&
                count($cached['tickets']) <=
                    self::MAX_TICKET_TYPES
            ) {
                continue;
            }

            $pending[$eventId] = $eventId;
        }

        $result = [];

        foreach (
            array_chunk(
                array_values($pending),
                self::GROUP_SIZE
            ) as $eventIds
        ) {
            // Una sola consulta individual no necesita agruparse.
            if (count($eventIds) < 2) {
                continue;
            }

            try {
                $group = $this->readGroupedTickets(
                    $firestore,
                    $eventIds
                );

                foreach ($group as $eventId => $tickets) {
                    $result[$eventId] = $tickets;
                }

            } catch (Throwable $exception) {
                Log::warning(
                    'Lectura agrupada no disponible; se utilizaran consultas individuales.',
                    [
                        'eventCount' => count($eventIds),
                        'exception' => get_class($exception),
                    ]
                );
            }
        }

        return $result;
    }

    /**
     * Consultar tipos de boletos de varios eventos.
     *
     * No requiere modificar documentos ni crear indices
     * adicionales en el entorno verificado.
     */
    private function readGroupedTickets(
        FirestoreClient $firestore,
        array $eventIds
    ): array {
        $ranges = [];
        $result = [];

        foreach ($eventIds as $eventId) {
            $result[$eventId] = [];

            $ranges[] = Filter::and([
                Filter::field(
                    FieldPath::documentId(),
                    '>',
                    $firestore->document(
                        "events/{$eventId}"
                    )
                ),
                Filter::field(
                    FieldPath::documentId(),
                    '<',
                    $firestore->document(
                        "events/{$eventId}/ticketTypes0/boundary"
                    )
                ),
            ]);
        }

        $limit = count($eventIds) *
            (self::MAX_TICKET_TYPES + 1) + 1;

        $documents = $firestore
            ->collectionGroup('ticketTypes')
            ->where(Filter::or($ranges))
            ->select([
                'status',
                'price',
                'currency',
                'capacity',
                'sold',
                'reserved',
                'saleStartAt',
                'saleEndAt',
            ])
            ->limit($limit)
            ->documents();

        $total = 0;
        $seen = [];

        foreach ($documents as $document) {
            if (!$document->exists()) {
                continue;
            }

            if (++$total >= $limit) {
                throw new RuntimeException(
                    'Lectura agrupada posiblemente incompleta.'
                );
            }

            $path = $document->reference()->path();

            $parts = explode('/', $path);

            if (
                count($parts) !== 4 ||
                $parts[0] !== 'events' ||
                $parts[2] !== 'ticketTypes' ||
                !array_key_exists($parts[1], $result)
            ) {
                throw new RuntimeException(
                    'Documento fuera del alcance solicitado.'
                );
            }

            if (isset($seen[$path])) {
                throw new RuntimeException(
                    'Documento duplicado en lectura agrupada.'
                );
            }

            $seen[$path] = true;

            $ticket = $document->data();

            if (!is_array($ticket)) {
                throw new RuntimeException(
                    'Documento de boleto invalido.'
                );
            }

            // Filtrar localmente para evitar requerir
            // un indice adicional de grupo de colecciones.
            if (($ticket['status'] ?? null) !== 'active') {
                continue;
            }

            $eventId = $parts[1];

            if (
                count($result[$eventId]) >=
                self::MAX_TICKET_TYPES
            ) {
                throw new RuntimeException(
                    'Limite de tipos de boletos excedido.'
                );
            }

            $result[$eventId][] = [
                'status' => 'active',
                'price' => $ticket['price'] ?? null,
                'currency' => $ticket['currency'] ?? 'MXN',
                'capacity' => $ticket['capacity'] ?? null,
                'sold' => $ticket['sold'] ?? null,
                'reserved' => $ticket['reserved'] ?? 0,

                'saleStartAt' => $this->readDate(
                    $ticket['saleStartAt'] ?? null
                )?->format(DateTimeInterface::ATOM),

                'saleEndAt' => $this->readDate(
                    $ticket['saleEndAt'] ?? null
                )?->format(DateTimeInterface::ATOM),
            ];
        }

        return $result;
    }

    private function readTickets(
        FirestoreClient $firestore,
        string $eventId
    ): array {
        $documents = $firestore
            ->collection('events')
            ->document($eventId)
            ->collection('ticketTypes')
            ->where('status', '=', 'active')
            ->select([
                'status',
                'price',
                'currency',
                'capacity',
                'sold',
                'reserved',
                'saleStartAt',
                'saleEndAt',
            ])
            ->limit(self::MAX_TICKET_TYPES + 1)
            ->documents();

        $tickets = [];

        foreach ($documents as $document) {
            if (!$document->exists()) {
                continue;
            }

            if (count($tickets) >= self::MAX_TICKET_TYPES) {
                throw new RuntimeException(
                    'El evento supera el limite de tipos de boletos.'
                );
            }

            $ticket = $document->data();

            if (
                !is_array($ticket) ||
                ($ticket['status'] ?? null) !== 'active'
            ) {
                throw new RuntimeException(
                    'El tipo de boleto contiene datos invalidos.'
                );
            }

            // Guardar únicamente campos necesarios.
            // Convertir los Timestamp a valores serializables.
            $tickets[] = [
                'status' => 'active',
                'price' => $ticket['price'] ?? null,
                'currency' => $ticket['currency'] ?? 'MXN',
                'capacity' => $ticket['capacity'] ?? null,
                'sold' => $ticket['sold'] ?? null,
                'reserved' => $ticket['reserved'] ?? 0,

                'saleStartAt' => $this->readDate(
                    $ticket['saleStartAt'] ?? null
                )?->format(DateTimeInterface::ATOM),

                'saleEndAt' => $this->readDate(
                    $ticket['saleEndAt'] ?? null
                )?->format(DateTimeInterface::ATOM),
            ];
        }

        return $tickets;
    }

    private function result(
        ?int $price,
        int $available
    ): array {
        return [
            'minimumPrice' => $price,
            'currency' => 'MXN',
            'availabilitySummary' => [
                'hasAvailableTickets' => $available > 0,
                'availableQuantity' => $available,
            ],
        ];
    }

    private function unknown(): array
    {
        return [
            'minimumPrice' => null,
            'currency' => 'MXN',
            'availabilitySummary' => [
                'hasAvailableTickets' => null,
                'availableQuantity' => null,
            ],
        ];
    }

    private function readDate(
        mixed $value
    ): ?DateTimeImmutable {
        if ($value instanceof Timestamp) {
            $value = $value->get();
        }

        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface(
                $value
            );
        }

        if (is_string($value)) {
            $date = DateTimeImmutable::createFromFormat(
                DateTimeInterface::ATOM,
                $value
            );

            return $date === false ? null : $date;
        }

        return null;
    }
}