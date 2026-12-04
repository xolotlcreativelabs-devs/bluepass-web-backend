<?php

namespace App\Services;

use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;

class CustomerRoleProtectionService
{
    /**
     * Comprobar si el comprador tiene recursos asociados.
     */
    public function hasAssociatedResources(
        FirestoreClient $firestore,
        Transaction $transaction,
        string $userId
    ): bool {
        $collections = [
            'orders',
            'tickets',
            'notifications',
            'purchaseEmailOutbox',
            'support_requests',
        ];

        foreach ($collections as $collection) {
            $query = $firestore
                ->collection($collection)
                ->where('userId', '=', $userId)
                ->limit(1);

            $documents = $transaction->runQuery($query);

            foreach ($documents as $document) {
                if ($document->exists()) {
                    return true;
                }
            }
        }

        // Comprobar reservas de cualquier evento.
        $query = $firestore
            ->collectionGroup('reservations')
            ->where('userId', '=', $userId)
            ->limit(1);

        $documents = $transaction->runQuery($query);

        foreach ($documents as $document) {
            if ($document->exists()) {
                return true;
            }
        }

        return false;
    }
}