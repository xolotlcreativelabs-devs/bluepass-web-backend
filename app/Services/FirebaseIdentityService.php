<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeInterface;
use Kreait\Firebase\Contract\Auth;
use Kreait\Firebase\Exception\Auth\FailedToVerifyToken;
use Kreait\Firebase\Exception\Auth\RevokedIdToken;
use Throwable;

final class FirebaseIdentityService
{
    public function verify(
        Auth $auth,
        #[\SensitiveParameter] string $idToken
    ): array {
        if (trim($idToken) === '') {
            throw new FailedToVerifyToken(
                'Token de autenticacion requerido.'
            );
        }

        // Validar firma, expiracion, audiencia y emisor.
        $token = $auth->verifyIdToken($idToken, false);

        $claims = $token->claims();

        $uid = $claims->get('sub', null);

        if (
            !is_string($uid) ||
            trim($uid) === '' ||
            strlen($uid) > 128
        ) {
            throw new FailedToVerifyToken(
                'Identidad de usuario invalida.'
            );
        }

        $authenticatedAt = $this->readTimestamp(
            $claims->get('auth_time', null)
        );

        if (
            $authenticatedAt === null ||
            $authenticatedAt <= 0 ||
            $authenticatedAt > time()
        ) {
            throw new FailedToVerifyToken(
                'Fecha de autenticacion invalida.'
            );
        }

        // Obtener la cuenta actual mediante una sola consulta.
        try {
            $user = $auth->getUser($uid);
        } catch (Throwable $exception) {
            throw new FailedToVerifyToken(
                'No fue posible verificar la cuenta.',
                0,
                $exception
            );
        }

        if ($user->uid !== $uid) {
            throw new FailedToVerifyToken(
                'La identidad de la cuenta no coincide.'
            );
        }

        $validSince = $user->tokensValidAfterTime;

        // Mantener la comprobacion de revocacion del SDK.
        if (
            $validSince instanceof DateTimeImmutable &&
            $authenticatedAt < $validSince->getTimestamp()
        ) {
            throw new RevokedIdToken($token);
        }

        return [
            'uid' => $uid,
            'token' => $token,
            'claims' => $claims,
            'user' => $user,
        ];
    }

    private function readTimestamp(mixed $value): ?int
    {
        if ($value instanceof DateTimeInterface) {
            return $value->getTimestamp();
        }

        if (is_int($value)) {
            return $value;
        }

        return null;
    }
}