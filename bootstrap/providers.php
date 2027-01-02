<?php

use App\Providers\AppServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\HorizonServiceProvider;

return [
    AdminPanelProvider::class,
    AppServiceProvider::class,
    HorizonServiceProvider::class,
];
