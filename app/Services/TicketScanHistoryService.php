<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use InvalidArgumentException;
use OverflowException;

final class TicketScanHistoryService
{
    private const MAX_RECORDS = 10000;

    private const RESULTS = [
        'accepted',
        'used',
        'cancelled',
        'invalid',
        'wrong_event',
    ];

    private const REASONS = [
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

    public function listing(
        FirestoreClient $firestore,
        string $eventId,
        int $limit = 20,
        ?string $cursor = null
    ): array {
        if (
            !$this->validId($eventId) ||
            $limit < 1 ||
            $limit > 100
        ) {
            throw new InvalidArgumentException(
                'Parametros de historial invalidos.'
            );
        }

        $boundary = $cursor !== null
            ? $this->decodeCursor($cursor, $eventId)
            : null;

        $records = [];
        $read = 0;

        $documents = $firestore
            ->collection('ticket_scans')
            ->where('eventId', '=', $eventId)
            ->limit(self::MAX_RECORDS + 1)
            ->documents();

        foreach ($documents as $document) {
            if (!$document->exists()) {
                continue;
            }

            if (++$read > self::MAX_RECORDS) {
                throw new OverflowException(
                    'El historial supera el limite permitido.'
                );
            }

            $record = $this->normalize(
                $document->id(),
                $document->data(),
                $eventId
            );

            if ($record === null) {
                continue;
            }

            if ($boundary !== null) {
                $comparison = strcmp(
                    $record['scannedAt'],
                    $boundary['scannedAt']
                );

                if (
                    $comparison > 0 ||
                    (
                        $comparison === 0 &&
                        strcmp(
                            $record['id'],
                            $boundary['id']
                        ) <= 0
                    )
                ) {
                    continue;
                }
            }

            $records[] = $record;
        }

        usort(
            $records,
            static function (array $a, array $b): int {
                return strcmp(
                    $b['scannedAt'],
                    $a['scannedAt']
                ) ?: strcmp(
                    $a['id'],
                    $b['id']
                );
            }
        );

        $hasNextPage = count($records) > $limit;

        $items = array_slice($records, 0, $limit);

        $nextCursor = null;

        if ($hasNextPage && $items !== []) {
            $last = $items[array_key_last($items)];

            $nextCursor = $this->encodeCursor(
                $eventId,
                $last
            );
        }

        return [
            'message' =>
                'Historial consultado correctamente.',
            'eventId' => $eventId,
            'scans' => $items,
            'count' => count($items),
            'pagination' => [
                'limit' => $limit,
                'hasNextPage' => $hasNextPage,
                'nextCursor' => $nextCursor,
            ],
            'timezone' => 'UTC',
        ];
    }

    private function normalize(
        string $id,
        array $data,
        string $eventId
    ): ?array {
        if (
            !$this->validId($id) ||
            ($data['eventId'] ?? null) !== $eventId ||
            !$this->validId($data['staffId'] ?? null)
        ) {
            return null;
        }

        $result = $data['result'] ?? null;

        if (!in_array($result, self::RESULTS, true)) {
            return null;
        }

        $scannedAt = $this->formatDate(
            $data['scannedAt'] ?? null
        );

        if ($scannedAt === null) {
            return null;
        }

        $ticketId = $data['ticketId'] ?? null;

        if (
            $result === 'wrong_event' ||
            !$this->validId($ticketId)
        ) {
            $ticketId = null;
        }

        $reason = $data['reason'] ?? null;

        return [
            'id' => $id,
            'ticketId' => $ticketId,
            'scannedAt' => $scannedAt,
            'result' => $result,
            'reason' => in_array(
                $reason,
                self::REASONS,
                true
            ) ? $reason : null,
        ];
    }

    private function encodeCursor(
        string $eventId,
        array $record
    ): string {
        $payload = json_encode([
            'eventId' => $eventId,
            'id' => $record['id'],
            'scannedAt' => $record['scannedAt'],
        ], JSON_THROW_ON_ERROR);

        return rtrim(
            strtr(
                base64_encode($payload),
                '+/',
                '-_'
            ),
            '='
        );
    }

    private function decodeCursor(
        string $cursor,
        string $eventId
    ): array {
        if (
            preg_match(
                '/\A[A-Za-z0-9_-]{1,1024}\z/',
                $cursor
            ) !== 1
        ) {
            throw new InvalidArgumentException(
                'Cursor invalido.'
            );
        }

        $decoded = base64_decode(
            strtr($cursor, '-_', '+/'),
            true
        );

        if ($decoded === false) {
            throw new InvalidArgumentException(
                'Cursor invalido.'
            );
        }

        try {
            $data = json_decode(
                $decoded,
                true,
                8,
                JSON_THROW_ON_ERROR
            );
        } catch (\JsonException $exception) {
            throw new InvalidArgumentException(
                'Cursor invalido.'
            );
        }

        if (
            !is_array($data) ||
            count($data) !== 3 ||
            ($data['eventId'] ?? null) !== $eventId ||
            !$this->validId($data['id'] ?? null) ||
            !is_string($data['scannedAt'] ?? null)
        ) {
            throw new InvalidArgumentException(
                'Cursor invalido para este evento.'
            );
        }

        $date = DateTimeImmutable::createFromFormat(
            '!Y-m-d\TH:i:s.u\Z',
            $data['scannedAt'],
            new DateTimeZone('UTC')
        );

        if (
            $date === false ||
            $this->formatDate($date)
                !== $data['scannedAt']
        ) {
            throw new InvalidArgumentException(
                'Fecha de cursor invalida.'
            );
        }

        return $data;
    }

    private function validId(mixed $value): bool
    {
        return is_string($value) &&
            preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $value
            ) === 1;
    }

    private function formatDate(mixed $value): ?string
    {
        if ($value instanceof Timestamp) {
            $value = $value->get();
        }

        if (!$value instanceof DateTimeInterface) {
            return null;
        }

        return DateTimeImmutable::createFromInterface(
            $value
        )->setTimezone(
            new DateTimeZone('UTC')
        )->format('Y-m-d\TH:i:s.u\Z');
    }
}