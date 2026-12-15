<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

final class PublicEventCatalogSummaryService
{
    private const MAX_TICKET_TYPES = 100;

    private const CACHE_TTL = 10;

    public function __construct(
        private readonly PublicContentCacheService $cache
    ) {
    }

    public function enrich(
        FirestoreClient $firestore,
        array $events
    ): array {
        $now = new DateTimeImmutable();

        foreach ($events as &$event) {
            $event = array_merge(
                $event,
                $this->summarize(
                    $firestore,
                    $event,
                    $now
                )
            );
        }

        unset($event);

        return $events;
    }

    private function summarize(
        FirestoreClient $firestore,
        array $event,
        DateTimeImmutable $now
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
                $tickets = $this->readTickets(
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