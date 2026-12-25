<?php

return [
    'inject_assets' => env('FLUX_INJECT_ASSETS', true),

    'install_done' => env('FLUX_INSTALL_DONE', false),

    'license_key' => env('FLUX_LICENSE_KEY'),

    'composer_auth' => env('COMPOSER_AUTH'),

    'formal_salutation' => env('FLUX_FORMAL_SALUTATION', true),

    'flux_url' => env('FLUX_URL'),

    'rate_limit' => env('API_RATE_LIMIT', 60),

    'display_timezone' => env('FLUX_DISPLAY_TIMEZONE'),

    'octane' => [
        // FrankenPHP worker threads per instance. Unset keeps Octane's default (two per CPU).
        'workers' => env('OCTANE_WORKERS'),
    ],

    'meilisearch' => [
        'timeout' => (int) env('MEILISEARCH_TIMEOUT', 3),
    ],

    'scout' => [
        'queue' => env('SCOUT_QUEUE', true),
    ],

    'media' => [
        'conversion' => env('MEDIA_CONVERSIONS_DISK', 'public'),
        'disk' => env('MEDIA_DISK', 'local'),
        // Set to false before an update to keep existing files where they are: neither the update,
        // the daily run nor a change of the owner moves them. New files are not affected.
        'move_to_private_disk' => (bool) env('FLUX_MOVE_MEDIA_TO_PRIVATE_DISK', true),
        'max_image_pixels' => (int) env('FLUX_MEDIA_MAX_IMAGE_PIXELS', 40_000_000),
    ],

    'file_uploads' => [
        // Maximum size for chunked uploads. Accepts strings like "1G", "500M".
        'max_size' => env('FLUX_FILE_UPLOAD_MAX_SIZE', '1G'),

        // Validation rules applied to the assembled file at finalize time.
        // Falls back to `livewire.temporary_file_upload.rules` when null.
        'chunk_rules' => null,
    ],

    'mail' => [
        'max_message_size' => (int) env('FLUX_MAIL_MAX_MESSAGE_SIZE', 25 * 1024 * 1024),
        'sync_time_budget' => (int) env('FLUX_MAIL_SYNC_TIME_BUDGET', 300),
        'smtp_timeout' => (int) env('FLUX_MAIL_SMTP_TIMEOUT', 60),
    ],

    'vite' => [
        'reverb_app_key' => env('VITE_REVERB_APP_KEY', env('REVERB_APP_KEY')),
        'reverb_host' => env(
            'VITE_REVERB_HOST',
            'ws.' . str_replace(['https://', 'http://'], '', env('APP_URL'))
        ),
        'reverb_port' => env('VITE_REVERB_PORT', 443),
        'reverb_protocol' => env('VITE_REVERB_SCHEME', 'https'),
    ],

    'broadcasting' => [
        // The connections the "combined" broadcast connection sends every event to.
        'combined_connections' => explode(',', env('BROADCAST_COMBINED_CONNECTIONS', 'mercure,reverb')),

        // Events the Mercure hub keeps, so a client that slept can replay what it missed.
        'mercure_history_size' => (int) env('MERCURE_HISTORY_SIZE', 10000),

        'mercure_timeout' => (float) env('MERCURE_TIMEOUT', 2),
    ],

    'fcm' => [
        'credentials' => env('FCM_CREDENTIALS_PATH'),
    ],

    'settings' => [
        'cache' => env('SETTINGS_CACHE_ENABLED', true),
        'memo' => env('SETTINGS_CACHE_MEMO', true),
    ],
];
