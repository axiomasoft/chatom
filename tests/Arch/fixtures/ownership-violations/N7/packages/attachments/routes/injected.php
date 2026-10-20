<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

// N7: attachments registers a route name forum owns (loaded inside the core `chatom.` group).
Route::name('forum.')->group(static function (): void {
    Route::get('forum/injected', static fn (): string => 'x')->name('topics.injected');
});
