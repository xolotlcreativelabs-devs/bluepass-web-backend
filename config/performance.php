<?php

declare(strict_types=1);

return [

    'firestore' => [

        'transport' => env(
            'BLUEPASS_FIRESTORE_TRANSPORT',
            'rest'
        ),

        'self_signed_jwt' => env(
            'BLUEPASS_FIRESTORE_SELF_SIGNED_JWT',
            false
        ),

    ],

    'image_timing' => env(
        'BLUEPASS_IMAGE_TIMING',
        false
    ),

    'public_cache' => [

        'enabled' => env(
            'BLUEPASS_PUBLIC_CACHE_ENABLED',
            false
        ),

        'store' => env(
            'BLUEPASS_PUBLIC_CACHE_STORE',
            'file'
        ),

        'catalog_ttl' => 30,

        'news_ttl' => 30,

        'image_ttl' => 600,

        'max_image_bytes' => 5 * 1024 * 1024,

    ],

];
