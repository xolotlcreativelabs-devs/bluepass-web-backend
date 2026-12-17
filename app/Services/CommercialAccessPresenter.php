<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;

class CommercialAccessPresenter
{
    public function ticket(array $ticket): array
    {
        if (($ticket['source'] ?? null) !== 'seat_map') {
            return [];
        }

        $revision = $ticket['mapRevision'] ?? null;
        $kind = $ticket['accessKind'] ?? null;

        if (
            ($ticket['schemaVersion'] ?? null) !== 1 ||
            !is_int($revision) ||
            $revision < 1 ||
            !in_array($kind, ['general', 'numbered'], true)
        ) {
            throw new DomainException(
                'Los datos comerciales del boleto son inconsistentes.',
                409
            );
        }

        $seat = $ticket['seat'] ?? null;

        if ($kind === 'general') {
            if ($seat !== null) {
                throw new DomainException(
                    'El acceso general no debe tener asiento asignado.',
                    409
                );
            }

            return [
                'source' => 'seat_map',
                'mapRevision' => $revision,
                'accessKind' => 'general',
                'seat' => null,
            ];
        }

        if (!is_array($seat)) {
            throw new DomainException(
                'El boleto numerado no contiene un asiento valido.',
                409
            );
        }

        $seatId = $seat['seatId'] ?? null;
        $seatKey = $seat['seatKey'] ?? null;
        $elementId = $seat['elementId'] ?? null;
        $sectionName = $seat['sectionName'] ?? null;
        $row = $seat['row'] ?? null;
        $number = $seat['number'] ?? null;
        $label = $seat['label'] ?? null;

        if (
            !is_string($seatId) ||
            preg_match('/\Aseat_[a-f0-9]{64}\z/', $seatId) !== 1 ||
            !is_string($seatKey) ||
            $seatKey === '' ||
            !is_string($elementId) ||
            preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $elementId) !== 1 ||
            !$this->validText($sectionName, 200) ||
            !is_string($row) ||
            preg_match('/\A[A-Z]{1,3}\z/', $row) !== 1 ||
            !is_int($number) ||
            $number < 1 ||
            $number > 40 ||
            !$this->validText($label, 100) ||
            $seatKey !== $elementId . ':' . $row . ':' . $number ||
            $seatId !== 'seat_' . hash('sha256', $seatKey)
        ) {
            throw new DomainException(
                'La identidad del asiento es inconsistente.',
                409
            );
        }

        return [
            'source' => 'seat_map',
            'mapRevision' => $revision,
            'accessKind' => 'numbered',
            'seat' => [
                'seatId' => $seatId,
                'elementId' => $elementId,
                'sectionName' => $sectionName,
                'row' => $row,
                'number' => $number,
                'label' => $label,
            ],
        ];
    }

    public function order(array $order): array
    {
        if (($order['source'] ?? null) !== 'seat_map') {
            return [];
        }

        $revision = $order['mapRevision'] ?? null;
        $quantity = $order['quantity'] ?? null;
        $general = $order['generalQuantity'] ?? null;
        $numbered = $order['numberedQuantity'] ?? null;

        if (
            ($order['schemaVersion'] ?? null) !== 1 ||
            !is_int($revision) ||
            $revision < 1 ||
            !is_int($quantity) ||
            $quantity < 1 ||
            $quantity > 10 ||
            !is_int($general) ||
            $general < 0 ||
            !is_int($numbered) ||
            $numbered < 0 ||
            $general + $numbered !== $quantity
        ) {
            throw new DomainException(
                'Las cantidades comerciales del pedido son inconsistentes.',
                409
            );
        }

        $items = $order['items'] ?? null;

        if (
            !is_array($items) ||
            !array_is_list($items) ||
            $items === [] ||
            count($items) > 10
        ) {
            throw new DomainException(
                'La seleccion comercial del pedido es inconsistente.',
                409
            );
        }

        $generalCount = 0;
        $numberedCount = 0;
        $seenSeats = [];
        $seenTypes = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new DomainException(
                    'El pedido contiene accesos inconsistentes.',
                    409
                );
            }

            $type = $item['ticketTypeId'] ?? null;

            if (
                !is_string($type) ||
                preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $type) !== 1 ||
                isset($seenTypes[$type])
            ) {
                throw new DomainException(
                    'El tipo de acceso comercial es inconsistente.',
                    409
                );
            }

            $seenTypes[$type] = true;

            $access = $this->item($item);

            $generalCount += $access['generalQuantity'];
            $numberedCount += $access['numberedQuantity'];

            foreach ($access['seatIds'] as $seatId) {
                if (isset($seenSeats[$seatId])) {
                    throw new DomainException(
                        'El pedido contiene asientos duplicados.',
                        409
                    );
                }

                $seenSeats[$seatId] = true;
            }
        }

        if (
            $generalCount !== $general ||
            $numberedCount !== $numbered
        ) {
            throw new DomainException(
                'El desglose comercial no coincide con el pedido.',
                409
            );
        }

        return [
            'source' => 'seat_map',
            'mapRevision' => $revision,
            'generalQuantity' => $general,
            'numberedQuantity' => $numbered,
        ];
    }

    public function item(array $item): array
    {
        $quantity = $item['quantity'] ?? null;
        $general = $item['generalQuantity'] ?? null;
        $seats = $item['seatIds'] ?? null;

        if (
            !is_int($quantity) ||
            $quantity < 1 ||
            $quantity > 10 ||
            !is_int($general) ||
            $general < 0 ||
            !is_array($seats) ||
            !array_is_list($seats) ||
            count($seats) > 10 ||
            $general + count($seats) !== $quantity
        ) {
            throw new DomainException(
                'El desglose del acceso es inconsistente.',
                409
            );
        }

        $unique = [];

        foreach ($seats as $seatId) {
            if (
                !is_string($seatId) ||
                preg_match('/\Aseat_[a-f0-9]{64}\z/', $seatId) !== 1 ||
                isset($unique[$seatId])
            ) {
                throw new DomainException(
                    'La seleccion contiene asientos inconsistentes.',
                    409
                );
            }

            $unique[$seatId] = true;
        }

        return [
            'generalQuantity' => $general,
            'numberedQuantity' => count($seats),
            'seatIds' => $seats,
        ];
    }

    public function validateTicketOrder(
        array $ticket,
        array $order
    ): void {
        $ticketAccess = $this->ticket($ticket);
        $orderAccess = $this->order($order);

        if ($ticketAccess === [] && $orderAccess === []) {
            return;
        }

        if (
            $ticketAccess === [] ||
            $orderAccess === [] ||
            $ticketAccess['mapRevision'] !== $orderAccess['mapRevision']
        ) {
            throw new DomainException(
                'El boleto no corresponde al inventario del pedido.',
                409
            );
        }

        $typeId = $ticket['ticketTypeId'] ?? null;
        $position = $ticket['position'] ?? null;

        if (!is_int($position) || $position < 1) {
            throw new DomainException(
                'La posicion del boleto es inconsistente.',
                409
            );
        }

        $items = $order['items'];

        usort(
            $items,
            static fn (array $a, array $b): int =>
                strcmp($a['ticketTypeId'], $b['ticketTypeId'])
        );

        // BLUEPASS_ISSUANCE_POSITION_ALIGNMENT

        // Match SeatMapSaleService: numbered seats first,
        // followed by general admission for each ticket type.

        $expected = [];

        foreach ($items as $item) {

            $access = $this->item($item);

            $seats = $access['seatIds'];

            sort($seats, SORT_STRING);

            foreach ($seats as $seatId) {
                $expected[] = [
                    'ticketTypeId' => $item['ticketTypeId'],
                    'accessKind' => 'numbered',
                    'seatId' => $seatId,
                ];
            }

            for ($i = 0; $i < $access['generalQuantity']; $i++) {
                $expected[] = [
                    'ticketTypeId' => $item['ticketTypeId'],
                    'accessKind' => 'general',
                    'seatId' => null,
                ];
            }
        }

        $current = $expected[$position - 1] ?? null;

        if (
            $current === null ||
            $current['ticketTypeId'] !== $typeId ||
            $current['accessKind'] !== $ticketAccess['accessKind'] ||
            $current['seatId'] !== ($ticketAccess['seat']['seatId'] ?? null)
        ) {
            throw new DomainException(
                'La asignacion del boleto no coincide con el pedido.',
                409
            );
        }
    }

    private function validText(
        mixed $value,
        int $maximum
    ): bool {
        return is_string($value) &&
            trim($value) !== '' &&
            mb_strlen($value) <= $maximum &&
            preg_match('/[\x00-\x1F\x7F]/', $value) !== 1;
    }
}