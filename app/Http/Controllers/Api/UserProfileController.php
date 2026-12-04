<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\FirestoreTransactionService;
use Google\Cloud\Firestore\FieldValue;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Throwable;

class UserProfileController extends Controller
{
    /**
     * Consultar el perfil del usuario autenticado.
     */
    public function show(Request $request): JsonResponse
    {
        $uid = $request->attributes->get('firebase_uid');

        $profile = $request->attributes->get(
            'firebase_profile'
        );

        if (!is_string($uid) || !is_array($profile)) {
            return response()->json([
                'message' => 'No fue posible verificar la identidad.',
            ], 401);
        }

        return $this->respond([
            'message' => 'Perfil consultado correctamente.',
            'user' => $this->formatProfile(
                $uid,
                $profile
            ),
        ], 200);
    }

    /**
     * Actualizar el nombre del usuario autenticado.
     */
    public function update(
        Request $request,
        FirestoreClient $firestore
    ): JsonResponse {
        $uid = $request->attributes->get('firebase_uid');

        $profile = $request->attributes->get(
            'firebase_profile'
        );

        if (!is_string($uid) || !is_array($profile)) {
            return response()->json([
                'message' => 'No fue posible verificar la identidad.',
            ], 401);
        }

        // Rechazar campos que el usuario no puede modificar.
        $unauthorizedFields = array_diff(
            array_keys($request->all()),
            ['name']
        );

        if (!empty($unauthorizedFields)) {
            return response()->json([
                'message' => 'Se enviaron campos no autorizados.',
            ], 422);
        }

        $name = $request->input('name');

        if (is_string($name)) {
            $name = trim($name);
        }

        // Validar el nombre.
        $validator = Validator::make(
            ['name' => $name],
            [
                'name' => [
                    'required',
                    'string',
                    'min:2',
                    'max:100',
                ],
            ],
            [
                'name.required' => 'El nombre es obligatorio.',
                'name.string' => 'El nombre debe ser texto.',
                'name.min' => 'El nombre debe tener al menos 2 caracteres.',
                'name.max' => 'El nombre no puede superar 100 caracteres.',
            ]
        );

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Los datos proporcionados no son válidos.',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            // Los vendedores requieren una actualización
            // transaccional con registro de auditoría.
            if (($profile['role'] ?? null) === 'seller') {
                return $this->updateSellerProfile(
                    $firestore,
                    $uid,
                    $name
                );
            }

            // Conservar el comportamiento de los demás perfiles.
            $firestore
                ->collection('users')
                ->document($uid)
                ->update([
                    [
                        'path' => 'name',
                        'value' => $name,
                    ],
                    [
                        'path' => 'updatedAt',
                        'value' => FieldValue::serverTimestamp(),
                    ],
                ]);

            $profile['name'] = $name;

            return $this->respond([
                'message' => 'Perfil actualizado correctamente.',
                'user' => $this->formatProfile(
                    $uid,
                    $profile
                ),
            ], 200);

        } catch (Throwable $e) {
            Log::error(
                'Error al actualizar perfil BluePass',
                [
                    'exception' => get_class($e),
                ]
            );

            return response()->json([
                'message' => 'No fue posible actualizar el perfil.',
            ], 500);
        }
    }

    /**
     * Actualizar y auditar el perfil propio del vendedor.
     */
    private function updateSellerProfile(
        FirestoreClient $firestore,
        string $uid,
        string $name
    ): JsonResponse {
        if (
            preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $uid
            ) !== 1
        ) {
            return $this->respond([
                'message' => 'Identidad no válida.',
            ], 403);
        }

        $userReference = $firestore
            ->collection('users')
            ->document($uid);

        $auditReference = $firestore
            ->collection('audit_logs')
            ->newDocument();

        $auditLogger = new AuditLogger();

        $transactionService = new FirestoreTransactionService();

        $result = $transactionService->run(
            $firestore,
            function (
                Transaction $transaction
            ) use (
                $userReference,
                $auditReference,
                $auditLogger,
                $uid,
                $name
            ): array {
                // Consultar nuevamente el perfil antes de escribir.
                $snapshot = $transaction->snapshot(
                    $userReference
                );

                if (!$snapshot->exists()) {
                    return [
                        'code' => 404,
                        'message' => 'No existe el perfil del vendedor.',
                    ];
                }

                $currentProfile = $snapshot->data();

                if (
                    !is_array($currentProfile) ||
                    ($currentProfile['authSubject'] ?? null) !== $uid ||
                    ($currentProfile['role'] ?? null) !== 'seller' ||
                    ($currentProfile['status'] ?? null) !== 'active'
                ) {
                    return [
                        'code' => 403,
                        'message' => 'El vendedor no está autorizado para actualizar el perfil.',
                    ];
                }

                // Evitar modificaciones y auditorías duplicadas.
                if (
                    ($currentProfile['name'] ?? null)
                        === $name
                ) {
                    return [
                        'code' => 200,
                        'message' => 'El perfil no requiere cambios.',
                        'changed' => false,
                        'profile' => $currentProfile,
                    ];
                }

                $audit = $auditLogger
                    ->prepareSellerProfile(
                        $uid,
                        $uid
                    );

                if ($audit === null) {
                    throw new RuntimeException(
                        'No fue posible preparar la auditoría.'
                    );
                }

                // Actualizar exclusivamente los campos permitidos.
                $transaction->update(
                    $userReference,
                    [
                        [
                            'path' => 'name',
                            'value' => $name,
                        ],
                        [
                            'path' => 'updatedAt',
                            'value' => FieldValue::serverTimestamp(),
                        ],
                    ]
                );

                // Guardar la auditoría en la misma transacción.
                $transaction->create(
                    $auditReference,
                    $audit
                );

                $currentProfile['name'] = $name;

                return [
                    'code' => 200,
                    'message' => 'Perfil actualizado correctamente.',
                    'changed' => true,
                    'profile' => $currentProfile,
                ];
            }
        );

        if ($result['code'] !== 200) {
            return $this->respond([
                'message' => $result['message'],
            ], $result['code']);
        }

        return $this->respond([
            'message' => $result['message'],
            'changed' => $result['changed'],
            'user' => $this->formatProfile(
                $uid,
                $result['profile']
            ),
        ], 200);
    }

    /**
     * Devolver exclusivamente los datos públicos del perfil propio.
     */
    private function formatProfile(
        string $uid,
        array $profile
    ): array {
        return [
            'id' => $uid,
            'name' => $profile['name'] ?? '',
            'email' => $profile['email'] ?? '',
            'role' => $profile['role'],
            'status' => $profile['status'],
        ];
    }

    /**
     * Evitar almacenar información del perfil en caché.
     */
    private function respond(
        array $data,
        int $status
    ): JsonResponse {
        return response()
            ->json($data, $status)
            ->header(
                'Cache-Control',
                'private, no-store'
            );
    }
}