<?php

namespace App\Services;

use DomainException;

class PresentialSalesEnvironment
{
    public static function isSimulation(): bool
    {
        return app()->environment(['local', 'testing']) &&
            getenv('FIRESTORE_EMULATOR_HOST') === '127.0.0.1:8080' &&
            getenv('GOOGLE_CLOUD_PROJECT') === 'demo-bluepass-hu04';
    }

    private static function realEnvironmentAllowed(): bool
    {
        $emulator = getenv('FIRESTORE_EMULATOR_HOST');

        if ($emulator !== false && $emulator !== '') {
            return false;
        }

        return !app()->environment('testing');
    }

    public static function isEnabled(): bool
    {
        if (self::isSimulation()) {
            return true;
        }

        return self::realEnvironmentAllowed() &&
            config(
                'bluepass.presential_sales_enabled',
                false
            ) === true;
    }

    public static function guestSalesEnabled(): bool
    {
        if (self::isSimulation()) {
            return true;
        }

        return self::isEnabled() &&
            config(
                'bluepass.presential_guest_sales_enabled',
                false
            ) === true;
    }

    public static function purchaseRecoveryEnabled(): bool
    {
        if (self::isSimulation()) {
            return true;
        }

        return self::realEnvironmentAllowed() &&
            config(
                'bluepass.presential_purchase_recovery_enabled',
                false
            ) === true;
    }

    public static function ensureEnabled(): void
    {
        if (!self::isEnabled()) {
            throw new DomainException(
                'Las ventas presenciales no estan habilitadas.',
                503
            );
        }
    }

    public static function ensureGuestSalesEnabled(): void
    {
        if (!self::guestSalesEnabled()) {
            throw new DomainException(
                'Las ventas sin cuenta no estan habilitadas.',
                503
            );
        }
    }

    public static function ensurePurchaseRecoveryEnabled(): void
    {
        if (!self::purchaseRecoveryEnabled()) {
            throw new DomainException(
                'La recuperacion de compras no esta habilitada.',
                503
            );
        }
    }
}
