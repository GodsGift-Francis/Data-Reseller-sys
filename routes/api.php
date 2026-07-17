<?php

declare(strict_types=1);

use App\Http\Controllers\Api\CatalogueController;
use Illuminate\Support\Facades\Route;

Route::middleware('throttle:60,1')->group(function () {
    Route::get('/networks', [CatalogueController::class, 'networks']);
    Route::get('/products', [CatalogueController::class, 'index']);
});
