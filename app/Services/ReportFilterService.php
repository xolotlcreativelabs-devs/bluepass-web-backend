<?php

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use Illuminate\Http\Request;
use InvalidArgumentException;
use OutOfBoundsException;

class ReportFilterService
{
    private const REPORT_TIMEZONE = 'America/Mexico_City';

    /**
     * Validar los filtros permitidos en cada reporte.
     */
    public function validate(
        Request $request,
        array $allowedStatuses = [],
        bool $supportsPagination = true,
        int $maximumPage = 10000
    ): array {
        $params = $request->query();

        $allowed = [
            'eventId',
            'from',
            'to',
        ];

        if ($supportsPagination) {
            $allowed[] = 'page';
            $allowed[] = 'limit';
        }

        if ($allowedStatuses !== []) {
            $allowed[] = 'status';
        }

        if (
            array_diff(
                array_keys($params),
                $allowed
            ) !== []
        ) {
            throw new InvalidArgumentException(
                'Existen parametros de consulta no permitidos.'
            );
        }

        if (!$this->hasEmptyBody($request)) {
            throw new InvalidArgumentException(
                'La solicitud no debe contener datos adicionales.'
            );
        }

        $eventId = null;

        if (array_key_exists('eventId', $params)) {
            $eventId = $params['eventId'];

            if (!$this->validId($eventId)) {
                throw new InvalidArgumentException(
                    'El identificador del evento no es valido.'
                );
            }
        }

        $timezone = new DateTimeZone(
            self::REPORT_TIMEZONE
        );

        $utc = new DateTimeZone('UTC');

        $from = null;
        $to = null;

        if (array_key_exists('from', $params)) {
            $from = $this->parseDate(
                $params['from'],
                $timezone
            );
        }

        if (array_key_exists('to', $params)) {
            $to = $this->parseDate(
                $params['to'],
                $timezone
            );
        }

        if (
            $from !== null &&
            $to !== null &&
            $from > $to
        ) {
            throw new InvalidArgumentException(
                'La fecha inicial no puede superar la fecha final.'
            );
        }

        // El limite superior es exclusivo.
        // Esto incluye todo el ultimo dia solicitado.
        $fromAt = $from?->setTimezone($utc);

        $toExclusive = $to
            ?->modify('+1 day')
            ->setTimezone($utc);

        $status = null;

        if (array_key_exists('status', $params)) {
            $status = $params['status'];

            if (
                !is_string($status) ||
                !in_array(
                    $status,
                    $allowedStatuses,
                    true
                )
            ) {
                throw new InvalidArgumentException(
                    'El estado solicitado no es valido.'
                );
            }
        }

        $page = 1;
        $limit = 20;

        if ($supportsPagination) {
            if (array_key_exists('page', $params)) {
                $page = $this->readInteger(
                    $params['page'],
                    1,
                    $maximumPage
                );
            }

            if (array_key_exists('limit', $params)) {
                $limit = $this->readInteger(
                    $params['limit'],
                    1,
                    50
                );
            }
        }

        return [
            'eventId' => $eventId,
            'from' => $from?->format('Y-m-d'),
            'to' => $to?->format('Y-m-d'),
            'fromAt' => $fromAt,
            'toExclusive' => $toExclusive,
            'timezone' => self::REPORT_TIMEZONE,
            'status' => $status,
            'page' => $page,
            'limit' => $limit,
        ];
    }

    /**
     * Comprobar que el evento exista y este autorizado.
     */
    public function authorizeEvent(
        FirestoreClient $firestore,
        ?string $eventId,
        ?string $sellerId,
        ?Transaction $transaction = null
    ): void {
        if ($eventId === null) {
            return;
        }

        if (!$this->validId($eventId)) {
            throw new InvalidArgumentException(
                'El identificador del evento no es valido.'
            );
        }

        $document = $firestore
            ->collection('events')
            ->document($eventId);

        $snapshot = $transaction !== null
            ? $transaction->snapshot($document)
            : $document->snapshot();

        if (!$snapshot->exists()) {
            throw new OutOfBoundsException(
                'El evento no existe.'
            );
        }

        $event = $snapshot->data();

        if (!is_array($event)) {
            throw new OutOfBoundsException(
                'El evento no existe.'
            );
        }

        // Ocultar eventos ajenos al vendedor.
        if (
            $sellerId !== null &&
            ($event['sellerId'] ?? null) !== $sellerId
        ) {
            throw new OutOfBoundsException(
                'El evento no existe.'
            );
        }
    }

    /**
     * Comprobar si se solicito un periodo.
     */
    public function hasPeriod(array $filters): bool
    {
        return ($filters['fromAt'] ?? null) !== null ||
            ($filters['toExclusive'] ?? null) !== null;
    }

    /**
     * Comprobar si una fecha pertenece al periodo.
     */
    public function matchesTimestamp(
        mixed $value,
        array $filters
    ): bool {
        if (!$this->hasPeriod($filters)) {
            return true;
        }

        $timestamp = $this->readTimestamp($value);

        if ($timestamp === null) {
            return false;
        }

        $from = $filters['fromAt'] ?? null;

        $to = $filters['toExclusive'] ?? null;

        if ($from !== null && $timestamp < $from) {
            return false;
        }

        if ($to !== null && $timestamp >= $to) {
            return false;
        }

        return true;
    }

    /**
     * Comprobar si un evento coincide con el periodo.
     *
     * Se incluyen los eventos que comienzan, terminan
     * o permanecen activos dentro del intervalo.
     */
    public function matchesEventPeriod(
        array $event,
        array $filters
    ): bool {
        if (!$this->hasPeriod($filters)) {
            return true;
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
            return false;
        }

        $from = $filters['fromAt'] ?? null;

        $to = $filters['toExclusive'] ?? null;

        if ($from !== null && $end <= $from) {
            return false;
        }

        if ($to !== null && $start >= $to) {
            return false;
        }

        return true;
    }

    /**
     * Comprobar si el identificador coincide
     * con el evento solicitado.
     */
    public function matchesEventId(
        mixed $eventId,
        array $filters
    ): bool {
        $requestedEvent = $filters['eventId'] ?? null;

        if ($requestedEvent === null) {
            return true;
        }

        return $eventId === $requestedEvent;
    }

    /**
     * Preparar los filtros publicos de la respuesta.
     */
    public function publicFilters(
        array $filters,
        bool $includesStatus = false
    ): array {
        $result = [
            'eventId' => $filters['eventId'] ?? null,
            'from' => $filters['from'] ?? null,
            'to' => $filters['to'] ?? null,
            'timezone' => self::REPORT_TIMEZONE,
        ];

        if ($includesStatus) {
            $result['status'] =
                $filters['status'] ?? null;
        }

        return $result;
    }

    /**
     * Validar estrictamente fechas YYYY-MM-DD.
     */
    private function parseDate(
        mixed $value,
        DateTimeZone $timezone
    ): DateTimeImmutable {
        if (
            !is_string($value) ||
            preg_match(
                '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/',
                $value
            ) !== 1
        ) {
            throw new InvalidArgumentException(
                'La fecha debe tener el formato YYYY-MM-DD.'
            );
        }

        $parts = explode('-', $value);

        $year = (int) $parts[0];

        $month = (int) $parts[1];

        $day = (int) $parts[2];

        if (
            $year < 1 ||
            $year > 9998 ||
            !checkdate($month, $day, $year)
        ) {
            throw new InvalidArgumentException(
                'La fecha solicitada no existe.'
            );
        }

        $date = DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            $value,
            $timezone
        );

        if (
            $date === false ||
            $date->format('Y-m-d') !== $value
        ) {
            throw new InvalidArgumentException(
                'La fecha solicitada no es valida.'
            );
        }

        return $date;
    }

    /**
     * Comprobar que la solicitud no tenga
     * campos adicionales en el cuerpo.
     */
    private function hasEmptyBody(
        Request $request
    ): bool {
        if ($request->request->all() !== []) {
            return false;
        }

        if ($request->files->all() !== []) {
            return false;
        }

        $content = trim(
            $request->getContent()
        );

        if ($content === '') {
            return true;
        }

        if (!$request->isJson()) {
            return false;
        }

        $decoded = json_decode(
            $content,
            true
        );

        if (json_last_error() !== JSON_ERROR_NONE) {
            return false;
        }

        return is_array($decoded) &&
            $decoded === [];
    }

    /**
     * Validar los parametros de paginacion.
     */
    private function readInteger(
        mixed $value,
        int $minimum,
        int $maximum
    ): int {
        if (
            !is_string($value) ||
            preg_match(
                '/\A[1-9][0-9]{0,4}\z/',
                $value
            ) !== 1
        ) {
            throw new InvalidArgumentException(
                'El parametro numerico no es valido.'
            );
        }

        $number = (int) $value;

        if (
            $number < $minimum ||
            $number > $maximum
        ) {
            throw new InvalidArgumentException(
                'El parametro numerico esta fuera del limite permitido.'
            );
        }

        return $number;
    }

    /**
     * Validar identificadores de Firestore.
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
     * Convertir fechas de Firestore.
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