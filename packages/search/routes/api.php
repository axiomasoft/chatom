<?php

declare(strict_types=1);

use Chatom\Configuration\Config;
use Chatom\Search\Internal\Http\Controllers\SearchController;
use Illuminate\Support\Facades\Route;

Route::prefix(Config::routePrefix())
    ->middleware([...Config::routeMiddleware(), 'chatom.user'])
    ->name('chatom.')
    ->group(function (): void {
        Route::get('channels/{channel}/search', [SearchController::class, 'index'])->name('channels.search');
    });
