<?php

namespace App\Services;

use Google\Cloud\Firestore\FieldValue;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Support\Facades\Log;
use Throwable;

class AuditLogger
{
    /**
     * Preparar los datos de un registro de auditoria.
     */
    public function prepare(
        string $action,
        string $resourceType,
        string $resourceId,
        string $actorId,
        string $actorRole,
        array $changedFields = []
    ): ?array {
        if (!in_array($resourceType, [
            'events',
            'news',
            'reviews',
            'users',
            'staffAssignments',
            'sellerProfiles',
        ], true)) {
            return null;
        }

        if (!in_array($action, [
            'created',
            'updated',
            'published',
            'unpublished',
            'archived',
            'cancelled',
            'hidden',
            'restored',
            'revoked',
        ], true)) {
            return null;
        }

        if (
            trim($resourceId) === '' ||
            trim($actorId) === '' ||
            !in_array(
                $actorRole,
                ['seller', 'admin'],
                true
            )
        ) {
            return null;
        }

        // Cancelar eventos es una operacion administrativa.
        // BLUEPASS_COMMERCIAL_STATUS_AUDIT

        $commercialPublicationFields = [
            'status',
            'accessInventory',
            'ticketTypes',
            'seatMaps',
        ];

        $commercialSuspensionFields = [
            'status',
            'accessInventory',
            'ticketTypes',
        ];

        if (
            $action === 'cancelled' &&
            (
                $resourceType !== 'events' ||
                $actorRole !== 'admin' ||
                !in_array(
                    $changedFields,
                    [
                        ['status'],
                        $commercialSuspensionFields,
                    ],
                    true
                )
            )
        ) {
            return null;
        }

        if (
            $resourceType === 'events' &&
            in_array(
                $action,
                ['published', 'unpublished', 'cancelled'],
                true
            )
        ) {
            $allowedStatusChanges = [
                ['status'],
                $action === 'published'
                    ? $commercialPublicationFields
                    : $commercialSuspensionFields,
            ];

            if (
                !in_array(
                    $changedFields,
                    $allowedStatusChanges,
                    true
                )
            ) {
                return null;
            }
        }

        // Archivar noticias es una operacion administrativa.
        if (
            $action === 'archived' &&
            (
                $resourceType !== 'news' ||
                $actorRole !== 'admin' ||
                $changedFields !== ['status']
            )
        ) {
            return null;
        }

        // La restauracion corresponde exclusivamente a resenas.
        if (
            $action === 'restored' &&
            (
                $resourceType !== 'reviews' ||
                $actorRole !== 'admin' ||
                $changedFields !== ['status'] ||
                preg_match(
                    '/\A[A-Za-z0-9_-]{1,128}:[A-Za-z0-9_-]{1,128}\z/',
                    $resourceId
                ) !== 1 ||
                preg_match(
                    '/\A[A-Za-z0-9_-]{1,128}\z/',
                    $actorId
                ) !== 1
            )
        ) {
            return null;
        }

        // Restringir las acciones sobre resenas.
        if (
            $resourceType === 'reviews' &&
            (
                $actorRole !== 'admin' ||
                !in_array(
                    $action,
                    ['hidden', 'restored'],
                    true
                )
            )
        ) {
            return null;
        }

        // Restringir la administracion de usuarios.
        if (
            $resourceType === 'users' &&
            (
                $actorRole !== 'admin' ||
                $action !== 'updated'
            )
        ) {
            return null;
        }

        // Restringir las asignaciones de personal.
        if (
            $resourceType === 'staffAssignments' &&
            (
                $actorRole !== 'admin' ||
                !in_array(
                    $action,
                    ['created', 'revoked'],
                    true
                )
            )
        ) {
            return null;
        }

        // El vendedor unicamente puede registrar
        // modificaciones de su propio perfil.
        if ($resourceType === 'sellerProfiles') {
            if (
                $actorRole !== 'seller' ||
                $action !== 'updated' ||
                $resourceId !== $actorId ||
                preg_match(
                    '/\A[A-Za-z0-9_-]{1,128}\z/',
                    $actorId
                ) !== 1
            ) {
                return null;
            }
        }

        if (
            $action === 'revoked' &&
            $resourceType !== 'staffAssignments'
        ) {
            return null;
        }

        $allowedFields = [
            'name',
            'title',
            'description',
            'content',
            'summary',
            'category',
            'venue',
            'timezone',
            'date',
            'endAt',
            'location',
            'startDate',
            'endDate',
            'status',
            'imageUrl',
            'imagePath',
            'imageMimeType',
            'images',
        ];

        if (
            $resourceType === 'events' &&
            in_array(
                $action,
                ['published', 'unpublished', 'cancelled'],
                true
            )
        ) {
            $allowedFields = $action === 'published'
                ? $commercialPublicationFields
                : $commercialSuspensionFields;
        }

        if ($resourceType === 'users') {
            $allowedFields = [
                'role',
                'status',
            ];
        }

        if ($resourceType === 'staffAssignments') {
            $allowedFields = [
                'staffId',
                'status',
            ];
        }

        if ($resourceType === 'sellerProfiles') {
            $allowedFields = [
                'name',
            ];
        }

        // Excluir campos sensibles y valores duplicados.
        $safeFields = array_values(
            array_unique(
                array_intersect(
                    $changedFields,
                    $allowedFields
                )
            )
        );

        if (
            in_array(
                $resourceType,
                [
                    'users',
                    'staffAssignments',
                    'sellerProfiles',
                ],
                true
            ) &&
            $safeFields === []
        ) {
            return null;
        }

        return [
            'action' => $action,
            'resourceType' => $resourceType,
            'resourceId' => $resourceId,
            'actorId' => $actorId,
            'actorRole' => $actorRole,
            'changedFields' => $safeFields,
            'result' => 'success',
            'schemaVersion' => 1,
            'createdAt' => FieldValue::serverTimestamp(),
        ];
    }

    /**
     * Preparar la auditoria del ciclo de vida de una cuenta.
     */
    public function prepareAccountLifecycle(
        string $action,
        string $uid,
        string $role = 'customer'
    ): ?array {
        if (
            !in_array($role, ['customer', 'seller', 'admin'], true) ||
            ($action === 'account_registration' && $role !== 'customer') ||
            !in_array(
                $action,
                ['account_registration', 'account_deletion'],
                true
            ) ||
            preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $uid
            ) !== 1
        ) {
            return null;
        }

        return [
            'action' => $action,
            'resourceType' => 'users',
            'resourceId' => $uid,
            'actorId' => $uid,
            'actorRole' => $role,
            'changedFields' => $action === 'account_registration'
                ? ['role', 'status']
                : ['status'],
            'result' => 'success',
            'schemaVersion' => 1,
            'createdAt' => FieldValue::serverTimestamp(),
        ];
    }

    /**
     * Preparar la auditoria del perfil de un vendedor.
     */
    public function prepareSellerProfile(
        string $sellerId,
        string $actorId
    ): ?array {
        return $this->prepare(
            'updated',
            'sellerProfiles',
            $sellerId,
            $actorId,
            'seller',
            ['name']
        );
    }

    /**
     * Preparar la auditoria de una asignacion de personal.
     */
    public function prepareStaffAssignment(
        string $action,
        string $eventId,
        string $sellerId,
        string $staffId,
        string $actorId,
        string $actorRole
    ): ?array {
        foreach ([
            $eventId,
            $sellerId,
            $staffId,
            $actorId,
        ] as $id) {
            if (
                preg_match(
                    '/\A[A-Za-z0-9_-]{1,128}\z/',
                    $id
                ) !== 1
            ) {
                return null;
            }
        }

        $changedFields = $action === 'created'
            ? ['staffId', 'status']
            : ['status'];

        $data = $this->prepare(
            $action,
            'staffAssignments',
            $eventId . ':' . $staffId,
            $actorId,
            $actorRole,
            $changedFields
        );

        if ($data === null) {
            return null;
        }

        return array_merge($data, [
            'eventId' => $eventId,
            'sellerId' => $sellerId,
            'staffId' => $staffId,
        ]);
    }

    /**
     * Registrar una auditoria independiente.
     */
    public function record(
        FirestoreClient $firestore,
        string $action,
        string $resourceType,
        string $resourceId,
        string $actorId,
        string $actorRole,
        array $changedFields = []
    ): bool {
        $data = $this->prepare(
            $action,
            $resourceType,
            $resourceId,
            $actorId,
            $actorRole,
            $changedFields
        );

        if ($data === null) {
            return false;
        }

        try {
            $document = $firestore
                ->collection('audit_logs')
                ->newDocument();

            $document->set($data);

            return true;

        } catch (Throwable $e) {
            Log::error(
                'No fue posible registrar la auditoría',
                [
                    'action' => $action,
                    'resourceType' => $resourceType,
                    'exception' => get_class($e),
                ]
            );

            return false;
        }
    }
}