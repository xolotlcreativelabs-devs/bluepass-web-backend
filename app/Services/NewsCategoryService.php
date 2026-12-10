<?php

namespace App\Services;

use Google\Cloud\Firestore\FirestoreClient;

class NewsCategoryService
{
    /**
     * Consultar las categorias existentes en los eventos.
     */
    public function categories(
        FirestoreClient $firestore
    ): array {
        $documents = $firestore
            ->collection('events')
            ->documents();

        $categories = [];

        foreach ($documents as $document) {
            if (!$document->exists()) {
                continue;
            }

            $data = $document->data();

            if (!is_array($data)) {
                continue;
            }

            $category = $this->clean(
                $data['category'] ?? null
            );

            if ($category === null) {
                continue;
            }

            $key = mb_strtolower(
                $category,
                'UTF-8'
            );

            // Evitar categorias duplicadas.
            if (
                !isset($categories[$key]) ||
                strcmp(
                    $category,
                    $categories[$key]
                ) < 0
            ) {
                $categories[$key] = $category;
            }
        }

        ksort($categories, SORT_STRING);

        return array_values($categories);
    }

    /**
     * Obtener el nombre registrado de una categoria.
     */
    public function resolve(
        FirestoreClient $firestore,
        string $category
    ): ?string {
        $category = $this->clean($category);

        if ($category === null) {
            return null;
        }

        $normalized = mb_strtolower(
            $category,
            'UTF-8'
        );

        foreach ($this->categories($firestore) as $existing) {
            if (
                mb_strtolower(
                    $existing,
                    'UTF-8'
                ) === $normalized
            ) {
                return $existing;
            }
        }

        return null;
    }

    /**
     * Normalizar una categoria almacenada.
     * Las noticias anteriores pueden no tener categoria.
     */
    public function clean(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        $length = mb_strlen(
            $value,
            'UTF-8'
        );

        if ($length < 2 || $length > 80) {
            return null;
        }

        return $value;
    }

    /**
     * Comparar categorias sin distinguir mayusculas.
     */
    public function matches(
        mixed $stored,
        string $requested
    ): bool {
        $stored = $this->clean($stored);
        $requested = $this->clean($requested);

        if ($stored === null || $requested === null) {
            return false;
        }

        return mb_strtolower($stored, 'UTF-8')
            === mb_strtolower($requested, 'UTF-8');
    }
}