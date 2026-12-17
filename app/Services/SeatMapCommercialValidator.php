<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class SeatMapCommercialValidator
{
    public function __construct(
        private readonly SeatMapAccessAllocationService $allocator,
        private readonly SeatMapSalePeriodValidator $salePeriods
    ) {
    }

    public function validate(
        array $input,
        array $document,
        array $event = []
    ): array {
        $allowed = [
            'revision',
            'mapRevision',
            'mode',
            'prices',
        ];

        if (array_diff(array_keys($input), $allowed)) {
            $this->invalid(
                'configuration',
                'Campos no autorizados.'
            );
        }

        $validated = Validator::make($input, [
            'revision' => [
                'required',
                'integer',
                'min:0',
                'max:2147483646',
            ],
            'mapRevision' => [
                'required',
                'integer',
                'min:1',
                'max:2147483647',
            ],
            'mode' => [
                'required',
                'string',
                'in:zones,numbered,mixed',
            ],
            'prices' => [
                'required',
                'array',
                'min:1',
                'max:100',
            ],
            'prices.*' => [
                'required',
                'array:categoryId,price,description,saleStartAt,saleEndAt',
            ],
            'prices.*.categoryId' => [
                'required',
                'string',
                'max:100',
                'distinct:strict',
            ],
            'prices.*.price' => [
                'required',
                'integer',
                'min:0',
                'max:999999999',
            ],
            'prices.*.saleStartAt' => [
                'nullable',
                'string',
                'max:35',
            ],
            'prices.*.saleEndAt' => [
                'nullable',
                'string',
                'max:35',
            ],
            'prices.*.description' => [
                'nullable',
                'string',
                'max:500',
            ],
        ])->validate();

        $allocation = $this->allocator->calculate($document);

        if (
            !$allocation['allocations'] ||
            $allocation['unassigned']
        ) {
            $this->invalid(
                'document',
                'Todas las zonas comerciales deben tener categoria.'
            );
        }

        $mode = $validated['mode'];

        if (
            $mode === 'zones' &&
            (
                $allocation['general'] <= 0 ||
                $allocation['numbered'] > 0
            )
        ) {
            $this->invalid(
                'mode',
                'El croquis no corresponde al acceso por zonas.'
            );
        }

        if (
            $mode === 'numbered' &&
            (
                $allocation['numbered'] <= 0 ||
                $allocation['general'] > 0
            )
        ) {
            $this->invalid(
                'mode',
                'El croquis no corresponde a asientos numerados.'
            );
        }

        if (
            $mode === 'mixed' &&
            (
                $allocation['general'] <= 0 ||
                $allocation['numbered'] <= 0
            )
        ) {
            $this->invalid(
                'mode',
                'El acceso mixto requiere zonas y asientos.'
            );
        }

        $prices = [];

        foreach ($validated['prices'] as $price) {
            $period = $this->salePeriods->validate(
                $price['saleStartAt'] ?? null,
                $price['saleEndAt'] ?? null,
                $event
            );

            $prices[$price['categoryId']] = [
                'saleStartAt' => $period['saleStartAt'],
                'saleEndAt' => $period['saleEndAt'],
                'price' => (int) $price['price'],
                'description' => trim(
                    $price['description'] ?? ''
                ),
            ];
        }

        $categories = [];

        foreach ($allocation['allocations'] as $category) {
            $id = $category['categoryId'];

            if (!isset($prices[$id])) {
                $this->invalid(
                    'prices',
                    'Falta configurar el precio de una categoria.'
                );
            }

            $categories[] = array_merge(
                $category,
                $prices[$id],
                [
                    'currency' => 'MXN',
                ]
            );

            unset($prices[$id]);
        }

        if ($prices) {
            $this->invalid(
                'prices',
                'Se recibieron categorias ajenas al croquis.'
            );
        }

        return [
            'revision' => (int) $validated['revision'],
            'mapRevision' => (int) $validated['mapRevision'],
            'mode' => $mode,
            'categories' => $categories,
            'capacity' => [
                'total' => $allocation['total'],
                'general' => $allocation['general'],
                'numbered' => $allocation['numbered'],
            ],
            'currency' => 'MXN',
        ];
    }

    private function invalid(
        string $field,
        string $message
    ): never {
        throw ValidationException::withMessages([
            $field => [$message],
        ]);
    }
}