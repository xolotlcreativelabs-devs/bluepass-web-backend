<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CommercialSeatMapEnvironment;
use DateTimeImmutable;
use DateTimeInterface;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\DocumentSnapshot;
use Google\Cloud\Firestore\FieldPath;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

final class CustomerSeatReservationController extends Controller
{
    public function index(
        Request $request,
        FirestoreClient $firestore
    ): JsonResponse {
        return $this->handle(
            $request,
            $firestore,
            function (string $uid) use ($request, $firestore): JsonResponse {
                $params = $request->query();

                if (array_diff(array_keys($params), ['limit', 'cursor'])) {
                    return $this->error('Invalid request parameters.', 422);
                }

                $limit = filter_var(
                    $params['limit'] ?? 20,
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1, 'max_range' => 50]]
                );

                if ($limit === false) {
                    return $this->error('Invalid limit.', 422);
                }

                $query = $firestore
                    ->collectionGroup('reservations')
                    ->where('userId', '=', $uid)
                    ->where('source', '=', 'seat_map')
                    ->orderBy('createdAt', 'DESC')
                    ->orderBy(FieldPath::documentId(), 'DESC');

                if (array_key_exists('cursor', $params)) {
                    $cursor = $params['cursor'];

                    if (
                        !is_string($cursor) ||
                        !preg_match(
                            '/^([A-Za-z0-9_-]{1,128}):([A-Za-z0-9_-]{1,128})$/D',
                            $cursor,
                            $parts
                        )
                    ) {
                        return $this->error('Invalid cursor.', 422);
                    }

                    $snapshot = $this->reference(
                        $firestore,
                        $parts[1],
                        $parts[2]
                    )->snapshot();

                    if (
                        !$snapshot->exists() ||
                        !$this->belongsTo($snapshot->data(), $uid, $parts[1])
                    ) {
                        return $this->error('Invalid cursor.', 422);
                    }

                    $createdAt = $snapshot->data()['createdAt'] ?? null;

                    if (!$createdAt instanceof Timestamp) {
                        return $this->error('Invalid cursor.', 422);
                    }

                    $query = $query->startAfter([
                        $createdAt,
                        $snapshot->reference(),
                    ]);
                }

                $documents = $query->limit($limit + 1)->documents();

                $reservations = [];
                $nextCursor = null;
                $hasMore = false;
                $lastCursor = null;
                $scanned = 0;
                $now = new DateTimeImmutable();

                foreach ($documents as $document) {
                    $data = $document->data();
                    $eventId = $data['eventId'] ?? null;

                    if (
                        !$this->validId($eventId) ||
                        !$this->belongsTo($data, $uid, $eventId) ||
                        $document->reference()->path() !==
                            'events/' . $eventId .
                            '/reservations/' . $document->id()
                    ) {
                        throw new \RuntimeException(
                            'Invalid reservation identity.'
                        );
                    }

                    if ($scanned >= $limit) {
                        $hasMore = true;
                        $nextCursor = $lastCursor;
                        break;
                    }

                    $scanned++;
                    $lastCursor = $eventId . ':' . $document->id();

                    if (($data['channel'] ?? null) === 'presencial') {
                        continue;
                    }

                    $reservations[] = $this->format($document, $now);
                }

                return $this->respond([
                    'reservations' => $reservations,
                    'pagination' => [
                        'limit' => $limit,
                        'hasMore' => $hasMore,
                        'nextCursor' => $nextCursor,
                    ],
                    'serverTime' => $now->format(DateTimeInterface::ATOM),
                ]);
            }
        );
    }

    public function show(
        Request $request,
        string $eventId,
        string $reservationId,
        FirestoreClient $firestore
    ): JsonResponse {
        return $this->handle(
            $request,
            $firestore,
            function (string $uid) use (
                $request,
                $eventId,
                $reservationId,
                $firestore
            ): JsonResponse {
                if ($request->query() !== []) {
                    return $this->error('Invalid request parameters.', 422);
                }

                return $this->find(
                    $firestore,
                    $uid,
                    $eventId,
                    $reservationId
                );
            }
        );
    }

    public function byIdempotencyKey(
        Request $request,
        string $eventId,
        FirestoreClient $firestore
    ): JsonResponse {
        return $this->handle(
            $request,
            $firestore,
            function (string $uid) use (
                $request,
                $eventId,
                $firestore
            ): JsonResponse {
                if ($request->query() !== []) {
                    return $this->error('Invalid request parameters.', 422);
                }

                $key = $request->header('Idempotency-Key');

                if (
                    !is_string($key) ||
                    !preg_match('/^[A-Za-z0-9_-]{8,128}$/D', $key)
                ) {
                    return $this->error('Invalid Idempotency-Key.', 422);
                }

                $reservationId = hash(
                    'sha256',
                    'seat-map:' . $uid . ':' . $key
                );

                return $this->find(
                    $firestore,
                    $uid,
                    $eventId,
                    $reservationId
                );
            }
        );
    }

    private function find(
        FirestoreClient $firestore,
        string $uid,
        string $eventId,
        string $reservationId
    ): JsonResponse {
        if (
            !$this->validId($eventId) ||
            !$this->validId($reservationId)
        ) {
            return $this->error('Reservation not found.', 404);
        }

        $document = $this->reference(
            $firestore,
            $eventId,
            $reservationId
        )->snapshot();

        if (
            !$document->exists() ||
            !$this->belongsTo($document->data(), $uid, $eventId) ||
            ($document->data()['channel'] ?? null) === 'presencial'
        ) {
            return $this->error('Reservation not found.', 404);
        }

        $now = new DateTimeImmutable();

        return $this->respond([
            'reservation' => $this->format($document, $now),
            'serverTime' => $now->format(DateTimeInterface::ATOM),
        ]);
    }

    private function reference(
        FirestoreClient $firestore,
        string $eventId,
        string $reservationId
    ) {
        return $firestore
            ->collection('events')
            ->document($eventId)
            ->collection('reservations')
            ->document($reservationId);
    }

    private function belongsTo(
        array $data,
        string $uid,
        string $eventId
    ): bool {
        return ($data['schemaVersion'] ?? null) === 1 &&
            ($data['source'] ?? null) === 'seat_map' &&
            ($data['userId'] ?? null) === $uid &&
            ($data['eventId'] ?? null) === $eventId;
    }

    private function format(
        DocumentSnapshot $document,
        DateTimeImmutable $now
    ): array {
        $data = $document->data();

        $status = $data['status'] ?? null;
        $expiration = $data['expiresAt'] ?? null;

        if ($expiration instanceof Timestamp) {
            $expiration = $expiration->get();
        }

        $expiresAt = $this->date($expiration);

        if (
            !in_array(
                $status,
                ['active', 'expired', 'cancelled', 'confirmed'],
                true
            ) ||
            $expiresAt === null
        ) {
            throw new \RuntimeException('Invalid reservation status.');
        }

        $effectiveStatus = $status;

        if (
            $status === 'active' &&
            $expiration <= $now
        ) {
            $effectiveStatus = 'expired';
        }

        $items = [];
        $subtotal = 0;
        $quantity = 0;
        $generalQuantity = 0;
        $numberedQuantity = 0;
        $seenSeats = [];
        $seenTypes = [];

        $storedItems = $data['items'] ?? null;

        if (
            !is_array($storedItems) ||
            !array_is_list($storedItems) ||
            count($storedItems) < 1 ||
            count($storedItems) > 10 ||
            ($data['currency'] ?? null) !== 'MXN'
        ) {
            throw new \RuntimeException('Invalid reservation items.');
        }

        foreach ($storedItems as $item) {
            if (!is_array($item)) {
                throw new \RuntimeException('Invalid reservation item.');
            }

            $type = $item['ticketTypeId'] ?? null;
            $count = $item['quantity'] ?? null;
            $price = $item['unitPrice'] ?? null;
            $general = $item['generalQuantity'] ?? null;
            $seats = $item['seatIds'] ?? null;

            if (
                !$this->validId($type) ||
                isset($seenTypes[$type]) ||
                !is_int($count) ||
                $count < 1 ||
                $count > 10 ||
                !is_int($price) ||
                $price < 0 ||
                $price > 10000000 ||
                !is_int($general) ||
                $general < 0 ||
                !is_array($seats) ||
                !array_is_list($seats) ||
                $general + count($seats) !== $count ||
                ($item['currency'] ?? null) !== 'MXN'
            ) {
                throw new \RuntimeException('Invalid reservation amounts.');
            }

            $seenTypes[$type] = true;

            foreach ($seats as $seat) {
                if (
                    !is_string($seat) ||
                    !preg_match('/^seat_[a-f0-9]{64}$/D', $seat) ||
                    isset($seenSeats[$seat])
                ) {
                    throw new \RuntimeException('Invalid reserved seat.');
                }

                $seenSeats[$seat] = true;
            }

            $lineSubtotal = $count * $price;

            $items[] = [
                'ticketTypeId' => $type,
                'quantity' => $count,
                'generalQuantity' => $general,
                'numberedQuantity' => count($seats),
                'seatIds' => $seats,
                'unitPrice' => $price,
                'subtotal' => $lineSubtotal,
                'currency' => 'MXN',
            ];

            $subtotal += $lineSubtotal;
            $quantity += $count;
            $generalQuantity += $general;
            $numberedQuantity += count($seats);
        }

        if (
            $quantity > 10 ||
            $quantity !== ($data['quantity'] ?? null) ||
            $generalQuantity !== ($data['generalQuantity'] ?? null) ||
            $numberedQuantity !== ($data['numberedQuantity'] ?? null)
        ) {
            throw new \RuntimeException('Invalid reservation quantities.');
        }

        $orderId = $data['orderId'] ?? null;

        return [
            'id' => $document->id(),
            'source' => 'seat_map',
            'eventId' => $data['eventId'],
            'mapRevision' => $data['mapRevision'] ?? null,
            'status' => $effectiveStatus,
            'storedStatus' => $status,
            'items' => $items,
            'quantity' => $quantity,
            'generalQuantity' => $generalQuantity,
            'numberedQuantity' => $numberedQuantity,
            'subtotal' => $subtotal,
            'currency' => 'MXN',
            'orderId' => $this->validId($orderId) ? $orderId : null,
            'createdAt' => $this->date($data['createdAt'] ?? null),
            'updatedAt' => $this->date($data['updatedAt'] ?? null),
            'expiresAt' => $expiresAt,
            'canContinue' => $effectiveStatus === 'active',
        ];
    }

    private function handle(
        Request $request,
        FirestoreClient $firestore,
        callable $operation
    ): JsonResponse {
        $uid = $request->attributes->get('firebase_uid');

        if (!$this->validId($uid)) {
            return $this->error('Authentication required.', 401);
        }

        if ($request->attributes->get('firebase_role') !== 'customer') {
            return $this->error('Customer access required.', 403);
        }

        if (
            $request->allFiles() !== [] ||
            trim($request->getContent()) !== ''
        ) {
            return $this->error('Invalid request body.', 422);
        }

        try {
            if (!CommercialSeatMapEnvironment::customerApiEnabled($firestore)) {
                return $this->error('Commercial checkout unavailable.', 404);
            }

            $user = $firestore
                ->collection('users')
                ->document($uid)
                ->snapshot();

            $profile = $user->exists() ? $user->data() : [];

            if (
                ($profile['authSubject'] ?? null) !== $uid ||
                ($profile['role'] ?? null) !== 'customer' ||
                ($profile['status'] ?? null) !== 'active'
            ) {
                return $this->error('Customer access required.', 403);
            }

            return $operation($uid);
        } catch (Throwable $exception) {
            Log::error('Commercial reservation query failed.', [
                'exception' => get_class($exception),
            ]);

            return $this->error(
                'Reservation query could not be completed.',
                500
            );
        }
    }

    private function validId(mixed $value): bool
    {
        return is_string($value) &&
            preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $value) === 1;
    }

    private function date(mixed $value): ?string
    {
        if ($value instanceof Timestamp) {
            $value = $value->get();
        }

        return $value instanceof DateTimeInterface
            ? $value->format(DateTimeInterface::ATOM)
            : null;
    }

    private function error(
        string $message,
        int $status
    ): JsonResponse {
        return $this->respond(['message' => $message], $status);
    }

    private function respond(
        array $data,
        int $status = 200
    ): JsonResponse {
        return response()->json($data, $status)
            ->header(
                'Cache-Control',
                'private, no-store, no-cache, must-revalidate'
            )
            ->header('X-Content-Type-Options', 'nosniff');
    }
}