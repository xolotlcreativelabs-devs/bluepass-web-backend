<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\FirestoreTransactionService;
use DateTimeImmutable;
use DateTimeInterface;
use Google\Cloud\Core\Exception\AbortedException;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FieldValue;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class EventStaffReactivationController extends Controller
{
    /**
     * Reactivar una asignacion existente de personal.
     */
    public function update(
        Request $request,
        string $id,
        string $staffId,
        FirestoreClient $firestore,
        FirestoreTransactionService $transactions
    ): JsonResponse {
        $actorId = $request->attributes->get('firebase_uid');
        $actorRole = $request->attributes->get('firebase_role');

        if (!$this->validId($actorId)) {
            return $this->respond([
                'message' => 'Debes iniciar sesion.',
            ], 401);
        }

        if ($actorRole !== 'admin') {
            return $this->respond([
                'message' => 'No tienes permisos.',
            ], 403);
        }

        if (
            !$this->validId($id) ||
            !$this->validId($staffId)
        ) {
            return $this->respond([
                'message' => 'La asignacion no existe.',
            ], 404);
        }

        $content = trim($request->getContent());

        if (
            $request->all() !== [] ||
            $request->files->count() > 0 ||
            (
                $content !== '' &&
                !(
                    $request->isJson() &&
                    in_array($content, ['{}', '[]'], true)
                )
            )
        ) {
            return $this->respond([
                'message' => 'No se permiten parametros adicionales.',
            ], 422);
        }

        try {
            $users = $firestore->collection('users');

            $actorRef = $users->document($actorId);
            $staffRef = $users->document($staffId);

            $eventRef = $firestore
                ->collection('events')
                ->document($id);

            $assignmentRef = $eventRef
                ->collection('staffAssignments')
                ->document($staffId);

            $auditRef = $firestore
                ->collection('audit_logs')
                ->newDocument();

            $result = $transactions->run(
                $firestore,
                function (Transaction $transaction) use (
                    $users,
                    $actorRef,
                    $staffRef,
                    $eventRef,
                    $assignmentRef,
                    $auditRef,
                    $actorId,
                    $id,
                    $staffId
                ): array {
                    // Verificar nuevamente al administrador.
                    $actorSnapshot = $transaction->snapshot($actorRef);

                    if (
                        !$actorSnapshot->exists() ||
                        !$this->validProfile(
                            $actorSnapshot->data(),
                            $actorId,
                            'admin'
                        )
                    ) {
                        return [
                            'code' => 403,
                            'message' => 'Administrador no autorizado.',
                        ];
                    }

                    $eventSnapshot = $transaction->snapshot($eventRef);

                    if (!$eventSnapshot->exists()) {
                        return [
                            'code' => 404,
                            'message' => 'El evento no existe.',
                        ];
                    }

                    $event = $eventSnapshot->data();
                    $sellerId = $event['sellerId'] ?? null;

                    if (!$this->validId($sellerId)) {
                        return [
                            'code' => 409,
                            'message' => 'El evento no tiene un vendedor valido.',
                        ];
                    }

                    $assignmentSnapshot = $transaction
                        ->snapshot($assignmentRef);

                    if (!$assignmentSnapshot->exists()) {
                        return [
                            'code' => 404,
                            'message' => 'La asignacion no existe.',
                        ];
                    }

                    $assignment = $assignmentSnapshot->data();

                    if (
                        !is_array($assignment) ||
                        ($assignment['eventId'] ?? null) !== $id ||
                        ($assignment['sellerId'] ?? null) !== $sellerId ||
                        ($assignment['staffId'] ?? null) !== $staffId ||
                        !$this->validId($assignment['assignedBy'] ?? null) ||
                        !in_array(
                            $assignment['status'] ?? null,
                            ['active', 'inactive'],
                            true
                        )
                    ) {
                        return [
                            'code' => 409,
                            'message' => 'La asignacion requiere revision.',
                        ];
                    }

                    // Permitir preparar personal en eventos futuros,
                    // pero impedir reactivar eventos cancelados o finalizados.
                    if (
                        !in_array(
                            $event['status'] ?? null,
                            ['draft', 'published'],
                            true
                        )
                    ) {
                        return [
                            'code' => 409,
                            'message' => 'El evento no permite reactivar personal.',
                        ];
                    }

                    $endAt = $event['endAt'] ?? null;

                    if ($endAt instanceof Timestamp) {
                        $endAt = $endAt->get();
                    }

                    if (
                        $endAt !== null &&
                        !$endAt instanceof DateTimeInterface
                    ) {
                        return [
                            'code' => 409,
                            'message' => 'La fecha del evento requiere revision.',
                        ];
                    }

                    if (
                        $endAt instanceof DateTimeInterface &&
                        $endAt <= new DateTimeImmutable()
                    ) {
                        return [
                            'code' => 409,
                            'message' => 'El evento ya finalizo.',
                        ];
                    }

                    if (
                        ($event['status'] ?? null) === 'published' &&
                        $endAt === null
                    ) {
                        return [
                            'code' => 409,
                            'message' => 'El evento no tiene una fecha final valida.',
                        ];
                    }

                    // Verificar que el propietario este activo.
                    $sellerSnapshot = $transaction->snapshot(
                        $users->document($sellerId)
                    );

                    if (
                        !$sellerSnapshot->exists() ||
                        !$this->validProfile(
                            $sellerSnapshot->data(),
                            $sellerId,
                            'seller'
                        )
                    ) {
                        return [
                            'code' => 409,
                            'message' => 'El organizador no esta activo.',
                        ];
                    }

                    // Verificar que el personal conserve su rol.
                    $staffSnapshot = $transaction->snapshot($staffRef);

                    if (!$staffSnapshot->exists()) {
                        return [
                            'code' => 404,
                            'message' => 'El usuario no existe.',
                        ];
                    }

                    if (
                        !$this->validProfile(
                            $staffSnapshot->data(),
                            $staffId,
                            'staff'
                        )
                    ) {
                        return [
                            'code' => 409,
                            'message' => 'El usuario no es personal de acceso activo.',
                        ];
                    }

                    $responseAssignment = [
                        'eventId' => $id,
                        'sellerId' => $sellerId,
                        'staffId' => $staffId,
                        'status' => 'active',
                    ];

                    // Evitar modificaciones y auditorias duplicadas.
                    if ($assignment['status'] === 'active') {
                        return [
                            'code' => 200,
                            'message' => 'La asignacion ya esta activa.',
                            'changed' => false,
                            'assignment' => $responseAssignment,
                        ];
                    }

                    // Conservar los datos originales de la asignacion.
                    $transaction->update($assignmentRef, [
                        [
                            'path' => 'status',
                            'value' => 'active',
                        ],
                        [
                            'path' => 'reactivatedBy',
                            'value' => $actorId,
                        ],
                        [
                            'path' => 'reactivatedAt',
                            'value' => FieldValue::serverTimestamp(),
                        ],
                        [
                            'path' => 'updatedAt',
                            'value' => FieldValue::serverTimestamp(),
                        ],
                    ]);

                    // Registrar la reactivacion en la misma transaccion.
                    $transaction->create($auditRef, [
                        'action' => 'reactivated',
                        'result' => 'success',
                        'schemaVersion' => 1,
                        'resourceType' => 'staffAssignments',
                        'resourceId' => $id . ':' . $staffId,
                        'actorId' => $actorId,
                        'actorRole' => 'admin',
                        'eventId' => $id,
                        'sellerId' => $sellerId,
                        'staffId' => $staffId,
                        'previousStatus' => 'inactive',
                        'newStatus' => 'active',
                        'changedFields' => ['status'],
                        'createdAt' => FieldValue::serverTimestamp(),
                    ]);

                    return [
                        'code' => 200,
                        'message' => 'Acceso reactivado correctamente.',
                        'changed' => true,
                        'assignment' => $responseAssignment,
                    ];
                }
            );

            $code = $result['code'];

            unset($result['code']);

            return $this->respond($result, $code);

        } catch (AbortedException $exception) {
            return $this->respond([
                'message' => 'Conflicto temporal. Intenta nuevamente.',
            ], 503)->header('Retry-After', '1');

        } catch (Throwable $exception) {
            Log::error(
                'Error al reactivar personal de acceso',
                [
                    'exception' => get_class($exception),
                ]
            );

            return $this->respond([
                'message' => 'No fue posible reactivar el acceso.',
            ], 500);
        }
    }

    private function validProfile(
        mixed $profile,
        string $uid,
        string $role
    ): bool {
        return is_array($profile) &&
            ($profile['authSubject'] ?? null) === $uid &&
            ($profile['role'] ?? null) === $role &&
            ($profile['status'] ?? null) === 'active';
    }

    private function validId(mixed $id): bool
    {
        return is_string($id) &&
            preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $id
            ) === 1;
    }

    private function respond(
        array $data,
        int $status = 200
    ): JsonResponse {
        return response()
            ->json($data, $status)
            ->header('Cache-Control', 'private, no-store');
    }
}