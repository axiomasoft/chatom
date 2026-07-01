<?php

declare(strict_types=1);

use Chatom\Forum\Http\Controllers\Taxonomy\ForumTaxonomyController;
use Chatom\Forum\Http\Controllers\Topics\ForumTopicController;
use Chatom\Forum\Http\Controllers\Votes\ForumVoteController;
use Chatom\Support\Config;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| chatom/forum HTTP access layer
|--------------------------------------------------------------------------
| The forum REST surface, mounted UNDER the same prefix and base middleware as
| core's chatom routes (chatom.route.prefix + chatom.route.middleware + the
| 'chatom.user' resolver) so a forum endpoint is indistinguishable from a core
| one to the client and shares the acting-Chatable resolution.
|
| This scaffold slice registers the group only; topic/moderation endpoints
| (lock a topic, hide/restore a message) are added by later forum slices as
| thin controllers delegating to Actions. The group is intentionally empty for
| now — adding it here keeps later slices a one-line route append.
*/

Route::prefix(Config::routePrefix())
    ->middleware([...Config::routeMiddleware(), 'chatom.user'])
    ->name('chatom.forum.')
    ->group(function (): void {
        Route::get('forum/categories', [ForumTaxonomyController::class, 'categories'])
            ->name('categories.index');

        Route::get('forum/tags', [ForumTaxonomyController::class, 'tags'])
            ->name('tags.index');

        Route::post('forum/topics', [ForumTopicController::class, 'store'])
            ->name('topics.store');

        Route::get('forum/topics', [ForumTopicController::class, 'index'])
            ->name('topics.index');

        Route::get('forum/topics/{slug}', [ForumTopicController::class, 'show'])
            ->name('topics.show');

        Route::post('forum/topics/{slug}/accept', [ForumTopicController::class, 'accept'])
            ->name('topics.accept');

        Route::post('forum/messages/{id}/vote', [ForumVoteController::class, 'store'])
            ->name('messages.vote');
    });
