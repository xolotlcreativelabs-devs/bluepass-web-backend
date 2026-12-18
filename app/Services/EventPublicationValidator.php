<?php

namespace App\Services;

use Google\Cloud\Firestore\DocumentReference;
use Google\Cloud\Firestore\Transaction;

class EventPublicationValidator
{
    /**
     * Validar la información necesaria para publicar un evento.
     */
    public function validate(
        Transaction $transaction,
        DocumentReference $document,
        array $event
    ): array {
        $errors = [];

        // BLUEPASS_PUBLICATION_INVENTORY_PROTECTION

        $inventory = $transaction->snapshot(
            $document
                ->collection('accessInventory')
                ->document('current')
        );

        $setup = $transaction->snapshot(
            $document
                ->collection('setup')
                ->document('draft')
        );

        $configuration = $transaction->snapshot(
            $document
                ->collection('accessConfigurations')
                ->document('draft')
        );

        $mode = $setup->exists()
            ? ($setup->data()['mode'] ?? null)
            : null;

        if (
            $inventory->exists() ||
            in_array(
                $mode,
                ['zones', 'numbered', 'mixed'],
                true
            ) ||
            (!$setup->exists() && $configuration->exists())
        ) {
            return [
                'valid' => false,
                'errors' => [
                    'accessInventory' => [
                        'El evento necesita completar la habilitacion comercial.',
                    ],
                ],
            ];
        }

        $fields = [
            'name' => [3, 150],
            'description' => [10, 5000],
            'category' => [2, 80],
            'venue' => [3, 250],
        ];

        foreach ($fields as $field => [$min, $max]) {
            $value = $event[$field] ?? null;

            if (
                !is_string($value) ||
                mb_strlen(trim($value)) < $min ||
                mb_strlen(trim($value)) > $max
            ) {
                $errors[$field] = [
                    'El campo es obligatorio y debe contener información válida.',
                ];
            }
        }

        $imageUrl = $event['imageUrl'] ?? null;

        if (
            !is_string($imageUrl) ||
            trim($imageUrl) === ''
        ) {
            $errors['imageUrl'] = [
                'El evento necesita una portada para publicarse.',
            ];
        }

        if ($errors !== []) {
            return [
                'valid' => false,
                'errors' => $errors,
            ];
        }

        try {
            $capacityService = app(
                GeneralAdmissionCapacityService::class
            );

            $capacityLimit = $capacityService->limit(
                $transaction,
                $document,
                $event,
                $setup
            );

            if ($capacityLimit !== null) {
                $assigned = $capacityService->assigned(
                    $transaction,
                    $document
                );

                if (
                    !in_array(
                        $setup->data()['layout'] ?? null,
                        ['none', 'map'],
                        true
                    )
                ) {
                    $errors['capacityLimit'] = [
                        'Primero confirma la modalidad y distribucion del evento.',
                    ];
                } elseif ($assigned !== $capacityLimit) {
                    $errors['capacityLimit'] = [
                        sprintf(
                            'Los boletos suman %d lugares y la capacidad del evento es %d.',
                            $assigned,
                            $capacityLimit
                        ),
                    ];
                }
            }

        } catch (\DomainException $exception) {
            $errors['capacityLimit'] = [
                $exception->getMessage(),
            ];
        }

        // Consultar los tipos activos dentro de la transacción.
        $query = $document
            ->collection('ticketTypes')
            ->where('status', '=', 'active');

        $snapshots = $transaction->runQuery($query);

        $activeTypes = 0;

        foreach ($snapshots as $snapshot) {
            if (!$snapshot->exists()) {
                continue;
            }

            $type = $snapshot->data();

            if (
                !is_array($type) ||
                ($type['status'] ?? null) !== 'active'
            ) {
                continue;
            }

            $activeTypes++;

            $capacity = $type['capacity'] ?? null;
            $sold = $type['sold'] ?? null;
            $reserved = $type['reserved'] ?? null;

            if (
                !is_int($capacity) ||
                !is_int($sold) ||
                !is_int($reserved) ||
                $capacity < 1 ||
                $sold < 0 ||
                $reserved < 0 ||
                $sold > $capacity ||
                $reserved > $capacity - $sold
            ) {
                $errors['ticketTypes'] = [
                    'Uno o más tipos de boletos tienen capacidades o inventarios inválidos.',
                ];

                break;
            }
        }

        if ($activeTypes === 0) {
            $errors['ticketTypes'] = [
                'El evento necesita al menos un tipo de boleto activo.',
            ];
        }

        return [
            'valid' => $errors === [],
            'errors' => $errors,
        ];
    }
}