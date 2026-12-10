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

    public static function isEnabled(): bool
    {
        if (self::isSimulation()) {
            return true;
        }

        // No permitir conexiones ambiguas al emulador.
        $emulator = getenv('FIRESTORE_EMULATOR_HOST');

        if ($emulator !== false && $emulator !== '') {
            return false;
        }

        // Las pruebas automatizadas nunca deben operar
        // contra Firebase real.
        if (app()->environment('testing')) {
            return false;
        }

        return config(
            'bluepass.presential_sales_enabled',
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
}