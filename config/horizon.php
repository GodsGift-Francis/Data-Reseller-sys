<?php

declare(strict_types=1);

use Illuminate\Support\Str;

return [
    'domain' => env('HORIZON_DOMAIN'),
    'path' => env('HORIZON_PATH', 'horizon'),
    'use' => 'default',
    'prefix' => env('HORIZON_PREFIX', 'datari_horizon:'),
    'middleware' => ['web'],

    'waits' => [
        /* A paid order sitting in the queue is a customer staring at their phone.
           Two minutes is already too long; alarm at one. */
        'redis:delivery' => 60,
        'redis:default' => 300,
    ],

    'trim' => [
        'recent' => 60,
        'pending' => 60,
        'completed' => 60,
        'recent_failed' => 10080,   // a week: long enough to investigate a bad night
        'failed' => 10080,
        'monitored' => 10080,
    ],

    'silenced' => [],
    'metrics' => ['trim_snapshots' => ['job' => 24, 'queue' => 24]],
    'fast_termination' => false,
    'memory_limit' => 128,

    'defaults' => [
        'delivery' => [
            'connection' => 'redis',
            'queue' => ['delivery'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 1,
            'maxTime' => 3600,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 4,
            'timeout' => 90,
            'nice' => 0,
        ],
        'default' => [
            'connection' => 'redis',
            'queue' => ['default', 'campaigns'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 1,
            'maxTime' => 3600,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 3,
            'timeout' => 900,
            'nice' => 5,
        ],
    ],

    'environments' => [
        'production' => [
            /* Delivery gets its own workers so a 5,000-recipient campaign can never
               queue behind a customer who has already paid. This separation is the
               single most important queue decision in the app. */
            'delivery' => ['minProcesses' => 2, 'maxProcesses' => 8],
            'default' => ['minProcesses' => 1, 'maxProcesses' => 4],
        ],

        'local' => [
            'delivery' => ['maxProcesses' => 2],
            'default' => ['maxProcesses' => 2],
        ],
    ],
];
