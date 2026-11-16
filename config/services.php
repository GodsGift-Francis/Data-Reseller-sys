<?php

declare(strict_types=1);

return [
    /*
     * These are fallbacks. The Settings page is the source of truth at runtime, so
     * the owner can rotate a token without a deploy. Env still works for CI and for
     * first boot before anything is saved.
     */
    'paystack' => [
        'secret' => env('PAYSTACK_SECRET_KEY'),
        'public' => env('PAYSTACK_PUBLIC_KEY'),
        'webhook_secret' => env('PAYSTACK_WEBHOOK_SECRET'),
    ],

    'whatsapp' => [
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        'token' => env('WHATSAPP_ACCESS_TOKEN'),
        'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),
    ],

    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'model' => env('AI_MODEL', 'claude-sonnet-4-6'),
    ],

    'n8n' => [
        'webhook' => env('N8N_WEBHOOK_URL'),
    ],

    'arkesel' => [
        'key' => env('ARKESEL_API_KEY'),
        'sender_id' => env('ARKESEL_SENDER_ID', 'Datari'),
    ],
];
