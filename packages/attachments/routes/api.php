<?php

declare(strict_types=1);

use Chatom\Attachments\Internal\Http\Controllers\AttachmentController;
use Chatom\Configuration\Data\RouteSettings;
use Illuminate\Support\Facades\Route;

Route::prefix(app(RouteSettings::class)->prefix)
    ->middleware([...app(RouteSettings::class)->middleware, 'chatom.user'])
    ->name('chatom.')
    ->group(function (): void {
        Route::post('channels/{channel}/attachments', [AttachmentController::class, 'store'])->name('channels.attachments');
    });
