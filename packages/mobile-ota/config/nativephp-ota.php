<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Launch Update Mode
    |--------------------------------------------------------------------------
    |
    | Controls automatic OTA checks when the mobile app boots:
    | - 'manual' : Only check when the application calls Ota::check() explicitly.
    | - 'prompt' : Check asynchronously on launch and show a native prompt dialog.
    | - 'silent' : Check and stage verified updates silently in the background.
    |
    */
    'mode' => env('NATIVEPHP_OTA_MODE', 'manual'),

    /*
    |--------------------------------------------------------------------------
    | Static S3/R2 Manifest Endpoint
    |--------------------------------------------------------------------------
    |
    | Public base URL for the OTA bucket (e.g. https://ota.nanika.moe) or a
    | direct manifest.json URL. If the publisher uses OTA_S3_PREFIX, the base
    | URL includes it (e.g. https://ota.nanika.moe/reelflux-ota).
    |
    */
    'endpoint' => env('NATIVEPHP_OTA_ENDPOINT', ''),

    /*
    |--------------------------------------------------------------------------
    | Project & Release Channel (Arc)
    |--------------------------------------------------------------------------
    */
    'project' => env('NATIVEPHP_OTA_PROJECT', 'reelflux-mobile'),

    'arc' => env('NATIVEPHP_OTA_ARC', 'production'),

    /*
    |--------------------------------------------------------------------------
    | Shell Identity Overrides
    |--------------------------------------------------------------------------
    |
    | Optional overrides. Native builds stamp the compiled shell fingerprint
    | and build timestamp automatically during the copy_assets hook.
    |
    */
    'fingerprint' => env('NATIVEPHP_OTA_FINGERPRINT', ''),

    'algorithm' => env('NATIVEPHP_OTA_FINGERPRINT_ALGORITHM', '1'),

    'token' => env('NATIVEPHP_OTA_TOKEN', ''),

    'shell_built_at' => env('NATIVEPHP_OTA_SHELL_BUILT_AT', ''),
];
