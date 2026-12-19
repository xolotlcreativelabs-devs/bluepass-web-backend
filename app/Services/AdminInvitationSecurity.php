<?php

declare(strict_types=1);

namespace App\Services;

use Google\Cloud\Firestore\FieldValue;
use Illuminate\Http\Request;
use Kreait\Firebase\Contract\Auth;
use DateTimeInterface;
use InvalidArgumentException;

final class AdminInvitationSecurity
{
    public static function validId(mixed $id): bool
    {
        return is_string($id) &&
            preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $id) === 1;
    }

    public static function normalizeEmail(mixed $email): ?string
    {
        if (!is_string($email)) {
            return null;
        }

        $email = strtolower(trim($email));

        if (
            strlen($email) > 254 ||
            !filter_var($email, FILTER_VALIDATE_EMAIL)
        ) {
            return null;
        }

        return $email;
    }

    public static function generateToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function validToken(mixed $token): bool
    {
        return is_string($token) &&
            preg_match('/\A[a-f0-9]{64}\z/', $token) === 1;
    }

    public static function tokenHash(string $token): string
    {
        if (!self::validToken($token)) {
            throw new InvalidArgumentException('Token invalido.');
        }

        return hash('sha256', $token);
    }

    public static function matchesToken(
        string $token,
        mixed $storedHash
    ): bool {
        return self::validToken($token) &&
            is_string($storedHash) &&
            preg_match('/\A[a-f0-9]{64}\z/', $storedHash) === 1 &&
            hash_equals($storedHash, self::tokenHash($token));
    }

    public static function activeAdmin(
        string $uid,
        mixed $profile
    ): bool {
        return self::validId($uid) &&
            is_array($profile) &&
            ($profile['authSubject'] ?? null) === $uid &&
            ($profile['role'] ?? null) === 'admin' &&
            ($profile['status'] ?? null) === 'active';
    }

    public static function verifiedIdentity(
        Request $request,
        Auth $auth,
        bool $requireRecent = true
    ): ?array {
        $bearer = $request->bearerToken();

        if (!is_string($bearer) || $bearer === '') {
            return null;
        }

        // Verificar tambien la revocacion del token.
        $token = $auth->verifyIdToken($bearer, true);

        $claims = $token->claims();

        $uid = $claims->get('sub', null);

        if (
            !self::validId($uid) ||
            PresentialBuyerService::isInternalId($uid)
        ) {
            return null;
        }

        if ($requireRecent) {
            $authTime = $claims->get('auth_time', null);

            if ($authTime instanceof DateTimeInterface) {
                $authTime = $authTime->getTimestamp();
            }

            if (!is_int($authTime)) {
                return null;
            }

            $elapsed = time() - $authTime;

            if (
                $elapsed < -60 ||
                $elapsed > (int) config(
                    'bluepass_admin_invitations.recent_authentication_seconds',
                    300
                )
            ) {
                return null;
            }
        }

        $user = $auth->getUser($uid);

        if (
            $user->uid !== $uid ||
            $user->disabled ||
            !$user->emailVerified
        ) {
            return null;
        }

        $email = self::normalizeEmail($user->email);

        if ($email === null) {
            return null;
        }

        return [
            'uid' => $uid,
            'email' => $email,
        ];
    }

    public static function registrationUrl(
        string $token
    ): string {
        if (!self::validToken($token)) {
            throw new InvalidArgumentException('Token invalido.');
        }

        $url = config(
            'bluepass_admin_invitations.registration_url'
        );

        if (
            !is_string($url) ||
            !filter_var($url, FILTER_VALIDATE_URL)
        ) {
            throw new InvalidArgumentException(
                'URL de registro no configurada.'
            );
        }

        $parts = parse_url($url);

        if (
            ($parts['scheme'] ?? null) !== 'https' ||
            empty($parts['host']) ||
            isset($parts['user']) ||
            isset($parts['pass']) ||
            isset($parts['fragment']) ||
            isset($parts['query'])
        ) {
            throw new InvalidArgumentException(
                'URL de registro no segura.'
            );
        }

        // El fragmento evita enviar el token al servidor
        // web durante la carga inicial de la pagina.
        return $url . '#token=' . rawurlencode($token);
    }

    public static function audit(
        string $action,
        string $invitationId,
        string $actorId,
        string $result = 'success'
    ): array {
        if (
            !self::validId($invitationId) ||
            !self::validId($actorId) ||
            !in_array($action, [
                'admin_invitation_created',
                'admin_invitation_revoked',
                'admin_invitation_accepted',
                'admin_invitation_rate_limited',
                'admin_invitation_delivery_failed',
            ], true) ||
            !in_array($result, [
                'success',
                'blocked',
                'failed',
            ], true)
        ) {
            throw new InvalidArgumentException(
                'Auditoria de invitacion invalida.'
            );
        }

        return [
            'action' => $action,
            'resourceType' => 'adminInvitations',
            'resourceId' => $invitationId,
            'actorId' => $actorId,
            'actorRole' => 'admin',
            'changedFields' => ['status'],
            'result' => $result,
            'schemaVersion' => 1,
            'createdAt' => FieldValue::serverTimestamp(),
        ];
    }
}