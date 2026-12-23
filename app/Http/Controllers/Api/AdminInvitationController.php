<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AdminInvitationSecurity;
use App\Services\AdminInvitationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use App\Services\AdminInvitationValidationLimiter;
use Kreait\Firebase\Contract\Auth;
use Kreait\Firebase\Exception\Auth\UserNotFound;
use Throwable;

final class AdminInvitationController extends Controller
{
    public function __construct(
        private AdminInvitationService $invitations,
        private Auth $auth,
        private AdminInvitationValidationLimiter $validationLimiter
    ) {}

    private function respond(array $data): JsonResponse
    {
        $status = $data['httpStatus'] ?? 200;

        unset($data['httpStatus']);

        $response = response()->json($data, $status);

        $response->headers->set(
            'Cache-Control',
            'private, no-store, no-cache, must-revalidate'
        );

        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        if ($status === 429 && isset($data['retryAfter'])) {
            $response->headers->set(
                'Retry-After',
                (string) $data['retryAfter']
            );
        }

        return $response;
    }

    private function error(
        int $status,
        string $message
    ): JsonResponse {
        return $this->respond([
            'httpStatus' => $status,
            'message' => $message,
        ]);
    }

    private function enabled(): bool
    {
        return (bool) config(
            'bluepass_admin_invitations.enabled',
            false
        );
    }

    private function identity(Request $request): ?array
    {
        try {
            return AdminInvitationSecurity::verifiedIdentity(
                $request,
                $this->auth
            );
        } catch (Throwable) {
            return null;
        }
    }

    private function adminIdentity(Request $request): ?array
    {
        $identity = $this->identity($request);

        if (
            $identity === null ||
            $request->attributes->get('firebase_role') !== 'admin' ||
            $request->attributes->get('firebase_uid') !== $identity['uid']
        ) {
            return null;
        }

        return $identity;
    }

    private function validFields(
        Request $request,
        array $allowed
    ): bool {
        return $request->query() === [] &&
            array_diff(
                array_keys($request->all()),
                $allowed
            ) === [];
    }

    private function validationLimit(
        Request $request
    ): ?JsonResponse {
        try {
            $decision = $this->validationLimiter->consume(
                (string) $request->ip(),
                $request->input('token')
            );

            if ($decision['allowed']) {
                return null;
            }

            return $this->respond([
                'httpStatus' => 429,
                'message' => 'Demasiados intentos. Intentalo mas tarde.',
                'code' => 'ADMIN_INVITATION_VALIDATION_LIMIT',
                'limit' => $decision['limit'],
                'remaining' => 0,
                'retryAfter' => $decision['retryAfter'],
            ]);
        } catch (Throwable) {
            return $this->error(
                503,
                'No fue posible verificar los limites de seguridad.'
            );
        }
    }

    public function store(Request $request): JsonResponse
    {
        if (!$this->enabled()) {
            return $this->error(503, 'Invitaciones no disponibles.');
        }

        $identity = $this->adminIdentity($request);

        if ($identity === null) {
            return $this->error(
                403,
                'Debes autenticarte nuevamente como administrador.'
            );
        }

        $email = AdminInvitationSecurity::normalizeEmail(
            $request->input('email')
        );

        if (
            !$this->validFields($request, ['email']) ||
            $email === null
        ) {
            return $this->error(422, 'Correo electronico invalido.');
        }

        try {
            $recipientUid = null;

            try {
                $recipient = $this->auth->getUserByEmail($email);

                if (
                    $recipient->disabled ||
                    !$recipient->emailVerified ||
                    !AdminInvitationSecurity::validId($recipient->uid)
                ) {
                    return $this->error(
                        409,
                        'El correo no puede recibir una invitacion administrativa.'
                    );
                }

                $recipientUid = $recipient->uid;
            } catch (UserNotFound) {
                // El destinatario puede recibir una invitacion.
            }

            $token = AdminInvitationSecurity::generateToken();

            $url = AdminInvitationSecurity::registrationUrl($token);

            $result = $this->invitations->create(
                $identity['uid'],
                $email,
                $token,
                $recipientUid
            );

            if ($result['httpStatus'] !== 201) {
                return $this->respond($result);
            }

            try {
                $message = "Has recibido una invitacion para crear "
                    . "una cuenta administrativa en BluePass.\n\n"
                    . "La invitacion es personal, de un solo uso "
                    . "y tiene una vigencia de 15 minutos.\n\n"
                    . "Abre el siguiente enlace:\n"
                    . $url
                    . "\n\nSi no esperabas esta invitacion, "
                    . "ignora este mensaje.";

                Mail::raw(
                    $message,
                    static function ($mail) use ($email): void {
                        $mail->to($email)
                            ->subject('Invitacion administrativa BluePass');
                    }
                );
            } catch (Throwable) {
                $this->invitations->revoke(
                    $identity['uid'],
                    $result['invitation']['id'],
                    true
                );

                return $this->respond([
                    'httpStatus' => 503,
                    'message' => 'No fue posible enviar la invitacion.',
                    'code' => 'ADMIN_INVITATION_DELIVERY_FAILED',
                ]);
            }

            $result['message'] = 'Invitacion enviada correctamente.';

            return $this->respond($result);
        } catch (Throwable) {
            return $this->error(
                503,
                'No fue posible procesar la invitacion.'
            );
        }
    }

    public function index(Request $request): JsonResponse
    {
        if (!$this->enabled()) {
            return $this->error(503, 'Invitaciones no disponibles.');
        }

        $uid = $request->attributes->get('firebase_uid');

        if (
            !AdminInvitationSecurity::validId($uid) ||
            $request->attributes->get('firebase_role') !== 'admin'
        ) {
            return $this->error(403, 'Acceso no autorizado.');
        }

        if (!$this->validFields($request, [])) {
            return $this->error(422, 'Parametros invalidos.');
        }

        try {
            return $this->respond(
                $this->invitations->index($uid)
            );
        } catch (Throwable) {
            return $this->error(
                503,
                'No fue posible consultar las invitaciones.'
            );
        }
    }

    public function destroy(
        Request $request,
        string $id
    ): JsonResponse {
        if (!$this->enabled()) {
            return $this->error(503, 'Invitaciones no disponibles.');
        }

        $identity = $this->adminIdentity($request);

        if ($identity === null) {
            return $this->error(403, 'Autenticacion reciente requerida.');
        }

        if (
            !AdminInvitationSecurity::validToken($id) ||
            !$this->validFields($request, [])
        ) {
            return $this->error(422, 'Solicitud invalida.');
        }

        try {
            return $this->respond(
                $this->invitations->revoke(
                    $identity['uid'],
                    $id
                )
            );
        } catch (Throwable) {
            return $this->error(
                503,
                'No fue posible cancelar la invitacion.'
            );
        }
    }

    public function validateInvitation(
        Request $request
    ): JsonResponse {
        if (!$this->enabled()) {
            return $this->error(503, 'Invitaciones no disponibles.');
        }

        if ($blocked = $this->validationLimit($request)) {
            return $blocked;
        }

        $token = $request->input('token');

        if (
            !$this->validFields($request, ['token']) ||
            !AdminInvitationSecurity::validToken($token)
        ) {
            return $this->error(422, 'Invitacion invalida.');
        }

        try {
            return $this->respond(
                $this->invitations->validateToken($token)
            );
        } catch (Throwable) {
            return $this->error(
                503,
                'No fue posible validar la invitacion.'
            );
        }
    }

    public function accept(Request $request): JsonResponse
    {
        if (!$this->enabled()) {
            return $this->error(503, 'Invitaciones no disponibles.');
        }

        if ($blocked = $this->validationLimit($request)) {
            return $blocked;
        }

        $token = $request->input('token');
        $name = $request->input('name');

        if (
            !$this->validFields($request, ['token', 'name']) ||
            !AdminInvitationSecurity::validToken($token) ||
            !is_string($name) ||
            mb_strlen(trim($name)) < 2 ||
            mb_strlen(trim($name)) > 150 ||
            preg_match('/[\x00-\x1F\x7F]/', $name)
        ) {
            return $this->error(422, 'Datos de registro invalidos.');
        }

        $identity = $this->identity($request);

        if ($identity === null) {
            return $this->error(
                403,
                'Se requiere un correo verificado y autenticacion reciente.'
            );
        }

        try {
            return $this->respond(
                $this->invitations->accept(
                    $token,
                    $identity,
                    trim($name)
                )
            );
        } catch (Throwable) {
            return $this->error(
                503,
                'No fue posible aceptar la invitacion.'
            );
        }
    }
}
