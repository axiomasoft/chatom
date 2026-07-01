<?php

declare(strict_types=1);

use Chatom\Http\Controllers\AttachmentController;
use Chatom\Http\Controllers\ChannelController;
use Chatom\Http\Controllers\ExtensionActionController;
use Chatom\Http\Controllers\MentionController;
use Chatom\Http\Controllers\MessageController;
use Chatom\Http\Controllers\PinController;
use Chatom\Http\Controllers\PresenceController;
use Chatom\Http\Controllers\ReactionController;
use Chatom\Http\Controllers\ReadReceiptController;
use Chatom\Http\Controllers\SearchController;
use Chatom\Http\Controllers\TypingController;
use Chatom\Support\Config;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| chatom HTTP access layer (Unit 9c)
|--------------------------------------------------------------------------
| The REST surface over the chat domain. Every route runs the configured base
| middleware (chatom.route.middleware, default 'api') plus 'chatom.user', which
| resolves the acting Chatable and 401s when it cannot. Controllers stay thin —
| reads go through services/repositories, writes through services, responses
| through Resources.
*/

Route::prefix(Config::routePrefix())
    ->middleware([...Config::routeMiddleware(), 'chatom.user'])
    ->name('chatom.')
    ->group(function (): void {
        // Presence (ephemeral)
        Route::post('presence/heartbeat', [PresenceController::class, 'heartbeat'])->name('presence.heartbeat');

        // Channels
        Route::get('channels', [ChannelController::class, 'index'])->name('channels.index');
        Route::post('channels', [ChannelController::class, 'store'])->name('channels.store');
        Route::get('channels/{channel}', [ChannelController::class, 'show'])->name('channels.show');
        Route::patch('channels/{channel}', [ChannelController::class, 'update'])->name('channels.update');
        Route::delete('channels/{channel}', [ChannelController::class, 'destroy'])->name('channels.destroy');
        Route::post('channels/{channel}/archive', [ChannelController::class, 'archive'])->name('channels.archive');
        Route::post('channels/{channel}/unarchive', [ChannelController::class, 'unarchive'])->name('channels.unarchive');

        // Members
        Route::post('channels/{channel}/members', [ChannelController::class, 'storeMember'])->name('channels.members.store');
        Route::delete('channels/{channel}/members/{member}', [ChannelController::class, 'destroyMember'])->name('channels.members.destroy');

        // Messages
        Route::get('channels/{channel}/messages', [MessageController::class, 'index'])->name('messages.index');
        Route::post('channels/{channel}/messages', [MessageController::class, 'store'])->name('messages.store');
        Route::patch('messages/{message}', [MessageController::class, 'update'])->name('messages.update');
        Route::delete('messages/{message}', [MessageController::class, 'destroy'])->name('messages.destroy');

        // Search (channel-scoped message search)
        Route::get('channels/{channel}/search', [SearchController::class, 'index'])->name('channels.search');

        // Attachments (upload a binary, then reference it in attachments[])
        Route::post('channels/{channel}/attachments', [AttachmentController::class, 'store'])->name('channels.attachments');

        // Mentions (per-actor inbox)
        Route::get('mentions', [MentionController::class, 'index'])->name('mentions.index');

        // Reactions
        Route::post('messages/{message}/reactions', [ReactionController::class, 'store'])->name('reactions.store');
        Route::delete('messages/{message}/reactions', [ReactionController::class, 'destroy'])->name('reactions.destroy');

        // Interactive extension actions (server-authoritative round-trip)
        Route::post('messages/{message}/extensions/{instance}/actions', [ExtensionActionController::class, 'store'])->name('extensions.actions');

        // Pins
        Route::post('messages/{message}/pin', [PinController::class, 'store'])->name('pins.store');
        Route::delete('messages/{message}/pin', [PinController::class, 'destroy'])->name('pins.destroy');
        Route::get('channels/{channel}/pins', [PinController::class, 'index'])->name('channels.pins');

        // Read receipts (cursor model)
        Route::post('channels/{channel}/read', [ReadReceiptController::class, 'store'])->name('reads.store');
        Route::get('channels/{channel}/unread', [ReadReceiptController::class, 'unread'])->name('reads.unread');

        // Typing (ephemeral)
        Route::post('channels/{channel}/typing/start', [TypingController::class, 'start'])->name('typing.start');
        Route::post('channels/{channel}/typing/stop', [TypingController::class, 'stop'])->name('typing.stop');

        // Presence in a channel
        Route::get('channels/{channel}/online', [PresenceController::class, 'online'])->name('presence.online');
    });
