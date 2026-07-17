<?php

declare(strict_types=1);

use App\Services\SettingsService;

if (! function_exists('settings')) {
    /** Read a business setting. Cached, so calling it in a blade loop is cheap. */
    function settings(string $key, mixed $default = null): mixed
    {
        return app(SettingsService::class)->get($key, $default);
    }
}
