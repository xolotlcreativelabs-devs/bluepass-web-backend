<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;

final class SeatMapOrderService
{
    public function __construct(
        private readonly FirestoreTransactionService $transactions,
        private readonly SeatMapOrderValidator $validator,
        private readonly SeatMapReservationReleaseService $inventory,
        private readonly OrderAmountCalculator $calculator
    ) {
    }

    public function create(
        FirestoreClient $firestore,
        string $uid,
        string $eventId,
        string $idempotencyKey,
        array $input,
        ?string $verifiedEmail = null
    ): array {
        $reservationId = $input['reservationId'] ?? null;

        if (
            !$this->validId($uid) ||
            !$this->validId($eventId) ||
            !$this->validId($reservationId) ||
            !preg_match(
                '/^[A-Za-z0-9_-]{8,128}$/D',
                $idempotencyKey
            ) ||
            array_diff(
                array_keys($input),
                ['reservationId', 'items']
            ) !== []
        ) {
            return $this->failure(
                422,
                'Invalid order request.'
            );
        }

        // Keep the same order identity namespace used
        // by the existing online checkout.

        $orderId = hash(
            'sha256',
            $uid . ':' . $idempotencyKey
        );

        $eventRef = $firestore
            ->collection('events')
            ->document($eventId);

        $reservationRef = $eventRef
            ->collection('reservations')
            ->document($reservationId);

        $userRef = $firestore
            ->collection('users')
            ->document($uid);

        $orderRef = $firestore
            ->collection('orders')
            ->document($orderId);

        try {
            return $this->transactions->run(
                $firestore,
                function (Transaction $tx) use (
                    $eventRef,
                    $reservationRef,
                    $userRef,
                    $orderRef,
                    $uid,
                    $eventId,
                    $reservationId,
                    $orderId,
                    $idempotencyKey,
                    $input,
                    $verifiedEmail
                ): array {
                    $userSnapshot = $tx->snapshot($userRef);

                    if (
                        !$userSnapshot->exists() ||
                        ($userSnapshot->data()['authSubject'] ?? null) !== $uid ||
                        ($userSnapshot->data()['role'] ?? null) !== 'customer' ||
                        ($userSnapshot->data()['status'] ?? null) !== 'active'
                    ) {
                        return $this->failure(
                            403,
                            'Customer not authorized.'
                        );
                    }

                    $user = $userSnapshot->data();

                    $eventSnapshot = $tx->snapshot($eventRef);

                    if (!$eventSnapshot->exists()) {
                        return $this->failure(
                            404,
                            'Event not found.'
                        );
                    }

                    $event = $eventSnapshot->data();

                    if (
                        ($event['status'] ?? null) !== 'published' ||
                        ($event['visibility'] ?? 'public') !== 'public' ||
                        ($event['isPrivate'] ?? false) !== false
                    ) {
                        return $this->failure(
                            404,
                            'Event not available.'
                        );
                    }

                    $reservationSnapshot = $tx->snapshot(
                        $reservationRef
                    );

                    if (!$reservationSnapshot->exists()) {
                        return $this->failure(
                            404,
                            'Reservation not found.'
                        );
                    }

                    $reservation =
                        $reservationSnapshot->data();

                    $now = new DateTimeImmutable();

                    $validated = $this->validator->validate(
                        $reservation,
                        $uid,
                        $eventId,
                        $input,
                        $now
                    );

                    if (
                        ($reservation['sellerId'] ?? null) !==
                            ($event['sellerId'] ?? null) ||
                        !$this->validId(
                            $event['sellerId'] ?? null
                        )
                    ) {
                        return $this->failure(
                            409,
                            'Invalid event ownership.'
                        );
                    }

                    $manifestSnapshot = $tx->snapshot(
                        $eventRef
                            ->collection('accessInventory')
                            ->document('current')
                    );

                    if (!$manifestSnapshot->exists()) {
                        return $this->failure(
                            409,
                            'Commercial inventory not found.'
                        );
                    }

                    $manifest = $manifestSnapshot->data();

                    if (
                        ($manifest['schemaVersion'] ?? null) !== 1 ||
                        ($manifest['eventId'] ?? null) !== $eventId ||
                        ($manifest['sellerId'] ?? null) !== $event['sellerId'] ||
                        ($manifest['mapRevision'] ?? null) !==
                            $validated['mapRevision'] ||
                        ($manifest['status'] ?? null) !== 'published' ||
                        ($manifest['seatsGenerated'] ?? null) !== true ||
                        ($manifest['salesEnabled'] ?? null) !== true
                    ) {
                        return $this->failure(
                            409,
                            'Commercial sales are disabled.'
                        );
                    }

                    $orderSnapshot = $tx->snapshot(
                        $orderRef
                    );

                    // Validate seat ownership and reserved
                    // counters without applying any release.

                    $this->inventory->prepare(
                        $tx,
                        $eventRef,
                        $reservationId,
                        $reservation
                    );

                    $fingerprint = hash(
                        'sha256',
                        json_encode(
                            [
                                $reservationId,
                                $validated['mapRevision'],
                                $validated['items'],
                            ],
                            JSON_THROW_ON_ERROR
                        )
                    );

                    if ($orderSnapshot->exists()) {
                        $existing = $orderSnapshot->data();

                        if (
                            ($existing['source'] ?? null) !== 'seat_map' ||
                            ($existing['userId'] ?? null) !== $uid ||
                            ($existing['eventId'] ?? null) !== $eventId ||
                            ($existing['reservationId'] ?? null) !== $reservationId ||
                            ($existing['selectionFingerprint'] ?? null) !== $fingerprint ||
                            ($existing['status'] ?? null) !== 'pending' ||
                            ($reservation['orderId'] ?? null) !== $orderId
                        ) {
                            return $this->failure(
                                409,
                                'Idempotency key already in use.'
                            );
                        }

                        return [
                            'code' => 200,
                            'idempotent' => true,
                            'order' => $this->format(
                                $orderId,
                                $existing
                            ),
                        ];
                    }

                    if (
                        ($reservation['orderId'] ?? null) !== null
                    ) {
                        return $this->failure(
                            409,
                            'Reservation already has an order.'
                        );
                    }

                    $pricedItems = [];

                    foreach ($validated['items'] as $item) {
                        $pricedItems[] = [
                            'ticketTypeId' =>
                                $item['ticketTypeId'],
                            'quantity' => $item['quantity'],
                            'unitPrice' => $item['unitPrice'],
                            'currency' => 'MXN',
                        ];
                    }

                    // Reuse existing BluePass amounts
                    // and fee calculation.

                    $amounts = $this->calculator
                        ->calculateItems($pricedItems);

                    $detailsByType = [];

                    foreach ($validated['items'] as $item) {
                        $detailsByType[
                            $item['ticketTypeId']
                        ] = $item;
                    }

                    $orderItems = [];

                    foreach ($amounts['items'] as $item) {
                        $details = $detailsByType[
                            $item['ticketTypeId']
                        ];

                        $orderItems[] = array_merge(
                            $item,
                            [
                                'seatIds' =>
                                    $details['seatIds'],
                                'generalQuantity' =>
                                    $details['generalQuantity'],
                            ]
                        );
                    }

                    $timestamp = new Timestamp($now);

                    $order = [
                        'schemaVersion' => 1,
                        'source' => 'seat_map',
                        'userId' => $uid,
                        'eventId' => $eventId,
                        'sellerId' => $event['sellerId'],
                        'channel' => 'online',
                        'reservationId' => $reservationId,
                        'idempotencyKey' => $idempotencyKey,
                        'selectionFingerprint' => $fingerprint,
                        'mapRevision' => $validated['mapRevision'],
                        'items' => $orderItems,
                        'quantity' => $amounts['quantity'],
                        'generalQuantity' =>
                            $validated['generalQuantity'],
                        'numberedQuantity' =>
                            $validated['numberedQuantity'],
                        'currency' => $amounts['currency'],
                        'subtotal' => $amounts['subtotal'],
                        'fees' => $amounts['fees'],
                        'total' => $amounts['total'],
                        'status' => 'pending',
                        'buyer' => [
                            'id' => $uid,
                            'name' => is_string(
                                $user['name'] ?? null
                            ) ? $user['name'] : '',
                            'email' => is_string($verifiedEmail)
                                && filter_var(trim($verifiedEmail), FILTER_VALIDATE_EMAIL) !== false
                                    ? trim($verifiedEmail)
                                    : '',
                        ],
                        'expiresAt' => new Timestamp(
                            $validated['expiresAt']
                        ),
                        'createdAt' => $timestamp,
                        'updatedAt' => $timestamp,
                    ];

                    // Order and reservation link are atomic.
                    // Do not reserve inventory a second time.

                    $tx->create(
                        $orderRef,
                        $order
                    );

                    $tx->update(
                        $reservationRef,
                        [
                            [
                                'path' => 'orderId',
                                'value' => $orderId,
                            ],
                            [
                                'path' => 'updatedAt',
                                'value' => $timestamp,
                            ],
                        ]
                    );

                    return [
                        'code' => 201,
                        'idempotent' => false,
                        'order' => $this->format(
                            $orderId,
                            $order
                        ),
                    ];
                }
            );
        } catch (DomainException $exception) {
            return $this->failure(
                in_array(
                    $exception->getCode(),
                    [403, 404, 409, 422],
                    true
                ) ? $exception->getCode() : 409,
                $exception->getMessage()
            );
        }
    }

    private function format(
        string $id,
        array $order
    ): array {
        $expiresAt = $order['expiresAt'] ?? null;

        if ($expiresAt instanceof Timestamp) {
            $expiresAt = $expiresAt->get();
        }

        return [
            'id' => $id,
            'source' => 'seat_map',
            'eventId' => $order['eventId'],
            'sellerId' => $order['sellerId'],
            'channel' => $order['channel'],
            'reservationId' => $order['reservationId'],
            'mapRevision' => $order['mapRevision'],
            'items' => $order['items'],
            'quantity' => $order['quantity'],
            'generalQuantity' => $order['generalQuantity'],
            'numberedQuantity' => $order['numberedQuantity'],
            'currency' => $order['currency'],
            'subtotal' => $order['subtotal'],
            'fees' => $order['fees'],
            'total' => $order['total'],
            'status' => $order['status'],
            'expiresAt' =>
                $expiresAt instanceof DateTimeInterface
                    ? $expiresAt->format(
                        DateTimeInterface::ATOM
                    )
                    : null,
        ];
    }

    private function validId(mixed $value): bool
    {
        return is_string($value) &&
            preg_match(
                '/^[A-Za-z0-9_-]{1,128}$/D',
                $value
            ) === 1;
    }

    private function failure(
        int $code,
        string $message
    ): array {
        return [
            'code' => $code,
            'message' => $message,
        ];
    }
}