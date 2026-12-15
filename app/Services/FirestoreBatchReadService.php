<?php

declare(strict_types=1);

namespace App\Services;

use Google\Cloud\Firestore\DocumentReference;
use Google\Cloud\Firestore\DocumentSnapshot;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use InvalidArgumentException;
use RuntimeException;

final class FirestoreBatchReadService
{
    private const MAX_DOCUMENTS = 100;

    /**
     * Consultar documentos dentro de una transaccion.
     */
    public function transaction(
        Transaction $transaction,
        array $references
    ): array {
        return $this->read(
            $references,
            static fn (array $documents): array =>
                $transaction->documents($documents)
        );
    }

    /**
     * Consultar documentos fuera de una transaccion.
     *
     * Utilizar exclusivamente para operaciones de lectura
     * que no requieran consistencia transaccional.
     */
    public function query(
        FirestoreClient $firestore,
        array $references
    ): array {
        return $this->read(
            $references,
            static fn (array $documents): array =>
                $firestore->documents($documents)
        );
    }

    /**
     * Agrupar referencias y conservar las claves originales.
     */
    private function read(
        array $references,
        callable $reader
    ): array {
        if ($references === []) {
            return [];
        }

        if (count($references) > self::MAX_DOCUMENTS) {
            throw new InvalidArgumentException(
                'La cantidad de documentos supera el limite permitido.'
            );
        }

        $documents = [];
        $paths = [];

        foreach ($references as $key => $reference) {
            if (!$reference instanceof DocumentReference) {
                throw new InvalidArgumentException(
                    'La referencia de Firestore no es valida.'
                );
            }

            $path = $reference->path();

            if ($path === '') {
                throw new InvalidArgumentException(
                    'La ruta del documento no es valida.'
                );
            }

            $paths[$key] = $path;

            // Evitar solicitar dos veces el mismo documento.
            $documents[$path] = $reference;
        }

        $snapshots = $reader(
            array_values($documents)
        );

        $indexed = [];

        foreach ($snapshots as $snapshot) {
            if (!$snapshot instanceof DocumentSnapshot) {
                throw new RuntimeException(
                    'Firestore devolvio un documento no valido.'
                );
            }

            $path = $snapshot->reference()->path();

            if (!array_key_exists($path, $documents)) {
                throw new RuntimeException(
                    'Firestore devolvio un documento no solicitado.'
                );
            }

            if (array_key_exists($path, $indexed)) {
                throw new RuntimeException(
                    'Firestore devolvio un documento duplicado.'
                );
            }

            $indexed[$path] = $snapshot;
        }

        $result = [];

        foreach ($paths as $key => $path) {
            if (!array_key_exists($path, $indexed)) {
                throw new RuntimeException(
                    'Firestore devolvio una respuesta incompleta.'
                );
            }

            $result[$key] = $indexed[$path];
        }

        return $result;
    }
}