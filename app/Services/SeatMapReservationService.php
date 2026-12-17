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

final class SeatMapReservationService
{
    public function __construct(
        private readonly FirestoreTransactionService $transactions,
        private readonly SeatReservationValidator $validator
    ) {
    }

    public function create(
        FirestoreClient $firestore,
        string $uid,
        string $eventId,
        string $idempotencyKey,
        array $input
    ): array {
        if (
            !$this->validId($uid) ||
            !$this->validId($eventId) ||
            !preg_match(
                '/^[A-Za-z0-9_-]{8,128}$/D',
                $idempotencyKey
            )
        ) {
            return $this->failure(422, 'Invalid identifiers.');
        }

        if (
            array_diff(
                array_keys($input),
                ['mapRevision', 'items']
            ) !== [] ||
            !is_int($input['mapRevision'] ?? null) ||
            $input['mapRevision'] < 1 ||
            $input['mapRevision'] > 2147483647
        ) {
            return $this->failure(422, 'Invalid reservation.');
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

        $revision = $input['mapRevision'];

        $reservationId = hash(
            'sha256',
            'seat-map:' . $uid . ':' . $idempotencyKey
        );

        $fingerprint = hash(
            'sha256',
            json_encode(
                [
                    $eventId,
                    $revision,
                    $selection['items'],
                ],
                JSON_THROW_ON_ERROR
            )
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

        try {
            return $this->transactions->run(
                $firestore,
                function (Transaction $tx) use (
                    $eventRef,
                    $reservationRef,
                    $userRef,
                    $reservationId,
                    $eventId,
                    $uid,
                    $selection,
                    $revision,
                    $fingerprint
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
                        ($manifest['sellerId'] ?? null) !==
                            ($event['sellerId'] ?? null) ||
                        ($manifest['mapRevision'] ?? null) !== $revision ||
                        ($manifest['seatsGenerated'] ?? null) !== true ||
                        ($manifest['salesEnabled'] ?? null) !== true ||
                        ($manifest['status'] ?? null) !== 'published'
                    ) {
                        return $this->failure(
                            409,
                            'Commercial sales are not enabled.'
                        );
                    }

                    $publishedMap = $tx->snapshot(
                        $eventRef
                            ->collection('seatMaps')
                            ->document('published')
                    );

                    if (
                        !$publishedMap->exists() ||
                        ($publishedMap->data()['eventId'] ?? null) !== $eventId ||
                        ($publishedMap->data()['sellerId'] ?? null) !==
                            ($event['sellerId'] ?? null) ||
                        ($publishedMap->data()['revision'] ?? null) !== $revision ||
                        ($publishedMap->data()['status'] ?? null) !== 'published'
                    ) {
                        return $this->failure(
                            409,
                            'Published seat map is not valid.'
                        );
                    }

                    $now = new DateTimeImmutable();

                    $eventStart = $this->readDate(
                        $event['date'] ?? null
                    );

                    if (
                        $eventStart === null ||
                        $now >= $eventStart
                    ) {
                        return $this->failure(
                            409,
                            'Event sales have ended.'
                        );
                    }

                    $existing = $tx->snapshot(
                        $reservationRef
                    );

                    if ($existing->exists()) {
                        $reservation = $existing->data();

                        $expiration = $this->readDate(
                            $reservation['expiresAt'] ?? null
                        );

                        if (
                            ($reservation['userId'] ?? null) !== $uid ||
                            ($reservation['eventId'] ?? null) !== $eventId ||
                            ($reservation['selectionFingerprint'] ?? null) !== $fingerprint ||
                            ($reservation['status'] ?? null) !== 'active' ||
                            $expiration === null ||
                            $now >= $expiration
                        ) {
                            return $this->failure(
                                409,
                                'Reservation cannot be reused.'
                            );
                        }

                        return [
                            'code' => 200,
                            'idempotent' => true,
                            'reservation' => $this->format(
                                $reservationId,
                                $reservation
                            ),
                        ];
                    }

                    // BLUEPASS_SHARED_COMMERCIAL_PREPARATION

                    $preparation = app(
                        SeatMapReservationPreparationService::class
                    );

                    $prepared = $preparation->prepare(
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

                    $pricedItems = $prepared['pricedItems'];
                    $expiresAt = $prepared['expiresAt'];

                    $timestamp = new Timestamp($now);

                    $reservation = [
                        'schemaVersion' => 1,
                        'source' => 'seat_map',
                        'eventId' => $eventId,
                        'sellerId' => $event['sellerId'],
                        'userId' => $uid,
                        'mapRevision' => $revision,
                        'selectionFingerprint' => $fingerprint,
                        'items' => $pricedItems,
                        'quantity' => $selection['quantity'],
                        'generalQuantity' =>
                            $selection['generalQuantity'],
                        'numberedQuantity' =>
                            $selection['numberedQuantity'],
                        'currency' => 'MXN',
                        'status' => 'active',
                        'orderId' => null,
                        'createdAt' => $timestamp,
                        'updatedAt' => $timestamp,
                        'expiresAt' => new Timestamp($expiresAt),
                    ];

                    // All required reads are complete.

                    $preparation->apply(
                        $tx,
                        $prepared,
                        $reservationId,
                        $now
                    );

                    $tx->create(
                        $reservationRef,
                        $reservation
                    );

                    return [
                        'code' => 201,
                        'idempotent' => false,
                        'reservation' => $this->format(
                            $reservationId,
                            $reservation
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
        string $reservationId,
        array $reservation
    ): array {
        return [
            'id' => $reservationId,
            'source' => 'seat_map',
            'eventId' => $reservation['eventId'],
            'mapRevision' => $reservation['mapRevision'],
            'items' => $reservation['items'],
            'quantity' => $reservation['quantity'],
            'generalQuantity' =>
                $reservation['generalQuantity'],
            'numberedQuantity' =>
                $reservation['numberedQuantity'],
            'currency' => $reservation['currency'],
            'status' => $reservation['status'],
            'expiresAt' => $this->readDate(
                $reservation['expiresAt']
            )?->format(DateTimeInterface::ATOM),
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

    private function readDate(
        mixed $value
    ): ?DateTimeImmutable {
        if ($value instanceof Timestamp) {
            $value = $value->get();
        }

        return $value instanceof DateTimeInterface
            ? DateTimeImmutable::createFromInterface($value)
            : null;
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