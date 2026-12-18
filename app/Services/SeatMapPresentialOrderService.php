<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use InvalidArgumentException;

final class SeatMapPresentialOrderService
{
    public function __construct(
        private readonly FirestoreTransactionService $transactions,
        private readonly SeatReservationValidator $validator,
        private readonly SeatMapReservationPreparationService $preparation,
        private readonly SeatMapReservationReleaseService $inventory,
        private readonly OrderAmountCalculator $calculator
    ) {
    }

    public function create(
        FirestoreClient $firestore,
        string $sellerId,
        string $eventId,
        string $key,
        array $input
    ): array {
        if (!SeatMapPresentialEnvironment::isEnabled($firestore)) {
            return $this->failure(
                503,
                'Commercial presential sales are disabled.'
            );
        }

        if (
            !$this->validId($sellerId) ||
            !$this->validId($eventId) ||
            !preg_match('/^[A-Za-z0-9_-]{8,128}$/D', $key) ||
            array_diff(
                array_keys($input),
                [
                    'buyerMode',
                    'buyerId',
                    'mapRevision',
                    'items',
                ]
            ) !== [] ||
            ($input['buyerMode'] ?? 'registered') !== 'registered' ||
            !$this->validId($input['buyerId'] ?? null) ||
            !is_int($input['mapRevision'] ?? null) ||
            $input['mapRevision'] < 1 ||
            $input['mapRevision'] > 2147483647
        ) {
            return $this->failure(
                422,
                'Invalid commercial order request.'
            );
        }

        try {
            $selection = $this->validator->normalize(
                $input['items'] ?? null
            );
        } catch (InvalidArgumentException $exception) {
            return $this->failure(
                422,
                $exception->getMessage()
            );
        }

        $buyerId = $input['buyerId'];
        $revision = $input['mapRevision'];

        $orderId = hash(
            'sha256',
            'presencial:' . $sellerId . ':' . $key
        );

        $reservationId = hash(
            'sha256',
            'reservation:' . $orderId
        );

        $fingerprint = hash(
            'sha256',
            json_encode([
                $sellerId,
                $buyerId,
                $eventId,
                $revision,
                $selection['items'],
            ], JSON_THROW_ON_ERROR)
        );

        $eventRef = $firestore
            ->collection('events')
            ->document($eventId);

        $sellerRef = $firestore
            ->collection('users')
            ->document($sellerId);

        $buyerRef = $firestore
            ->collection('users')
            ->document($buyerId);

        $orderRef = $firestore
            ->collection('orders')
            ->document($orderId);

        $reservationRef = $eventRef
            ->collection('reservations')
            ->document($reservationId);

        $auditRef = $firestore
            ->collection('audit_logs')
            ->document(
                hash(
                    'sha256',
                    'presential-created:' . $orderId
                )
            );

        try {
            return $this->transactions->run(
                $firestore,
                function (Transaction $tx) use (
                    $sellerRef,
                    $buyerRef,
                    $eventRef,
                    $orderRef,
                    $reservationRef,
                    $auditRef,
                    $sellerId,
                    $buyerId,
                    $eventId,
                    $revision,
                    $key,
                    $orderId,
                    $reservationId,
                    $selection,
                    $fingerprint
                ): array {
                    $seller = $this->read(
                        $tx,
                        $sellerRef,
                        403
                    );

                    if (
                        !$this->activeProfile(
                            $seller,
                            $sellerId,
                            'seller'
                        ) ||
                        !PresentialPaymentService::sellerAllowed(
                            $seller
                        )
                    ) {
                        throw new DomainException(
                            'Seller not authorized.',
                            403
                        );
                    }

                    $event = $this->read(
                        $tx,
                        $eventRef
                    );

                    if (
                        ($event['sellerId'] ?? null) !== $sellerId
                    ) {
                        throw new DomainException(
                            'Event not found.',
                            404
                        );
                    }

                    $settings =
                        PresentialPaymentService::eventSettings(
                            $event
                        );

                    if (
                        !$settings['enabled'] ||
                        (
                            !$settings['cash'] &&
                            !$settings['externalTerminal']
                        )
                    ) {
                        throw new DomainException(
                            'Presential sales are disabled.',
                            409
                        );
                    }

                    $buyer = $this->read(
                        $tx,
                        $buyerRef,
                        409
                    );

                    if (
                        !$this->activeProfile(
                            $buyer,
                            $buyerId,
                            'customer'
                        ) ||
                        PresentialBuyerService::isInternalId(
                            $buyerId
                        )
                    ) {
                        throw new DomainException(
                            'Buyer is not available.',
                            409
                        );
                    }

                    $now = new DateTimeImmutable();

                    $eventStart = $this->date(
                        $event['date'] ?? null
                    );

                    if (
                        ($event['status'] ?? null) !== 'published' ||
                        ($event['visibility'] ?? 'public') !== 'public' ||
                        ($event['isPrivate'] ?? false) !== false ||
                        $eventStart === null ||
                        $now >= $eventStart
                    ) {
                        throw new DomainException(
                            'Event is not available.',
                            409
                        );
                    }

                    $manifest = $this->read(
                        $tx,
                        $eventRef
                            ->collection('accessInventory')
                            ->document('current'),
                        409
                    );

                    if (
                        ($manifest['schemaVersion'] ?? null) !== 1 ||
                        ($manifest['sellerId'] ?? null) !== $sellerId ||
                        ($manifest['eventId'] ?? null) !== $eventId ||
                        ($manifest['status'] ?? null) !== 'published' ||
                        ($manifest['salesEnabled'] ?? null) !== true ||
                        ($manifest['seatsGenerated'] ?? null) !== true ||
                        ($manifest['mapRevision'] ?? null) !== $revision
                    ) {
                        throw new DomainException(
                            'Commercial inventory is unavailable.',
                            409
                        );
                    }

                    $orderSnapshot = $tx->snapshot($orderRef);

                    $reservationSnapshot = $tx->snapshot(
                        $reservationRef
                    );

                    $auditSnapshot = $tx->snapshot(
                        $auditRef
                    );

                    if ($orderSnapshot->exists()) {
                        $existing = $orderSnapshot->data();

                        $reserved = $reservationSnapshot->exists()
                            ? $reservationSnapshot->data()
                            : null;

                        if (
                            !is_array($existing) ||
                            !is_array($reserved) ||
                            ($existing['source'] ?? null) !== 'seat_map' ||
                            ($existing['channel'] ?? null) !== 'presencial' ||
                            ($existing['sellerId'] ?? null) !== $sellerId ||
                            ($existing['createdBy'] ?? null) !== $sellerId ||
                            ($existing['userId'] ?? null) !== $buyerId ||
                            ($existing['eventId'] ?? null) !== $eventId ||
                            ($existing['reservationId'] ?? null) !== $reservationId ||
                            ($existing['idempotencyKey'] ?? null) !== $key ||
                            ($existing['selectionFingerprint'] ?? null) !== $fingerprint ||
                            ($existing['status'] ?? null) !== 'pending' ||
                            ($reserved['source'] ?? null) !== 'seat_map' ||
                            ($reserved['status'] ?? null) !== 'active' ||
                            ($reserved['channel'] ?? null) !== 'presencial' ||
                            ($reserved['orderId'] ?? null) !== $orderId ||
                            ($reserved['userId'] ?? null) !== $buyerId ||
                            ($reserved['sellerId'] ?? null) !== $sellerId ||
                            ($reserved['selectionFingerprint'] ?? null) !== $fingerprint ||
                            !$auditSnapshot->exists()
                        ) {
                            throw new DomainException(
                                'Idempotency key is already in use.',
                                409
                            );
                        }

                        $expiration = $this->date(
                            $existing['expiresAt'] ?? null
                        );

                        if (
                            $expiration === null ||
                            $expiration <= $now ||
                            $this->date(
                                $reserved['expiresAt'] ?? null
                            ) != $expiration
                        ) {
                            throw new DomainException(
                                'Order has expired.',
                                409
                            );
                        }

                        app(SeatMapReleaseOrderValidator::class)
                            ->validate($reserved, $existing);

                        $this->inventory->prepare(
                            $tx,
                            $eventRef,
                            $reservationId,
                            $reserved
                        );

                        return [
                            'code' => 200,
                            'message' => 'Order already created.',
                            'idempotent' => true,
                            'order' => $this->format(
                                $orderId,
                                $existing
                            ),
                        ];
                    }

                    if (
                        $reservationSnapshot->exists() ||
                        $auditSnapshot->exists()
                    ) {
                        throw new DomainException(
                            'Inconsistent order records.',
                            409
                        );
                    }

                    // Shared online and presential inventory.
                    try {
                        $prepared = $this->preparation->prepare(
                            $tx,
                            $eventRef,
                            $eventId,
                            $event,
                            $manifest,
                            $selection,
                            $revision,
                            $eventStart,
                            $now
                        );

                    } catch (DomainException $exception) {
                        if ($exception->getCode() !== 409) {
                            throw $exception;
                        }

                        // La seleccion se rechazo antes de aplicar
                        // cambios al inventario o crear el pedido.

                        return [
                            'code' => 409,
                            'errorCode' => 'SELECTION_REJECTED',
                            'message' => $exception->getMessage(),
                        ];
                    }

                    $pricedItems = $prepared['pricedItems'];

                    $amounts = $this->calculator->calculateItems(
                        $pricedItems
                    );

                    if ($amounts['total'] <= 0) {
                        throw new DomainException(
                            'Free presential orders are not supported.',
                            422
                        );
                    }

                    $detailsByType = [];

                    foreach ($pricedItems as $item) {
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
                                'generalQuantity' =>
                                    $details['generalQuantity'],

                                'seatIds' =>
                                    $details['seatIds'],
                            ]
                        );
                    }

                    $timestamp = new Timestamp($now);

                    $expiration = new Timestamp(
                        $prepared['expiresAt']
                    );

                    $common = [
                        'schemaVersion' => 1,
                        'source' => 'seat_map',
                        'eventId' => $eventId,
                        'sellerId' => $sellerId,
                        'userId' => $buyerId,
                        'channel' => 'presencial',
                        'buyerMode' => 'registered',
                        'mapRevision' => $revision,
                        'selectionFingerprint' => $fingerprint,
                        'quantity' => $selection['quantity'],
                        'generalQuantity' =>
                            $selection['generalQuantity'],
                        'numberedQuantity' =>
                            $selection['numberedQuantity'],
                        'currency' => 'MXN',
                        'createdAt' => $timestamp,
                        'updatedAt' => $timestamp,
                        'expiresAt' => $expiration,
                    ];

                    $reservation = array_merge(
                        $common,
                        [
                            'orderId' => $orderId,
                            'items' => $pricedItems,
                            'status' => 'active',
                        ]
                    );

                    $order = array_merge(
                        $common,
                        [
                            'reservationId' => $reservationId,
                            'createdBy' => $sellerId,
                            'idempotencyKey' => $key,
                            'items' => $orderItems,
                            'subtotal' => $amounts['subtotal'],
                            'fees' => $amounts['fees'],
                            'total' => $amounts['total'],
                            'status' => 'pending',
                            'buyer' => [
                                'id' => $buyerId,
                                'name' => is_string(
                                    $buyer['name'] ?? null
                                ) ? $buyer['name'] : '',
                                'email' => is_string(
                                    $buyer['email'] ?? null
                                ) ? $buyer['email'] : '',
                            ],
                        ]
                    );

                    // No reads after this point.

                    $this->preparation->apply(
                        $tx,
                        $prepared,
                        $reservationId,
                        $now
                    );

                    $tx->create(
                        $reservationRef,
                        $reservation
                    );

                    $tx->create(
                        $orderRef,
                        $order
                    );

                    $tx->create(
                        $auditRef,
                        [
                            'schemaVersion' => 1,
                            'result' => 'success',
                            'action' => 'created',
                            'resourceType' => 'orders',
                            'resourceId' => $orderId,
                            'actorId' => $sellerId,
                            'actorRole' => 'seller',
                            'sellerId' => $sellerId,
                            'eventId' => $eventId,
                            'channel' => 'presencial',
                            'source' => 'seat_map',
                            'changedFields' => [
                                'status',
                                'items',
                                'quantity',
                                'channel',
                                'total',
                            ],
                            'createdAt' => $timestamp,
                        ]
                    );

                    return [
                        'code' => 201,
                        'message' => 'Commercial order created.',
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

    private function read(
        Transaction $tx,
        $reference,
        int $code = 404
    ): array {
        $snapshot = $tx->snapshot($reference);

        if (!$snapshot->exists()) {
            throw new DomainException(
                'Resource not available.',
                $code
            );
        }

        $data = $snapshot->data();

        if (!is_array($data)) {
            throw new DomainException(
                'Invalid stored document.',
                409
            );
        }

        return $data;
    }

    private function activeProfile(
        array $profile,
        string $id,
        string $role
    ): bool {
        return ($profile['authSubject'] ?? null) === $id &&
            ($profile['role'] ?? null) === $role &&
            ($profile['status'] ?? null) === 'active';
    }

    private function validId(mixed $value): bool
    {
        return is_string($value) &&
            preg_match(
                '/^[A-Za-z0-9_-]{1,128}$/D',
                $value
            ) === 1;
    }

    private function date(
        mixed $value
    ): ?DateTimeImmutable {
        if ($value instanceof Timestamp) {
            $value = $value->get();
        }

        return $value instanceof DateTimeInterface
            ? DateTimeImmutable::createFromInterface($value)
            : null;
    }

    private function format(
        string $id,
        array $order
    ): array {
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
            'expiresAt' => $this->date(
                $order['expiresAt']
            )?->format(DateTimeInterface::ATOM),
        ];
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