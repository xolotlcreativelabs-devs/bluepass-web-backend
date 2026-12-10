<?php

namespace App\Services;

use InvalidArgumentException;

class PresentialBuyerService
{
    public const REGISTERED = 'registered';
    public const GUEST = 'guest';
    public const ANONYMOUS = 'anonymous';

    private const INTERNAL_PREFIX = 'bp-unassigned-';

    /**
     * Validar la modalidad y los datos del comprador.
     */
    public function normalize(array $input): array
    {
        $mode = $input['buyerMode'] ?? self::REGISTERED;

        if (!in_array($mode, [
            self::REGISTERED,
            self::GUEST,
            self::ANONYMOUS,
        ], true)) {
            throw new InvalidArgumentException(
                'La modalidad del comprador no es valida.'
            );
        }

        $allowed = match ($mode) {
            self::REGISTERED => [
                'buyerMode',
                'buyerId',
                'items',
            ],
            self::GUEST => [
                'buyerMode',
                'buyerName',
                'buyerEmail',
                'items',
            ],
            self::ANONYMOUS => [
                'buyerMode',
                'items',
            ],
        };

        if (array_diff(array_keys($input), $allowed) !== []) {
            throw new InvalidArgumentException(
                'La modalidad contiene campos no autorizados.'
            );
        }

        if ($mode === self::REGISTERED) {
            $buyerId = $input['buyerId'] ?? null;

            if (
                !$this->validId($buyerId) ||
                self::isInternalId($buyerId)
            ) {
                throw new InvalidArgumentException(
                    'El identificador del comprador no es valido.'
                );
            }

            return [
                'mode' => $mode,
                'id' => $buyerId,
                'name' => '',
                'email' => '',
            ];
        }

        if ($mode === self::GUEST) {
            $name = $input['buyerName'] ?? '';
            $email = $input['buyerEmail'] ?? null;

            if (!is_string($name)) {
                throw new InvalidArgumentException(
                    'El nombre del comprador no es valido.'
                );
            }

            $name = trim($name);

            if (
                mb_strlen($name) > 150 ||
                preg_match('/[\x00-\x1F\x7F]/', $name) === 1
            ) {
                throw new InvalidArgumentException(
                    'El nombre del comprador no es valido.'
                );
            }

            return [
                'mode' => $mode,
                'id' => null,
                'name' => $name !== '' ? $name : 'Invitado',
                'email' => $this->normalizeEmail($email),
            ];
        }

        return [
            'mode' => self::ANONYMOUS,
            'id' => null,
            'name' => 'Comprador presencial',
            'email' => '',
        ];
    }

    /**
     * Normalizar correos para comparar compras y cuentas.
     */
    public function normalizeEmail(mixed $email): string
    {
        if (!is_string($email)) {
            throw new InvalidArgumentException(
                'El correo electronico es obligatorio.'
            );
        }

        $email = strtolower(trim($email));

        if (
            $email === '' ||
            strlen($email) > 254 ||
            filter_var(
                $email,
                FILTER_VALIDATE_EMAIL
            ) === false
        ) {
            throw new InvalidArgumentException(
                'El correo electronico no es valido.'
            );
        }

        return $email;
    }

    /**
     * Obtener el identificador interno de un pedido
     * que todavia no pertenece a una cuenta.
     */
    public function internalId(string $orderId): string
    {
        if (!$this->validId($orderId)) {
            throw new InvalidArgumentException(
                'El identificador del pedido no es valido.'
            );
        }

        return self::INTERNAL_PREFIX . hash(
            'sha256',
            'presential-buyer:' . $orderId
        );
    }

    /**
     * Identificar referencias internas sin cuenta.
     */
    public static function isInternalId(mixed $id): bool
    {
        return is_string($id) &&
            str_starts_with($id, self::INTERNAL_PREFIX);
    }

    /**
     * Preparar los datos de un comprador sin cuenta.
     */
    public function unassignedBuyer(
        array $buyer,
        string $orderId
    ): array {
        $mode = $buyer['mode'] ?? null;

        if (!in_array($mode, [
            self::GUEST,
            self::ANONYMOUS,
        ], true)) {
            throw new InvalidArgumentException(
                'La modalidad no admite compradores sin cuenta.'
            );
        }

        $name = $buyer['name'] ?? null;

        if (
            !is_string($name) ||
            trim($name) === '' ||
            mb_strlen($name) > 150 ||
            preg_match('/[\x00-\x1F\x7F]/', $name) === 1
        ) {
            throw new InvalidArgumentException(
                'Los datos del comprador no son validos.'
            );
        }

        $email = $mode === self::GUEST
            ? $this->normalizeEmail($buyer['email'] ?? null)
            : '';

        return [
            'id' => $this->internalId($orderId),
            'name' => $name,
            'email' => $email,
        ];
    }

    /**
     * Generar una huella estable de los datos originales
     * para comprobar solicitudes repetidas.
     */
    public function fingerprint(array $buyer): string
    {
        return hash('sha256', json_encode([
            'mode' => $buyer['mode'] ?? null,
            'id' => $buyer['id'] ?? null,
            'name' => $buyer['name'] ?? '',
            'email' => $buyer['email'] ?? '',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Comprobar que un pedido sin cuenta conserva
     * sus datos internos originales.
     */
    public function validUnassignedOrder(
        array $order,
        string $orderId
    ): bool {
        $mode = $order['buyerMode'] ?? null;

        if (
            ($order['channel'] ?? null) !== 'presencial' ||
            !in_array($mode, [
                self::GUEST,
                self::ANONYMOUS,
            ], true)
        ) {
            return false;
        }

        $internalId = $this->internalId($orderId);
        $buyer = $order['buyer'] ?? null;

        if (
            ($order['userId'] ?? null) !== $internalId ||
            !is_array($buyer) ||
            ($buyer['id'] ?? null) !== $internalId ||
            ($order['claimedAt'] ?? null) !== null
        ) {
            return false;
        }

        try {
            $expected = $this->unassignedBuyer([
                'mode' => $mode,
                'name' => $buyer['name'] ?? null,
                'email' => $buyer['email'] ?? null,
            ], $orderId);

            return $expected === [
                'id' => $buyer['id'] ?? null,
                'name' => $buyer['name'] ?? null,
                'email' => $buyer['email'] ?? null,
            ];
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    private function validId(mixed $id): bool
    {
        return is_string($id) &&
            preg_match(
                '/\A[A-Za-z0-9_-]{1,128}\z/',
                $id
            ) === 1;
    }
}
