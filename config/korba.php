<?php

declare(strict_types=1);

return [
    // Sandbox is the default. Production sending requires a separate environment flag.
    'environment' => env('KORBA_ENVIRONMENT', 'sandbox'),
    'live_enabled' => filter_var(env('KORBA_LIVE_ENABLED', false), FILTER_VALIDATE_BOOL),
    // Retained for the read-only sandbox evaluation client.
    'sandbox_enabled' => env('KORBA_SANDBOX_ENABLED', false),
    'client_id' => env('KORBA_CLIENT_ID'),
    'client_key' => env('KORBA_CLIENT_KEY'),
    'secret_key' => env('KORBA_SECRET_KEY'),
    'callback_url' => env('KORBA_CALLBACK_URL'),
];
