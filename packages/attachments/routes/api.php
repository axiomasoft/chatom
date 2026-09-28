<?php

declare(strict_types=1);

use Chatom\Attachments\Internal\Http\Controllers\AttachmentController;
use Chatom\Configuration\Config;
use Illuminate\Support\Facades\Route;

Route::prefix(Config::routePrefix())
    ->middleware([...Config::routeMiddleware(), 'chatom.user'])
    ->name('chatom.')
    ->group(function (): void {
        Route::post('channels/{channel}/attachments', [AttachmentController::class, 'store'])->name('channels.attachments');
    });
