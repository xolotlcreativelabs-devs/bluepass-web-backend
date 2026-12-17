<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Google\Cloud\Core\Timestamp;
use Illuminate\Validation\ValidationException;
use Throwable;

final class SeatMapSalePeriodValidator
{
    public function validate(
        ?string $start,
        ?string $end,
        array $event
    ): array {
        // Se permite guardar precios sin fechas mientras
        // la configuracion permanezca como borrador.

        if (
            ($start === null || $start === '') &&
            ($end === null || $end === '')
        ) {
            return [
                'saleStartAt' => null,
                'saleEndAt' => null,
            ];
        }

        if (
            $start === null ||
            $start === '' ||
            $end === null ||
            $end === ''
        ) {
            $this->invalid(
                'Debes indicar el inicio y fin de venta.'
            );
        }

        $timezone = $event['timezone'] ?? null;

        if (
            !is_string($timezone) ||
            $timezone === ''
        ) {
            $this->invalid(
                'El evento requiere una zona horaria valida.'
            );
        }

        try {
            $zone = new DateTimeZone($timezone);
        } catch (Throwable) {
            $this->invalid(
                'Zona horaria del evento invalida.'
            );
        }

        $startDate = $this->parse($start);

        $endDate = $this->parse($end);

        if (
            $startDate->getOffset() !==
                $zone->getOffset($startDate) ||
            $endDate->getOffset() !==
                $zone->getOffset($endDate)
        ) {
            $this->invalid(
                'Las fechas deben corresponder a la zona horaria del evento.'
            );
        }

        if ($startDate >= $endDate) {
            $this->invalid(
                'El fin de venta debe ser posterior al inicio.'
            );
        }

        $eventDate = $this->eventDate(
            $event['date'] ?? null
        );

        if ($eventDate === null) {
            $this->invalid(
                'El evento requiere una fecha de inicio valida.'
            );
        }

        if ($endDate > $eventDate) {
            $this->invalid(
                'La venta no puede terminar despues del inicio del evento.'
            );
        }

        $now = new DateTimeImmutable();

        if ($endDate <= $now) {
            $this->invalid(
                'El periodo de venta ya termino.'
            );
        }

        return [
            'saleStartAt' => $startDate->format(DATE_ATOM),

            'saleEndAt' => $endDate->format(DATE_ATOM),
        ];
    }

    private function parse(
        string $value
    ): DateTimeImmutable {
        if (!preg_match(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/D',
            $value
        )) {
            $this->invalid(
                'Formato de fecha invalido.'
            );
        }

        $date = DateTimeImmutable::createFromFormat(
            '!Y-m-d\TH:i:sP',
            $value
        );

        $errors = DateTimeImmutable::getLastErrors();

        if (
            !$date ||
            (
                is_array($errors) &&
                (
                    $errors['warning_count'] > 0 ||
                    $errors['error_count'] > 0
                )
            ) ||
            $date->format(DATE_ATOM) !== $value
        ) {
            $this->invalid(
                'Fecha de venta invalida.'
            );
        }

        return $date;
    }

    private function eventDate(
        mixed $value
    ): ?DateTimeImmutable {
        if ($value instanceof Timestamp) {
            return DateTimeImmutable::createFromInterface(
                $value->get()
            );
        }

        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface(
                $value
            );
        }

        if (
            !is_string($value) ||
            trim($value) === ''
        ) {
            return null;
        }

        try {
            return new DateTimeImmutable($value);
        } catch (Throwable) {
            return null;
        }
    }

    private function invalid(
        string $message
    ): never {
        throw ValidationException::withMessages([
            'salePeriod' => [$message],
        ]);
    }
}