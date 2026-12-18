<?php

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use InvalidArgumentException;

class PresentialOrderService
{
    public function __construct(
        private FirestoreTransactionService $transactions,
        private OrderAmountCalculator $calculator,
        private ReservationItems $reservationItems
    ) {
    }

    public function create(
        FirestoreClient $firestore,
        string $sellerId,
        string $eventId,
        string $idempotencyKey,
        array $input
    ): array {
        if (!PresentialSalesEnvironment::isEnabled()) {
            return $this->failure(
                503,
                'Las ventas presenciales no estan habilitadas.'
            );
        }

        if (
            !$this->validId($sellerId) ||
            !$this->validId($eventId) ||
            !preg_match(
                '/\A[A-Za-z0-9_-]{8,128}\z/',
                $idempotencyKey
            )
        ) {
            return $this->failure(422, 'Identificadores invalidos.');
        }

        // BLUEPASS_COMMERCIAL_PRESENTIAL_DISPATCH

        if (array_key_exists('mapRevision', $input)) {
            return app(
                SeatMapPresentialOrderService::class
            )->create(
                $firestore,
                $sellerId,
                $eventId,
                $idempotencyKey,
                $input
            );
        }

        $buyerService = new PresentialBuyerService();

        try {
            $buyerInput = $buyerService->normalize($input);
        } catch (InvalidArgumentException $exception) {
            return $this->failure(422, $exception->getMessage());
        }

        $buyerMode = $buyerInput['mode'];

        // Las nuevas modalidades permanecen en pruebas
        // hasta completar los mecanismos de entrega.
        if (
            $buyerMode !== PresentialBuyerService::REGISTERED &&
            !PresentialSalesEnvironment::guestSalesEnabled()
        ) {
            return $this->failure(
                503,
                'La modalidad de comprador aun no esta habilitada.'
            );
        }

        $buyerId = $buyerInput['id'];
        $buyerFingerprint = $buyerService->fingerprint($buyerInput);
        $rawItems = $input['items'] ?? null;

        if (
            !is_array($rawItems) ||
            !array_is_list($rawItems) ||
            count($rawItems) < 1 ||
            count($rawItems) > 10
        ) {
            return $this->failure(422, 'Seleccion invalida.');
        }

        $quantity = 0;

        foreach ($rawItems as $item) {
            if (
                !is_array($item) ||
                array_diff(
                    array_keys($item),
                    ['ticketTypeId', 'quantity']
                ) !== [] ||
                !$this->validId($item['ticketTypeId'] ?? null) ||
                !is_int($item['quantity'] ?? null) ||
                $item['quantity'] < 1 ||
                $item['quantity'] > 10
            ) {
                return $this->failure(422, 'Boletos invalidos.');
            }

            $quantity += $item['quantity'];
        }

        try {
            $items = $this->reservationItems->fromReservation([
                'items' => $rawItems,
                'quantity' => $quantity,
            ]);
        } catch (InvalidArgumentException) {
            return $this->failure(422, 'Seleccion invalida.');
        }

        // Separar las claves de pedidos presenciales y en linea.
        $orderId = hash(
            'sha256',
            'presencial:' . $sellerId . ':' . $idempotencyKey
        );

        $reservationId = hash(
            'sha256',
            'reservation:' . $orderId
        );

        $sellerDocument = $firestore
            ->collection('users')
            ->document($sellerId);

        if ($buyerMode !== PresentialBuyerService::REGISTERED) {
            $buyerId = $buyerService->internalId($orderId);
        }

        $buyerDocument = $buyerMode === PresentialBuyerService::REGISTERED
            ? $firestore->collection('users')->document($buyerId)
            : null;

        $eventDocument = $firestore
            ->collection('events')
            ->document($eventId);

        $orderDocument = $firestore
            ->collection('orders')
            ->document($orderId);

        $reservationDocument = $eventDocument
            ->collection('reservations')
            ->document($reservationId);

        $auditDocument = $firestore
            ->collection('audit_logs')
            ->document(hash('sha256', 'presential-created:' . $orderId));

        return $this->transactions->run(
            $firestore,
            function (Transaction $transaction) use (
                $sellerDocument,
                $buyerDocument,
                $eventDocument,
                $orderDocument,
                $reservationDocument,
                $auditDocument,
                $sellerId,
                $buyerId,
                $buyerMode,
                $buyerInput,
                $buyerFingerprint,
                $buyerService,
                $eventId,
                $orderId,
                $reservationId,
                $idempotencyKey,
                $items,
                $quantity
            ): array {
                $sellerSnapshot = $transaction->snapshot($sellerDocument);
                $buyerSnapshot = $buyerDocument !== null
                    ? $transaction->snapshot($buyerDocument)
                    : null;
                $eventSnapshot = $transaction->snapshot($eventDocument);
                $orderSnapshot = $transaction->snapshot($orderDocument);
                $reservationSnapshot = $transaction->snapshot(
                    $reservationDocument
                );
                $auditSnapshot = $transaction->snapshot($auditDocument);

                $seller = $sellerSnapshot->exists()
                    ? $sellerSnapshot->data()
                    : null;

                if (!$this->activeProfile($seller, $sellerId, 'seller')) {
                    return $this->failure(403, 'Vendedor no autorizado.');
                }

                $event = $eventSnapshot->exists()
                    ? $eventSnapshot->data()
                    : null;

                if (
                    !is_array($event) ||
                    ($event['sellerId'] ?? null) !== $sellerId
                ) {
                    return $this->failure(404, 'El evento no existe.');
                }

                // Comprobar los permisos de venta presencial.
                if (!PresentialPaymentService::sellerAllowed($seller)) {
                    return $this->failure(
                        403,
                        'El vendedor no tiene permiso para realizar ventas presenciales.'
                    );
                }

                $settings = PresentialPaymentService::eventSettings(
                    $event
                );

                if (
                    !$settings['enabled'] ||
                    (!$settings['cash'] && !$settings['externalTerminal'])
                ) {
                    return $this->failure(
                        409,
                        'Las ventas presenciales no estan habilitadas.'
                    );
                }

                if ($buyerMode === PresentialBuyerService::REGISTERED) {
                    $buyer = $buyerSnapshot !== null && $buyerSnapshot->exists()
                        ? $buyerSnapshot->data()
                        : null;

                    if (!$this->activeProfile($buyer, $buyerId, 'customer')) {
                        return $this->failure(409, 'Comprador no disponible.');
                    }
                } else {
                    $buyer = $buyerService->unassignedBuyer(
                        $buyerInput,
                        $orderId
                    );
                }

                $now = new DateTimeImmutable();

                // Una solicitud repetida no reserva nuevamente.
                if ($orderSnapshot->exists()) {
                    $order = $orderSnapshot->data();

                    // BLUEPASS_LEGACY_PRESENTIAL_SOURCE_GUARD

                    if (($order['source'] ?? null) === 'seat_map') {
                        return $this->failure(
                            409,
                            'Commercial order requires seat selection.'
                        );
                    }

                    if (
                        !is_array($order) ||
                        ($order['sellerId'] ?? null) !== $sellerId ||
                        ($order['eventId'] ?? null) !== $eventId ||
                        ($order['userId'] ?? null) !== $buyerId ||
                        ($order['buyerMode'] ?? 'registered') !== $buyerMode ||
                        (
                            array_key_exists('buyerFingerprint', $order) &&
                            ($order['buyerFingerprint'] ?? null) !== $buyerFingerprint
                        ) ||
                        (
                            $buyerMode !== PresentialBuyerService::REGISTERED &&
                            (
                                ($order['buyerFingerprint'] ?? null) !== $buyerFingerprint ||
                                !$buyerService->validUnassignedOrder($order, $orderId)
                            )
                        ) ||
                        ($order['channel'] ?? null) !== 'presencial' ||
                        ($order['idempotencyKey'] ?? null) !== $idempotencyKey ||
                        ($order['reservationId'] ?? null) !== $reservationId
                    ) {
                        return $this->failure(
                            409,
                            'La clave corresponde a otra operacion.'
                        );
                    }

                    try {
                        $existingItems = $this->reservationItems
                            ->fromReservation($order);
                    } catch (InvalidArgumentException) {
                        return $this->failure(409, 'Pedido inconsistente.');
                    }

                    if ($existingItems !== $items) {
                        return $this->failure(
                            409,
                            'La clave corresponde a otra seleccion.'
                        );
                    }

                    $reservation = $reservationSnapshot->exists()
                        ? $reservationSnapshot->data()
                        : null;

                    $expiresAt = $this->readTimestamp(
                        $order['expiresAt'] ?? null
                    );

                    if (
                        ($order['status'] ?? null) !== 'pending' ||
                        $expiresAt === null ||
                        $now >= $expiresAt ||
                        !is_array($reservation) ||
                        ($reservation['status'] ?? null) !== 'active' ||
                        ($reservation['orderId'] ?? null) !== $orderId ||
                        ($reservation['eventId'] ?? null) !== $eventId ||
                        ($reservation['userId'] ?? null) !== $buyerId ||
                        !$auditSnapshot->exists()
                    ) {
                        return $this->failure(
                            409,
                            'El pedido ya no esta disponible.'
                        );
                    }

                    try {
                        $reservedItems = $this->reservationItems
                            ->fromReservation($reservation);
                    } catch (InvalidArgumentException) {
                        return $this->failure(409, 'Reserva inconsistente.');
                    }

                    if (
                        $reservedItems !== $items ||
                        $this->readTimestamp(
                            $reservation['expiresAt'] ?? null
                        ) != $expiresAt
                    ) {
                        return $this->failure(409, 'Reserva inconsistente.');
                    }

                    return [
                        'code' => 200,
                        'message' => 'El pedido ya fue registrado.',
                        'idempotent' => true,
                        'order' => $this->formatOrder($orderId, $order),
                    ];
                }

                if ($reservationSnapshot->exists() || $auditSnapshot->exists()) {
                    return $this->failure(
                        409,
                        'Existen registros inconsistentes.'
                    );
                }

                $eventStart = $this->readTimestamp(
                    $event['date'] ?? null
                );

                if (
                    ($event['status'] ?? null) !== 'published' ||
                    $eventStart === null ||
                    $now >= $eventStart
                ) {
                    return $this->failure(
                        409,
                        'El evento no esta disponible para venta.'
                    );
                }

                $expiresAt = $now->modify('+10 minutes');

                if ($eventStart < $expiresAt) {
                    $expiresAt = $eventStart;
                }

                $pricedItems = [];
                $inventoryUpdates = [];

                // Consultar todas las categorias antes de escribir.
                foreach ($items as $item) {
                    $typeId = $item['ticketTypeId'];

                    $document = $eventDocument
                        ->collection('ticketTypes')
                        ->document($typeId);

                    $snapshot = $transaction->snapshot($document);

                    if (!$snapshot->exists()) {
                        return $this->failure(
                            404,
                            'El tipo de boleto no existe.'
                        );
                    }

                    $ticket = $snapshot->data();

                    if (
                        !is_array($ticket) ||
                        ($ticket['status'] ?? null) !== 'active'
                    ) {
                        return $this->failure(
                            409,
                            'Tipo de boleto no disponible.'
                        );
                    }

                    // BLUEPASS_NUMBERED_PRESENTIAL_LOCK

                    if (($ticket['source'] ?? null) === 'seat_map') {
                        return $this->failure(
                            409,
                            'Este boleto requiere seleccionar los accesos desde el croquis.'
                        );
                    }

                    $saleStart = $this->readTimestamp(
                        $ticket['saleStartAt'] ?? null
                    );

                    $saleEnd = $this->readTimestamp(
                        $ticket['saleEndAt'] ?? null
                    );

                    if (
                        $saleStart === null ||
                        $saleEnd === null ||
                        $saleStart >= $saleEnd ||
                        $now < $saleStart ||
                        $now >= $saleEnd
                    ) {
                        return $this->failure(
                            409,
                            'Tipo de boleto fuera del periodo de venta.'
                        );
                    }

                    if ($saleEnd < $expiresAt) {
                        $expiresAt = $saleEnd;
                    }

                    $capacity = $ticket['capacity'] ?? null;
                    $sold = $ticket['sold'] ?? null;
                    $reserved = array_key_exists('reserved', $ticket)
                        ? $ticket['reserved']
                        : 0;

                    $price = $ticket['price'] ?? null;

                    if (
                        !is_int($capacity) ||
                        !is_int($sold) ||
                        !is_int($reserved) ||
                        !is_int($price) ||
                        $capacity < 1 ||
                        $sold < 0 ||
                        $reserved < 0 ||
                        $price < 0 ||
                        $price > 10000000 ||
                        $sold > $capacity ||
                        $reserved > $capacity - $sold
                    ) {
                        return $this->failure(
                            409,
                            'Inventario o precio inconsistente.'
                        );
                    }

                    if ($item['quantity'] > $capacity - $sold - $reserved) {
                        return [
                            'code' => 409,
                            'message' => 'Boletos insuficientes.',
                            'errorCode' => 'SELECTION_REJECTED',
                            'ticketTypeId' => $typeId,
                            'available' => $capacity - $sold - $reserved,
                        ];
                    }

                    $pricedItems[] = [
                        'ticketTypeId' => $typeId,
                        'quantity' => $item['quantity'],
                        'unitPrice' => $price,
                        'currency' => 'MXN',
                    ];

                    $inventoryUpdates[] = [
                        'document' => $document,
                        'reserved' => $reserved + $item['quantity'],
                    ];
                }

                $amounts = $this->calculator->calculateItems($pricedItems);
                $timestamp = new Timestamp($now);
                $expiration = new Timestamp($expiresAt);

                $reservation = [
                    'eventId' => $eventId,
                    'userId' => $buyerId,
                    'sellerId' => $sellerId,
                    'channel' => 'presencial',
                    'orderId' => $orderId,
                    'items' => $pricedItems,
                    'quantity' => $quantity,
                    'currency' => 'MXN',
                    'status' => 'active',
                    'createdAt' => $timestamp,
                    'updatedAt' => $timestamp,
                    'expiresAt' => $expiration,
                ];

                $order = [
                    'userId' => $buyerId,
                    'eventId' => $eventId,
                    'sellerId' => $sellerId,
                    'createdBy' => $sellerId,
                    'channel' => 'presencial',
                    'idempotencyKey' => $idempotencyKey,
                    'reservationId' => $reservationId,
                    'items' => $amounts['items'],
                    'quantity' => $amounts['quantity'],
                    'currency' => $amounts['currency'],
                    'subtotal' => $amounts['subtotal'],
                    'fees' => $amounts['fees'],
                    'total' => $amounts['total'],
                    'status' => 'pending',
                    'buyer' => [
                        'id' => $buyerId,
                        'name' => is_string($buyer['name'] ?? null)
                            ? $buyer['name']
                            : '',
                        'email' => is_string($buyer['email'] ?? null)
                            ? $buyer['email']
                            : '',
                    ],
                    'createdAt' => $timestamp,
                    'updatedAt' => $timestamp,
                    'expiresAt' => $expiration,
                ];

                if ($buyerMode !== PresentialBuyerService::REGISTERED) {
                    $order['buyerMode'] = $buyerMode;
                    $order['buyerFingerprint'] = $buyerFingerprint;
                    $order['claimedAt'] = null;
                    $reservation['buyerMode'] = $buyerMode;

                    if ($buyerMode === PresentialBuyerService::GUEST) {
                        $order['guestEmailNormalized'] = $buyer['email'];
                    }
                }

                // Guardar pedido, reserva, inventario y auditoria juntos.
                $transaction->create($orderDocument, $order);
                $transaction->create($reservationDocument, $reservation);

                foreach ($inventoryUpdates as $update) {
                    $transaction->update(
                        $update['document'],
                        [
                            [
                                'path' => 'reserved',
                                'value' => $update['reserved'],
                            ],
                            [
                                'path' => 'updatedAt',
                                'value' => $timestamp,
                            ],
                        ]
                    );
                }

                $transaction->create($auditDocument, [
                    'action' => 'created',
                    'result' => 'success',
                    'schemaVersion' => 1,
                    'resourceType' => 'orders',
                    'resourceId' => $orderId,
                    'actorId' => $sellerId,
                    'actorRole' => 'seller',
                    'eventId' => $eventId,
                    'sellerId' => $sellerId,
                    'channel' => 'presencial',
                    'changedFields' => [
                        'status',
                        'items',
                        'quantity',
                        'channel',
                        'total',
                    ],
                    'createdAt' => $timestamp,
                ]);

                return [
                    'code' => 201,
                    'message' => 'Pedido presencial registrado.',
                    'idempotent' => false,
                    'order' => $this->formatOrder($orderId, $order),
                ];
            }
        );
    }

    private function activeProfile(
        mixed $profile,
        string $id,
        string $role
    ): bool {
        return is_array($profile) &&
            ($profile['authSubject'] ?? null) === $id &&
            ($profile['role'] ?? null) === $role &&
            ($profile['status'] ?? null) === 'active';
    }

    private function validId(mixed $value): bool
    {
        return is_string($value) &&
            preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $value) === 1;
    }

    private function readTimestamp(mixed $value): ?DateTimeImmutable
    {
        if ($value instanceof Timestamp) {
            $value = $value->get();
        }

        return $value instanceof DateTimeInterface
            ? DateTimeImmutable::createFromInterface($value)
            : null;
    }

    private function formatOrder(string $id, array $order): array
    {
        return [
            'id' => $id,
            'eventId' => $order['eventId'],
            'sellerId' => $order['sellerId'],
            'channel' => $order['channel'],
            'reservationId' => $order['reservationId'],
            'items' => $order['items'],
            'quantity' => $order['quantity'],
            'currency' => $order['currency'],
            'subtotal' => $order['subtotal'],
            'fees' => $order['fees'],
            'total' => $order['total'],
            'status' => $order['status'],
            'expiresAt' => $this->readTimestamp($order['expiresAt'])
                ?->format(DateTimeInterface::ATOM),
        ];
    }

    private function failure(int $code, string $message): array
    {
        return [
            'code' => $code,
            'message' => $message,
        ];
    }
}
