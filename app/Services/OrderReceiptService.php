<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeInterface;
use DomainException;
use Google\Cloud\Core\Timestamp;

class OrderReceiptService
{
    public function build(
        string $orderId,
        array $order,
        mixed $verifiedEmail = null
    ): array {
        if (($order['status'] ?? null) !== 'paid') {
            throw new DomainException(
                'El comprobante no esta disponible porque el pedido no esta pagado.',
                409
            );
        }

        if (!$this->validAmounts($order)) {
            throw new DomainException(
                'El comprobante no esta disponible por una inconsistencia en el pedido.',
                409
            );
        }

        $paidAt = $this->formatTimestamp(
            $order['paidAt'] ?? null
        );

        if ($paidAt === null) {
            throw new DomainException(
                'El comprobante no tiene una fecha de pago valida.',
                409
            );
        }

        $buyer = $order['buyer'] ?? [];

        if (!is_array($buyer)) {
            $buyer = [];
        }

        // Preserve historical buyer information.
        $buyerEmail = is_string($buyer['email'] ?? null)
            ? $buyer['email']
            : '';

        // Recover missing email only for the authenticated
        // owner of an online order.
        if (
            trim($buyerEmail) === '' &&
            ($order['channel'] ?? null) === 'online' &&
            is_string($order['userId'] ?? null) &&
            $order['userId'] !== '' &&
            ($buyer['id'] ?? null) === $order['userId'] &&
            is_string($verifiedEmail) &&
            strlen(trim($verifiedEmail)) <= 254 &&
            filter_var(
                trim($verifiedEmail),
                FILTER_VALIDATE_EMAIL
            ) !== false
        ) {
            $buyerEmail = trim($verifiedEmail);
        }

        // BLUEPASS_COMMERCIAL_RECEIPT

        return [
            ...app(
                CommercialAccessPresenter::class
            )->order($order),

            'orderId' => $orderId,
            'eventId' => $order['eventId'] ?? null,
            'sellerId' => $order['sellerId'] ?? null,
            'channel' => $order['channel'] ?? null,
            'status' => 'paid',

            'buyer' => [
                'name' => is_string($buyer['name'] ?? null)
                    ? $buyer['name']
                    : '',

                'email' => $buyerEmail,
            ],

            'items' => $this->formatItems($order),
            'quantity' => $order['quantity'],
            'currency' => $order['currency'],
            'subtotal' => $order['subtotal'],
            'fees' => $order['fees'],
            'total' => $order['total'],

            'createdAt' => $this->formatTimestamp(
                $order['createdAt'] ?? null
            ),

            'paidAt' => $paidAt,
        ];
    }

    private function validAmounts(array $order): bool
    {
        $quantity = $order['quantity'] ?? null;
        $subtotal = $order['subtotal'] ?? null;
        $fees = $order['fees'] ?? null;
        $total = $order['total'] ?? null;
        $currency = $order['currency'] ?? null;
        $items = $order['items'] ?? null;

        if (
            !is_int($quantity) ||
            $quantity < 1 ||
            $quantity > 10 ||
            !is_int($subtotal) ||
            $subtotal < 0 ||
            !is_int($fees) ||
            $fees < 0 ||
            !is_int($total) ||
            $total < 0 ||
            $currency !== 'MXN' ||
            !is_array($items) ||
            $items === []
        ) {
            return false;
        }

        if (
            $subtotal > PHP_INT_MAX - $fees ||
            $subtotal + $fees !== $total
        ) {
            return false;
        }

        $calculatedQuantity = 0;
        $calculatedSubtotal = 0;

        foreach ($items as $item) {
            if (!is_array($item)) {
                return false;
            }

            $itemQuantity = $item['quantity'] ?? null;
            $unitPrice = $item['unitPrice'] ?? null;
            $itemSubtotal = $item['subtotal'] ?? null;
            $ticketTypeId = $item['ticketTypeId'] ?? null;

            if (
                !is_string($ticketTypeId) ||
                $ticketTypeId === '' ||
                !is_int($itemQuantity) ||
                $itemQuantity < 1 ||
                $itemQuantity > 10 ||
                !is_int($unitPrice) ||
                $unitPrice < 0 ||
                $unitPrice > 100000000 ||
                !is_int($itemSubtotal) ||
                $itemSubtotal < 0 ||
                $itemSubtotal !== $itemQuantity * $unitPrice
            ) {
                return false;
            }

            $calculatedQuantity += $itemQuantity;
            $calculatedSubtotal += $itemSubtotal;

            if (
                $calculatedQuantity > $quantity ||
                $calculatedSubtotal > $subtotal
            ) {
                return false;
            }
        }

        return $calculatedQuantity === $quantity &&
            $calculatedSubtotal === $subtotal;
    }

    private function formatItems(array $order): array
    {
        $items = [];

        foreach ($order['items'] as $item) {
            $items[] = [
                ...(
                    ($order['source'] ?? null) === 'seat_map'
                        ? app(CommercialAccessPresenter::class)->item($item)
                        : []
                ),

                'ticketTypeId' => $item['ticketTypeId'],
                'quantity' => $item['quantity'],
                'unitPrice' => $item['unitPrice'],
                'subtotal' => $item['subtotal'],
            ];
        }

        return $items;
    }

    private function formatTimestamp(mixed $value): ?string
    {
        if ($value instanceof Timestamp) {
            $value = $value->get();
        }

        return $value instanceof DateTimeInterface
            ? $value->format(DateTimeInterface::ATOM)
            : null;
    }
}