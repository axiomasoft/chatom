<?php

declare(strict_types=1);

use Chatom\Configuration\Data\RouteSettings;
use Chatom\Search\Internal\Http\Controllers\SearchController;
use Illuminate\Support\Facades\Route;

Route::prefix(app(RouteSettings::class)->prefix)
    ->middleware([...app(RouteSettings::class)->middleware, 'chatom.user'])
    ->name('chatom.')
    ->group(function (): void {
        Route::get('channels/{channel}/search', [SearchController::class, 'index'])->name('channels.search');
    });
