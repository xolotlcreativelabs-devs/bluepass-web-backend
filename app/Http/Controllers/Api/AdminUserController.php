<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\CustomerRoleProtectionService;
use DateTimeInterface;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FieldValue;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class AdminUserController extends Controller
{
    private const ROLES = [
        'customer',
        'seller',
        'staff',
        'admin',
    ];

    private const MANAGED_STATUSES = [
        'active',
        'inactive',
        'suspended',
    ];

    private const ALL_STATUSES = [
        'active',
        'inactive',
        'suspended',
        'deletion_pending',
    ];

    /**
     * Consultar el detalle de un usuario.
     */
    public function show(
        Request $request,
        string $id,
        FirestoreClient $firestore
    ): JsonResponse {
        if ($error = $this->authorizeAdmin($request)) {
            return $error;
        }

        if ($request->all() !== []) {
            return $this->respond([
                'message' => 'Parametros no permitidos.',
            ], 422);
        }

        if (!$this->validId($id)) {
            return $this->notFound();
        }

        try {
            $snapshot = $firestore
                ->collection('users')
                ->document($id)
                ->snapshot();

            if (!$snapshot->exists()) {
                return $this->notFound();
            }

            $data = $snapshot->data();

            if (!$this->validProfile($id, $data)) {
                return $this->notFound();
            }

            return $this->respond([
                'message' => 'Usuario consultado correctamente.',
                'user' => $this->formatUser($id, $data),
            ]);
        } catch (Throwable $exception) {
            return $this->failure($exception);
        }
    }

    /**
     * Asignar un rol autorizado.
     */
    public function updateRole(
        Request $request,
        string $id,
        FirestoreClient $firestore,
        AuditLogger $auditLogger
    ): JsonResponse {
        return $this->updateField(
            $request,
            $id,
            $firestore,
            $auditLogger,
            'role',
            ['customer', 'seller', 'staff']
        );
    }

    /**
     * Habilitar, deshabilitar o suspender una cuenta.
     */
    public function updateStatus(
        Request $request,
        string $id,
        FirestoreClient $firestore,
        AuditLogger $auditLogger
    ): JsonResponse {
        return $this->updateField(
            $request,
            $id,
            $firestore,
            $auditLogger,
            'status',
            self::MANAGED_STATUSES
        );
    }

    /**
     * Actualizar un campo administrativo y registrar auditoria.
     */
    private function updateField(
        Request $request,
        string $id,
        FirestoreClient $firestore,
        AuditLogger $auditLogger,
        string $field,
        array $allowedValues
    ): JsonResponse {
        if ($error = $this->authorizeAdmin($request)) {
            return $error;
        }

        if (!$this->validId($id)) {
            return $this->notFound();
        }

        $actorId = $request->attributes->get(
            'firebase_uid'
        );

        if ($actorId === $id) {
            return $this->respond([
                'message' => 'No puedes modificar tus propios permisos.',
            ], 403);
        }

        $input = $request->all();

        if (
            $request->query() !== [] ||
            array_diff(array_keys($input), [$field]) ||
            !isset($input[$field]) ||
            !is_string($input[$field]) ||
            !in_array(
                $input[$field],
                $allowedValues,
                true
            )
        ) {
            return $this->respond([
                'message' => 'Los datos proporcionados no son validos.',
                'errors' => [
                    $field => ['El valor no esta permitido.'],
                ],
            ], 422);
        }

        $newValue = $input[$field];

        try {
            $users = $firestore->collection('users');

            $actorRef = $users->document($actorId);

            $targetRef = $users->document($id);

            $auditRef = $firestore
                ->collection('audit_logs')
                ->newDocument();

            $roleProtection = new CustomerRoleProtectionService();

            $result = (new \App\Services\FirestoreTransactionService())->run($firestore,
                function (Transaction $transaction) use (
                    $firestore,
                    $actorRef,
                    $targetRef,
                    $auditRef,
                    $auditLogger,
                    $roleProtection,
                    $actorId,
                    $id,
                    $field,
                    $newValue
                ): array {
                    // Comprobar permisos dentro de la transaccion.
                    $actorSnapshot = $transaction
                        ->snapshot($actorRef);

                    if (
                        !$actorSnapshot->exists() ||
                        !$this->validProfile(
                            $actorId,
                            $actorSnapshot->data()
                        )
                    ) {
                        return [
                            'code' => 403,
                            'message' => 'Administrador no autorizado.',
                        ];
                    }

                    $actor = $actorSnapshot->data();

                    if (
                        $actor['role'] !== 'admin' ||
                        $actor['status'] !== 'active'
                    ) {
                        return [
                            'code' => 403,
                            'message' => 'Administrador no autorizado.',
                        ];
                    }

                    $targetSnapshot = $transaction
                        ->snapshot($targetRef);

                    if (!$targetSnapshot->exists()) {
                        return [
                            'code' => 404,
                            'message' => 'El usuario no existe.',
                        ];
                    }

                    $target = $targetSnapshot->data();

                    if (!$this->validProfile($id, $target)) {
                        return [
                            'code' => 404,
                            'message' => 'El usuario no existe.',
                        ];
                    }

                    // Proteger cuentas administrativas.
                    if ($target['role'] === 'admin') {
                        return [
                            'code' => 403,
                            'message' => 'No puedes modificar otra cuenta administrativa.',
                        ];
                    }

                    // No interferir con procesos de eliminacion.
                    if (
                        $target['status'] === 'deletion_pending'
                    ) {
                        return [
                            'code' => 409,
                            'message' => 'La cuenta esta en proceso de eliminacion.',
                        ];
                    }

                    // Evitar modificaciones duplicadas.
                    if ($target[$field] === $newValue) {
                        return [
                            'code' => 200,
                            'message' => 'El usuario ya tiene el valor solicitado.',
                            'changed' => false,
                            'user' => $this->formatUser(
                                $id,
                                $target
                            ),
                        ];
                    }

                    if ($field === 'role') {
                        if ($target['status'] !== 'active') {
                            return [
                                'code' => 409,
                                'message' => 'Solo pueden asignarse roles a cuentas activas.',
                            ];
                        }

                        // Proteger recursos de vendedores y personal.
                        if ($target['role'] !== 'customer') {
                            return [
                                'code' => 409,
                                'message' => 'El cambio de este rol requiere revisar sus recursos asociados.',
                            ];
                        }

                        // Proteger los recursos del comprador.
                        if (
                            $roleProtection->hasAssociatedResources(
                                $firestore,
                                $transaction,
                                $id
                            )
                        ) {
                            return [
                                'code' => 409,
                                'message' => 'No es posible cambiar el rol de un comprador con recursos asociados.',
                                'reason' => 'customer_has_associated_resources',
                            ];
                        }
                    }

                    // Preparar la auditoria administrativa.
                    $audit = $auditLogger->prepare(
                        'updated',
                        'users',
                        $id,
                        $actorId,
                        'admin',
                        [$field]
                    );

                    if ($audit === null) {
                        throw new RuntimeException(
                            'No fue posible preparar la auditoria.'
                        );
                    }

                    $audit['previousValue'] = $target[$field];

                    $audit['newValue'] = $newValue;

                    $now = new Timestamp(
                        new \DateTimeImmutable()
                    );

                    // Guardar el cambio y la auditoria juntos.
                    $transaction->update($targetRef, [
                        [
                            'path' => $field,
                            'value' => $newValue,
                        ],
                        [
                            'path' => 'updatedAt',
                            'value' => FieldValue::serverTimestamp(),
                        ],
                    ]);

                    $transaction->create(
                        $auditRef,
                        $audit
                    );

                    $target[$field] = $newValue;

                    $target['updatedAt'] = $now;

                    return [
                        'code' => 200,
                        'message' => 'Usuario actualizado correctamente.',
                        'changed' => true,
                        'user' => $this->formatUser(
                            $id,
                            $target
                        ),
                    ];
                }
            );

            $code = $result['code'];

            unset($result['code']);

            return $this->respond($result, $code);
        } catch (Throwable $exception) {
            return $this->failure($exception);
        }
    }

    /**
     * Comprobar la identidad administrativa.
     */
    private function authorizeAdmin(
        Request $request
    ): ?JsonResponse {
        $uid = $request->attributes->get(
            'firebase_uid'
        );

        if (!$this->validId($uid)) {
            return $this->respond([
                'message' => 'Debes iniciar sesion.',
            ], 401);
        }

        if (
            $request->attributes->get('firebase_role')
                !== 'admin'
        ) {
            return $this->respond([
                'message' => 'No tienes permisos administrativos.',
            ], 403);
        }

        return null;
    }

    private function validId(mixed $id): bool
    {
        return is_string($id) &&
            preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $id
            ) === 1;
    }

    private function validProfile(
        string $id,
        mixed $data
    ): bool {
        return is_array($data) &&
            ($data['authSubject'] ?? null) === $id &&
            is_string($data['name'] ?? null) &&
            is_string($data['email'] ?? null) &&
            in_array(
                $data['role'] ?? null,
                self::ROLES,
                true
            ) &&
            in_array(
                $data['status'] ?? null,
                self::ALL_STATUSES,
                true
            );
    }

    /**
     * Devolver exclusivamente los campos autorizados.
     */
    private function formatUser(
        string $id,
        array $data
    ): array {
        return [
            'id' => $id,
            'name' => $data['name'],
            'email' => $data['email'],
            'role' => $data['role'],
            'status' => $data['status'],
            'createdAt' => $this->formatDate(
                $data['createdAt'] ?? null
            ),
            'updatedAt' => $this->formatDate(
                $data['updatedAt'] ?? null
            ),
        ];
    }

    private function formatDate(mixed $value): ?string
    {
        if ($value instanceof Timestamp) {
            $value = $value->get();
        }

        return $value instanceof DateTimeInterface
            ? $value->format(DateTimeInterface::ATOM)
            : null;
    }

    private function notFound(): JsonResponse
    {
        return $this->respond([
            'message' => 'El usuario no existe.',
        ], 404);
    }

    private function failure(
        Throwable $exception
    ): JsonResponse {
        Log::error(
            'Error en la gestion administrativa de usuarios',
            [
                'exception' => get_class($exception),
            ]
        );

        return $this->respond([
            'message' => 'No fue posible completar la operacion.',
        ], 500);
    }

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