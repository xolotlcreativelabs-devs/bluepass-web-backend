<?php

namespace App\Services;

use Google\Cloud\Firestore\FieldValue;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Kreait\Firebase\Contract\Auth;
use Kreait\Firebase\Exception\Auth\FailedToVerifyToken;
use Kreait\Firebase\Exception\Auth\RevokedIdToken;
use RuntimeException;
use Throwable;

class AccountRegistrationService
{
    public function registerCustomer(
        array $data,
        Auth $auth,
        FirestoreClient $firestore
    ): JsonResponse {
        return $this->register(
            $data,
            $auth,
            $firestore,
            'customer',
            'active'
        );
    }

    public function registerSeller(
        array $data,
        Auth $auth,
        FirestoreClient $firestore
    ): JsonResponse {
        return $this->register(
            $data,
            $auth,
            $firestore,
            'seller',
            'inactive'
        );
    }

    private function register(
        array $data,
        Auth $auth,
        FirestoreClient $firestore,
        string $role,
        string $status
    ): JsonResponse {
        $uid = null;

        try {
            try {
                $verifiedToken = $auth->verifyIdToken(
                    $data['idToken'],
                    true
                );
            } catch (
                FailedToVerifyToken |
                RevokedIdToken $exception
            ) {
                return $this->respond([
                    'message' => 'Token de autenticación inválido, expirado o revocado.',
                ], 401);
            }

            $uid = $verifiedToken->claims()->get('sub');

            if (
                !is_string($uid) ||
                preg_match(
                    '/\A[A-Za-z0-9_-]{1,128}\z/',
                    $uid
                ) !== 1
            ) {
                return $this->respond([
                    'message' => 'No se pudo identificar al usuario.',
                ], 401);
            }

            if (PresentialBuyerService::isInternalId($uid)) {
                return $this->respond([
                    'message' => 'Identidad no autorizada.',
                ], 403);
            }

            $firebaseUser = $auth->getUser($uid);

            if ($firebaseUser->disabled) {
                return $this->respond([
                    'message' => 'La cuenta está deshabilitada.',
                ], 403);
            }

            $email = $firebaseUser->email;

            if (!is_string($email) || $email === '') {
                return $this->respond([
                    'message' => 'La cuenta no tiene un correo válido.',
                ], 422);
            }

            if (
                $role === 'seller' &&
                filter_var(
                    $email,
                    FILTER_VALIDATE_EMAIL
                ) === false
            ) {
                return $this->respond([
                    'message' => 'La cuenta no tiene un correo válido.',
                ], 422);
            }

            $document = $firestore
                ->collection('users')
                ->document($uid);

            if ($document->snapshot()->exists()) {
                return $this->duplicate();
            }

            $profile = [
                'name' => trim($data['name']),
                'email' => $email,
                'role' => $role,
                'status' => $status,
                'authSubject' => $uid,
                'createdAt' => FieldValue::serverTimestamp(),
                'updatedAt' => FieldValue::serverTimestamp(),
            ];

            $auditData = (new AuditLogger())
                ->prepareAccountLifecycle(
                    'account_registration',
                    $uid
                );

            if ($auditData === null) {
                throw new RuntimeException(
                    'No fue posible preparar la auditoría de registro.'
                );
            }

            // El rol procede exclusivamente del flujo
            // seleccionado por el backend.
            $auditData['actorRole'] = $role;

            $auditDocument = $firestore
                ->collection('audit_logs')
                ->newDocument();

            if ($role === 'customer') {
                // Conservar el contrato de HU-01.
                \App\Services\FirestoreProtectedTransactionRunner::run($firestore,
                    function (Transaction $transaction) use (
                        $document,
                        $profile,
                        $auditDocument,
                        $auditData
                    ): void {
                        $transaction->create(
                            $document,
                            $profile
                        );

                        $transaction->create(
                            $auditDocument,
                            $auditData
                        );
                    }
                );
            } else {
                // Evitar duplicados y cambios de rol
                // mediante registros simultáneos.
                $created = (new FirestoreTransactionService())
                    ->run(
                        $firestore,
                        function (Transaction $transaction) use (
                            $document,
                            $profile,
                            $auditDocument,
                            $auditData
                        ): bool {
                            if (
                                $transaction
                                    ->snapshot($document)
                                    ->exists()
                            ) {
                                return false;
                            }

                            $transaction->create(
                                $document,
                                $profile
                            );

                            $transaction->create(
                                $auditDocument,
                                $auditData
                            );

                            return true;
                        }
                    );

                if (!$created) {
                    return $this->duplicate();
                }
            }

            $response = [
                'message' => $role === 'customer'
                    ? 'Cliente registrado correctamente.'
                    : 'Vendedor registrado correctamente.',

                'emailVerificationRequired' =>
                    !$firebaseUser->emailVerified,

                'user' => [
                    'id' => $uid,
                    'name' => $profile['name'],
                    'email' => $profile['email'],
                    'role' => $profile['role'],
                    'status' => $profile['status'],
                ],
            ];

            if ($role === 'seller') {
                $response['activationRequired'] = true;
            }

            return $this->respond(
                $response,
                201
            );

        } catch (Throwable $exception) {
            // Si otro proceso completó el registro,
            // no sobrescribir el perfil existente.
            if (
                $role === 'seller' &&
                isset($document)
            ) {
                try {
                    if ($document->snapshot()->exists()) {
                        return $this->duplicate();
                    }
                } catch (Throwable) {
                    // Conservar el manejo del error original.
                }
            }

            (new AuditErrorService())->record(
                $firestore,
                'account_registration',
                'users',
                is_string($uid) ? $uid : null,
                is_string($uid) ? $uid : null,
                null,
                $exception
            );

            Log::error(
                'Error al registrar una cuenta BluePass',
                [
                    'exception' => get_class($exception),
                    'registrationType' => $role,
                ]
            );

            return $this->respond([
                'message' => 'No fue posible completar el registro.',
            ], 500);
        }
    }

    private function duplicate(): JsonResponse
    {
        return $this->respond([
            'message' => 'El usuario ya está registrado en BluePass.',
        ], 409);
    }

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