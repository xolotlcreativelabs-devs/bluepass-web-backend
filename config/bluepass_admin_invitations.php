<?php

declare(strict_types=1);

return [
    'enabled' => env('BLUEPASS_ADMIN_INVITATIONS_ENABLED', false),

    'registration_url' => env('BLUEPASS_ADMIN_INVITATION_URL'),

    'expiration_seconds' => 900,

    'rate_limits' => [
        'administrator' => [
            'short_window' => [
                'max_attempts' => 5,
                'seconds' => 1800,
            ],
            'daily_window' => [
                'max_attempts' => 20,
                'seconds' => 86400,
            ],
        ],

        'recipient' => [
            'resend_seconds' => 120,
            'max_active' => 1,
        ],

        'validation' => [
            'max_attempts' => 5,
            'seconds' => 900,
        ],

        'global' => [
            'max_attempts' => 100,
            'seconds' => 86400,
        ],
    ],

    'max_active_per_administrator' => 5,

    'recent_authentication_seconds' => 300,

    'token_bytes' => 32,
];