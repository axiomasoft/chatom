<?php

declare(strict_types=1);

use Chatom\Configuration\Data\RouteSettings;
use Chatom\Presence\Internal\Http\Controllers\PresenceController;
use Chatom\Presence\Internal\Http\Controllers\TypingController;
use Illuminate\Support\Facades\Route;

Route::prefix(app(RouteSettings::class)->prefix)
    ->middleware([...app(RouteSettings::class)->middleware, 'chatom.user'])
    ->name('chatom.')
    ->group(function (): void {
        Route::post('presence/heartbeat', [PresenceController::class, 'heartbeat'])->name('presence.heartbeat');
        Route::post('channels/{channel}/typing/start', [TypingController::class, 'start'])->name('typing.start');
        Route::post('channels/{channel}/typing/stop', [TypingController::class, 'stop'])->name('typing.stop');
        Route::get('channels/{channel}/online', [PresenceController::class, 'online'])->name('presence.online');
    });
