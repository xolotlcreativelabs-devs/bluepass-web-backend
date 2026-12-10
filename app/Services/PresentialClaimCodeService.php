<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use RuntimeException;

class PresentialClaimCodeService
{
    /**
     * Generar una credencial privada de vinculacion.
     */
    public function generate(): array
    {
        $code = bin2hex(random_bytes(16));

        return [
            'hash' => hash('sha256', $code),
            'encrypted' => Crypt::encryptString($code),
        ];
    }

    /**
     * Normalizar el codigo introducido por el comprador.
     */
    public function normalize(mixed $code): ?string
    {
        if (!is_string($code) || strlen($code) > 64) {
            return null;
        }

        $code = strtolower(
            str_replace('-', '', trim($code))
        );

        return preg_match('/\A[a-f0-9]{32}\z/', $code) === 1
            ? $code
            : null;
    }

    /**
     * Verificar el codigo contra su huella almacenada.
     */
    public function verify(
        mixed $code,
        mixed $storedHash
    ): bool {
        $normalized = $this->normalize($code);

        if (
            $normalized === null ||
            !is_string($storedHash) ||
            preg_match(
                '/\A[a-f0-9]{64}\z/',
                $storedHash
            ) !== 1
        ) {
            return false;
        }

        return hash_equals(
            $storedHash,
            hash('sha256', $normalized)
        );
    }

    /**
     * Recuperar el codigo para su entrega autorizada.
     */
    public function printable(array $order): ?string
    {
        if (
            ($order['channel'] ?? null) !== 'presencial' ||
            ($order['buyerMode'] ?? null) !== 'anonymous' ||
            ($order['status'] ?? null) !== 'paid' ||
            ($order['claimedAt'] ?? null) !== null ||
            !PresentialBuyerService::isInternalId(
                $order['userId'] ?? null
            )
        ) {
            return null;
        }

        $encrypted = $order['claimCodeEncrypted'] ?? null;

        if (
            !is_string($encrypted) ||
            $encrypted === ''
        ) {
            throw new RuntimeException(
                'El codigo de vinculacion no esta disponible.'
            );
        }

        $code = Crypt::decryptString($encrypted);

        if (
            !$this->verify(
                $code,
                $order['claimCodeHash'] ?? null
            )
        ) {
            throw new RuntimeException(
                'El codigo de vinculacion es inconsistente.'
            );
        }

        return strtoupper(
            implode('-', str_split($code, 8))
        );
    }
}
