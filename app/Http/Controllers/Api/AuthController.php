<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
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
     * Validar el inicio de sesión de un usuario registrado.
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
            // Verificar el token y su revocación.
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

            // Obtener el UID directamente del token.
            $uid = $verifiedToken->claims()->get('sub');

            if (!is_string($uid) || $uid === '') {
                return response()->json([
                    'message' => 'No se pudo identificar al usuario.',
                ], 401);
            }

            // Consultar la cuenta en Firebase Authentication.
            $firebaseUser = $auth->getUser($uid);

            if ($firebaseUser->disabled) {
                return response()->json([
                    'message' => 'La cuenta está deshabilitada.',
                ], 403);
            }

            // Exigir la verificación del correo electrónico.
            if (!$firebaseUser->emailVerified) {
                return response()->json([
                    'message' => 'Debes verificar tu correo electrónico.',
                ], 403);
            }

            $email = $firebaseUser->email;

            if (!is_string($email) || $email === '') {
                return response()->json([
                    'message' => 'La cuenta no tiene un correo válido.',
                ], 422);
            }

            // Consultar el perfil existente en Firestore.
            $snapshot = $firestore
                ->collection('users')
                ->document($uid)
                ->snapshot();

            // El inicio de sesión no debe crear usuarios.
            if (!$snapshot->exists()) {
                return response()->json([
                    'message' => 'No existe un perfil registrado en BluePass.',
                ], 404);
            }

            $profile = $snapshot->data();

            if (!is_array($profile)) {
                return response()->json([
                    'message' => 'No fue posible obtener el perfil.',
                ], 500);
            }

            // Comprobar la identidad del perfil.
            if (($profile['authSubject'] ?? null) !== $uid) {
                return response()->json([
                    'message' => 'El perfil no coincide con la identidad.',
                ], 403);
            }

            // Permitir únicamente cuentas activas.
            if (($profile['status'] ?? null) !== 'active') {
                return response()->json([
                    'message' => 'La cuenta no está activa.',
                ], 403);
            }

            // Validar el rol registrado en Firestore.
            $role = $profile['role'] ?? null;

            if (
                !is_string($role) ||
                !in_array(
                    $role,
                    self::VALID_ROLES,
                    true
                )
            ) {
                return response()->json([
                    'message' => 'El usuario no tiene un rol válido.',
                ], 403);
            }

            // Comprobar los datos básicos del perfil.
            if (
                !is_string($profile['name'] ?? null) ||
                !is_string($profile['email'] ?? null) ||
                trim($profile['name']) === '' ||
                trim($profile['email']) === ''
            ) {
                return response()->json([
                    'message' => 'El perfil del usuario está incompleto.',
                ], 409);
            }

            // Devolver exclusivamente los datos autorizados.
            return response()->json([
                'message' => 'Identidad verificada correctamente.',
                'user' => [
                    'id' => $uid,
                    'name' => $profile['name'],
                    'email' => $profile['email'],
                    'role' => $role,
                    'status' => $profile['status'],
                ],
            ], 200)->header(
                'Cache-Control',
                'private, no-store'
            );

        } catch (Throwable $e) {
            Log::error('Error de autenticación BluePass', [
                'exception' => get_class($e),
            ]);

            return response()->json([
                'message' => 'No fue posible procesar la autenticación.',
            ], 500);
        }
    }

    /**
     * Revocar los tokens de actualización del usuario autenticado.
     *
     * Esta operación afecta a todas sus sesiones.
     */
    public function logout(
        Request $request,
        Auth $auth
    ): JsonResponse {
        $data = $request->validate([
            'idToken' => ['required', 'string'],
        ]);

        try {
            // Verificar el token y su revocación.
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

            // Obtener el UID directamente del token verificado.
            $uid = $verifiedToken->claims()->get('sub');

            if (!is_string($uid) || $uid === '') {
                return response()->json([
                    'message' => 'No se pudo identificar al usuario.',
                ], 401);
            }

            // Revocar las sesiones de Firebase.
            $auth->revokeRefreshTokens($uid);

            return response()->json([
                'message' => 'Se han revocado las sesiones del usuario.',
            ], 200);

        } catch (Throwable $e) {
            Log::error('Error al cerrar sesiones de BluePass', [
                'exception' => get_class($e),
            ]);

            return response()->json([
                'message' => 'No fue posible cerrar las sesiones.',
            ], 500);
        }
    }
}