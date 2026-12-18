<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\FirebaseIdentityService;
use App\Services\PresentialBuyerService;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Kreait\Firebase\Contract\Auth;
use Kreait\Firebase\Exception\Auth\FailedToVerifyToken;
use Kreait\Firebase\Exception\Auth\RevokedIdToken;
use Throwable;

class AuthController extends Controller
{
    private const VALID_ROLES = [
        'customer',
        'seller',
        'staff',
        'admin',
    ];

    /**
     * Validar el inicio de sesion mediante Firebase.
     * Compatible con correo, contrasena y Google.
     */
    public function session(
        Request $request,
        Auth $auth,
        FirestoreClient $firestore
    ): JsonResponse {
        $data = $request->validate([
            'idToken' => ['required', 'string'],
        ]);

        try {
            try {
                $identity = app(FirebaseIdentityService::class)
                    ->verify(
                        $auth,
                        $data['idToken']
                    );

            } catch (
                FailedToVerifyToken |
                RevokedIdToken $e
            ) {
                return $this->respond([
                    'message' => 'Token de autenticación inválido, expirado o revocado.',
                ], 401);
            }

            $claims = $identity['claims'];

            // Identidad obtenida exclusivamente del token.
            $uid = $claims->get('sub');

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

            // Impedir el acceso mediante identidades internas.
            if (PresentialBuyerService::isInternalId($uid)) {
                return $this->respond([
                    'message' => 'Identidad no autorizada.',
                ], 403);
            }

            // Consultar el proveedor del token verificado.
            $firebaseClaims = $claims->get(
                'firebase',
                []
            );

            $provider = is_array($firebaseClaims)
                ? ($firebaseClaims['sign_in_provider'] ?? null)
                : null;

            $isGoogle = $provider === 'google.com';

            // Consultar la cuenta real de Firebase Authentication.
            $firebaseUser = $identity['user'];

            if ($firebaseUser->disabled) {
                return $this->respond([
                    'message' => 'La cuenta está deshabilitada.',
                ], 403);
            }

            if (!$firebaseUser->emailVerified) {
                return $this->respond([
                    'message' => 'Debes verificar tu correo electrónico.',
                ], 403);
            }

            $email = $firebaseUser->email;

            if (
                !is_string($email) ||
                $email === ''
            ) {
                return $this->respond([
                    'message' => 'La cuenta no tiene un correo válido.',
                ], 422);
            }

            if (
                $isGoogle &&
                filter_var(
                    $email,
                    FILTER_VALIDATE_EMAIL
                ) === false
            ) {
                return $this->respond([
                    'message' => 'La cuenta no tiene un correo válido.',
                ], 422);
            }

            // Consultar el perfil usando el UID.
            $snapshot = $firestore
                ->collection('users')
                ->document($uid)
                ->snapshot();

            if (!$snapshot->exists()) {
                // Mantener el comportamiento anterior
                // para correo y contrasena.
                if (!$isGoogle) {
                    return $this->respond([
                        'message' => 'No existe un perfil registrado en BluePass.',
                    ], 404);
                }

                // Google autenticado, pero sin perfil BluePass.
                // No crear perfiles automaticamente.
                $name = $firebaseUser->displayName;

                $name = is_string($name)
                    ? trim($name)
                    : '';

                if (mb_strlen($name) > 100) {
                    $name = mb_substr(
                        $name,
                        0,
                        100
                    );
                }

                if (mb_strlen($name) < 2) {
                    $name = '';
                }

                return $this->respond([
                    'message' => 'Completa tu registro en BluePass.',
                    'code' => 'REGISTRATION_REQUIRED',
                    'registrationRequired' => true,
                    'provider' => 'google.com',
                    'registrationData' => [
                        'name' => $name,
                        'email' => $email,
                        'emailVerified' => true,
                    ],
                ], 404);
            }

            $profile = $snapshot->data();


            if (!is_array($profile)) {
                return $this->respond([
                    'message' => 'No fue posible obtener el perfil.',
                ], 500);
            }

            // Verificar que el perfil corresponda al UID.
            if (
                ($profile['authSubject'] ?? null)
                    !== $uid
            ) {
                return $this->respond([
                    'message' => 'El perfil no coincide con la identidad.',
                ], 403);
            }

            // Respetar suspensiones y estados administrativos.
            if (
                ($profile['status'] ?? null)
                    !== 'active'
            ) {
                return $this->respond([
                    'message' => 'La cuenta no está activa.',
                ], 403);
            }

            $role = $profile['role'] ?? null;

            if (
                !is_string($role) ||
                !in_array(
                    $role,
                    self::VALID_ROLES,
                    true
                )
            ) {
                return $this->respond([
                    'message' => 'El usuario no tiene un rol válido.',
                ], 403);
            }

            if (
                !is_string($profile['name'] ?? null) ||
                !is_string($profile['email'] ?? null) ||
                trim($profile['name']) === '' ||
                trim($profile['email']) === ''
            ) {
                return $this->respond([
                    'message' => 'El perfil del usuario está incompleto.',
                ], 409);
            }

            // Mantener el contrato de inicio de sesion existente.
            return $this->respond([
                'message' => 'Identidad verificada correctamente.',
                'user' => [
                    'id' => $uid,
                    'name' => $profile['name'],
                    'email' => $profile['email'],
                    'role' => $role,
                    'status' => $profile['status'],
                ],
            ], 200);

        } catch (Throwable $e) {
            Log::error(
                'Error de autenticación BluePass',
                [
                    'exception' => get_class($e),
                ]
            );

            return $this->respond([
                'message' => 'No fue posible procesar la autenticación.',
            ], 500);
        }
    }

    /**
     * Revocar los tokens de actualizacion.
     */
    public function logout(
        Request $request,
        Auth $auth
    ): JsonResponse {
        $data = $request->validate([
            'idToken' => ['required', 'string'],
        ]);

        try {
            try {
                $verifiedToken = $auth->verifyIdToken(
                    $data['idToken'],
                    true
                );

            } catch (
                FailedToVerifyToken |
                RevokedIdToken $e
            ) {
                return response()->json([
                    'message' => 'Token de autenticación inválido, expirado o revocado.',
                ], 401);
            }

            $uid = $verifiedToken
                ->claims()
                ->get('sub');

            if (
                !is_string($uid) ||
                $uid === ''
            ) {
                return response()->json([
                    'message' => 'No se pudo identificar al usuario.',
                ], 401);
            }

            $auth->revokeRefreshTokens($uid);

            return response()->json([
                'message' => 'Se han revocado las sesiones del usuario.',
            ], 200);

        } catch (Throwable $e) {
            Log::error(
                'Error al cerrar sesiones de BluePass',
                [
                    'exception' => get_class($e),
                ]
            );

            return response()->json([
                'message' => 'No fue posible cerrar las sesiones.',
            ], 500);
        }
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