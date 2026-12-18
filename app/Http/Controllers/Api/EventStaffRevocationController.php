<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use Google\Cloud\Firestore\FieldValue;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class EventStaffRevocationController extends Controller
{
    /**
     * Revocar el acceso del personal a un evento.
     */
    public function update(
        Request $request,
        string $id,
        string $staffId,
        FirestoreClient $firestore
    ): JsonResponse {
        $actorId = $request->attributes->get(
            'firebase_uid'
        );

        $actorRole = $request->attributes->get(
            'firebase_role'
        );

        if (!$this->validId($actorId)) {
            return $this->respond([
                'message' => 'Debes iniciar sesión.',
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
                'message' => 'La asignación no existe.',
            ], 404);
        }

        if ($request->all() !== []) {
            return $this->respond([
                'message' => 'No se permiten parámetros adicionales.',
            ], 422);
        }

        try {
            $actorRef = $firestore
                ->collection('users')
                ->document($actorId);

            $eventRef = $firestore
                ->collection('events')
                ->document($id);

            $assignmentRef = $eventRef
                ->collection('staffAssignments')
                ->document($staffId);

            $auditRef = $firestore
                ->collection('audit_logs')
                ->newDocument();

            $result = (new \App\Services\FirestoreTransactionService())->run($firestore,
                function (Transaction $transaction) use (
                    $actorRef,
                    $eventRef,
                    $assignmentRef,
                    $auditRef,
                    $actorId,
                    $id,
                    $staffId
                ): array {
                    // Comprobar nuevamente los permisos.
                    $actorSnapshot = $transaction
                        ->snapshot($actorRef);

                    $actor = $actorSnapshot->exists()
                        ? $actorSnapshot->data()
                        : [];

                    if (
                        ($actor['authSubject'] ?? null)
                            !== $actorId ||
                        ($actor['role'] ?? null)
                            !== 'admin' ||
                        ($actor['status'] ?? null)
                            !== 'active'
                    ) {
                        return [
                            'code' => 403,
                            'message' => 'Administrador no autorizado.',
                        ];
                    }

                    // Verificar la existencia del evento.
                    $eventSnapshot = $transaction
                        ->snapshot($eventRef);

                    if (!$eventSnapshot->exists()) {
                        return [
                            'code' => 404,
                            'message' => 'El evento no existe.',
                        ];
                    }

                    $event = $eventSnapshot->data();

                    $sellerId = $event['sellerId']
                        ?? null;

                    if (!$this->validId($sellerId)) {
                        return [
                            'code' => 409,
                            'message' => 'El evento no tiene un organizador válido.',
                        ];
                    }

                    // Consultar la asignación específica.
                    $assignmentSnapshot = $transaction
                        ->snapshot($assignmentRef);

                    if (!$assignmentSnapshot->exists()) {
                        return [
                            'code' => 404,
                            'message' => 'La asignación no existe.',
                        ];
                    }

                    $assignment = $assignmentSnapshot
                        ->data();

                    if (
                        ($assignment['eventId'] ?? null)
                            !== $id ||
                        ($assignment['sellerId'] ?? null)
                            !== $sellerId ||
                        ($assignment['staffId'] ?? null)
                            !== $staffId ||
                        !$this->validId(
                            $assignment['assignedBy']
                                ?? null
                        ) ||
                        !in_array(
                            $assignment['status'] ?? null,
                            ['active', 'inactive'],
                            true
                        )
                    ) {
                        return [
                            'code' => 409,
                            'message' => 'La asignación requiere revisión.',
                        ];
                    }

                    // Evitar modificaciones y auditorías duplicadas.
                    if (
                        $assignment['status'] === 'inactive' &&
                        ($assignment['revokedByRole'] ?? null) !== 'seller'
                    ) {
                        return [
                            'code' => 200,
                            'message' => 'El acceso ya está revocado.',
                            'changed' => false,
                            'assignment' => [
                                'eventId' => $id,
                                'sellerId' => $sellerId,
                                'staffId' => $staffId,
                                'status' => 'inactive',
                            ],
                        ];
                    }

                    // Preparar el registro de auditoría.
                    $audit = (new AuditLogger())
                        ->prepareStaffAssignment(
                            'revoked',
                            $id,
                            $sellerId,
                            $staffId,
                            $actorId,
                            'admin'
                        );

                    if ($audit === null) {
                        return [
                            'code' => 500,
                            'message' => 'No fue posible preparar la auditoría.',
                        ];
                    }

                    // Conservar el historial de la asignación.
                    $transaction->update(
                        $assignmentRef,
                        [
                            [
                                'path' => 'status',
                                'value' => 'inactive',
                            ],
                            [
                                'path' => 'revokedBy',
                                'value' => $actorId,
                            ],
                            [
                                'path' => 'revokedByRole',
                                'value' => 'admin',
                            ],
                            [
                                'path' => 'revokedAt',
                                'value' =>
                                    FieldValue::serverTimestamp(),
                            ],
                            [
                                'path' => 'updatedAt',
                                'value' =>
                                    FieldValue::serverTimestamp(),
                            ],
                        ]
                    );

                    // Guardar ambos cambios en la misma transacción.
                    $transaction->create(
                        $auditRef,
                        $audit
                    );

                    return [
                        'code' => 200,
                        'message' => 'Acceso revocado correctamente.',
                        'changed' => true,
                        'assignment' => [
                            'eventId' => $id,
                            'sellerId' => $sellerId,
                            'staffId' => $staffId,
                            'status' => 'inactive',
                        ],
                    ];
                }
            );

            $code = $result['code'];

            unset($result['code']);

            return $this->respond(
                $result,
                $code
            );
        } catch (Throwable $exception) {
            Log::error(
                'Error al revocar el acceso del personal',
                [
                    'exception' => get_class(
                        $exception
                    ),
                ]
            );

            return $this->respond([
                'message' => 'No fue posible revocar el acceso.',
            ], 500);
        }
    }

    /**
     * Validar identificadores.
     */
    private function validId(
        mixed $id
    ): bool {
        return is_string($id) &&
            preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $id
            ) === 1;
    }

    /**
     * Enviar respuestas privadas.
     */
    private function respond(
        array $data,
        int $status = 200
    ): JsonResponse {
        return response()
            ->json($data, $status)
            ->header(
                'Cache-Control',
                'private, no-store'
            );
    }
}