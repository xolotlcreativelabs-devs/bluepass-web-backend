<?php

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use Google\Cloud\Core\Timestamp;

use Google\Cloud\Firestore\FirestoreClient;

class SellerStaffManagementService
{
    public function change(
        FirestoreClient $firestore,
        string $sellerId,
        string $eventId,
        string $staffId,
        string $action,
        ?string $expectedEmail = null
    ): array {
        if (!in_array($action, ['created', 'revoked', 'reactivated'], true)) {
            return ['code' => 422, 'message' => 'Accion no permitida.'];
        }

        foreach ([$sellerId, $eventId, $staffId] as $id) {
            if (preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $id) !== 1) {
                return ['code' => 404, 'message' => 'Recurso no encontrado.'];
            }
        }

        $users = $firestore->collection('users');
        $event = $firestore->collection('events')->document($eventId);
        $assignment = $event->collection('staffAssignments')->document($staffId);
        $audit = $firestore->collection('audit_logs')->newDocument();

        return (new FirestoreTransactionService())->run(
            $firestore,
            function ($transaction) use (
                $users, $event, $assignment, $audit,
                $sellerId, $eventId, $staffId, $action, $expectedEmail
            ): array {
                $owner = $transaction->snapshot($users->document($sellerId));

                if (!$owner->exists() || !$this->activeProfile(
                    $owner->data(), $sellerId, 'seller'
                )) {
                    return ['code' => 403, 'message' => 'Acceso denegado.'];
                }

                $snapshot = $transaction->snapshot($event);

                if (!$snapshot->exists() ||
                    ($snapshot->data()['sellerId'] ?? null) !== $sellerId
                ) {
                    return ['code' => 404, 'message' => 'Evento no encontrado.'];
                }

                $eventData = $snapshot->data();
                $current = $transaction->snapshot($assignment);
                $data = $current->exists() ? $current->data() : null;

                if ($data !== null && (
                    ($data['sellerId'] ?? null) !== $sellerId ||
                    ($data['eventId'] ?? null) !== $eventId ||
                    ($data['staffId'] ?? null) !== $staffId ||
                    !is_string($data['assignedBy'] ?? null) ||
                    !in_array($data['status'] ?? null, ['active', 'inactive'], true)
                )) {
                    return ['code' => 409, 'message' => 'Asignacion inconsistente.'];
                }

                if ($action !== 'revoked') {
                    if (!$this->allowsAccessAssignment($eventData)) {
                        return ['code' => 409, 'message' => 'El evento no admite nuevas asignaciones.'];
                    }

                    $staff = $transaction->snapshot($users->document($staffId));

                    if (!$staff->exists() || !$this->activeProfile(
                        $staff->data(), $staffId, 'staff'
                    )) {
                        return ['code' => 404, 'message' => 'Personal no disponible.'];
                    }

                    if ($expectedEmail !== null &&
                        ($staff->data()['email'] ?? null) !== $expectedEmail
                    ) {
                        return ['code' => 404, 'message' => 'Personal no disponible.'];
                    }
                }

                $status = $data['status'] ?? null;
                $next = $action === 'revoked' ? 'inactive' : 'active';

                if ($action === 'created' && $status === 'inactive') {
                    return ['code' => 409, 'message' => 'La asignacion requiere reactivacion.'];
                }

                if ($action !== 'created' && $data === null) {
                    return ['code' => 404, 'message' => 'Asignacion no encontrada.'];
                }

                if ($status === $next) {
                    return [
                        'code' => 200,
                        'message' => 'No se requieren cambios.',
                        'changed' => false,
                    ];
                }

                if ($action === 'reactivated' && (
                    ($data['revokedBy'] ?? null) !== $sellerId ||
                    ($data['revokedByRole'] ?? null) !== 'seller' ||
                    !$this->sameTimestamp(
                        $data['revokedAt'] ?? null,
                        $data['sellerRevokedAt'] ?? null
                    )
                )) {
                    return ['code' => 403, 'message' => 'Se requiere autorizacion administrativa.'];
                }

                $base = [
                    'eventId' => $eventId,
                    'sellerId' => $sellerId,
                    'staffId' => $staffId,
                    'status' => $next,
                ];

                $now = new Timestamp(new DateTimeImmutable());

                if ($action === 'created') {
                    $transaction->create($assignment, $base + [
                        'assignedBy' => $sellerId,
                        'createdAt' => $now,
                        'updatedAt' => $now,
                    ]);
                } else {
                    $fields = [
                        ['path' => 'status', 'value' => $next],
                        ['path' => 'updatedAt', 'value' => $now],
                    ];

                    if ($action === 'revoked') {
                        $fields[] = ['path' => 'revokedBy', 'value' => $sellerId];
                        $fields[] = ['path' => 'revokedByRole', 'value' => 'seller'];
                        $fields[] = ['path' => 'revokedAt', 'value' => $now];
                        $fields[] = ['path' => 'sellerRevokedAt', 'value' => $now];
                    } else {
                        $fields[] = ['path' => 'reactivatedBy', 'value' => $sellerId];
                        $fields[] = ['path' => 'reactivatedAt', 'value' => $now];
                    }

                    $transaction->update($assignment, $fields);
                }

                $transaction->create($audit, [
                    'action' => $action,
                    'result' => 'success',
                    'schemaVersion' => 1,
                    'resourceType' => 'staffAssignments',
                    'resourceId' => $eventId . ':' . $staffId,
                    'actorId' => $sellerId,
                    'actorRole' => 'seller',
                    'eventId' => $eventId,
                    'sellerId' => $sellerId,
                    'staffId' => $staffId,
                    'changedFields' => $action === 'created'
                        ? ['staffId', 'status'] : ['status'],
                    'createdAt' => $now,
                ]);

                return [
                    'code' => $action === 'created' ? 201 : 200,
                    'message' => 'Asignacion actualizada correctamente.',
                    'changed' => true,
                    'assignment' => $base,
                ];
            }
        );
    }

    private function activeProfile(
        array $profile,
        string $uid,
        string $role
    ): bool {
        return ($profile['authSubject'] ?? null) === $uid &&
            ($profile['role'] ?? null) === $role &&
            ($profile['status'] ?? null) === 'active';
    }

    private function allowsAccessAssignment(array $event): bool
    {
        if (!in_array($event['status'] ?? null, ['draft', 'published'], true)) {
            return false;
        }

        $end = $event['endAt'] ?? null;

        if ($end instanceof Timestamp) {
            $end = $end->get();
        }

        if ($end === null) {
            return $event['status'] === 'draft';
        }

        return $end instanceof DateTimeInterface &&
            $end > new DateTimeImmutable();
    }

    private function sameTimestamp(mixed $a, mixed $b): bool
    {
        return $a instanceof Timestamp &&
            $b instanceof Timestamp &&
            $a->get()->format('U.u') === $b->get()->format('U.u');
    }
}