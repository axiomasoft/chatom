<?php

declare(strict_types=1);

use Chatom\Presence\Package\PresenceServiceProvider;
use Illuminate\Support\Facades\Route;

it('registers the package provider', function (): void {
    expect(app()->getProviders(PresenceServiceProvider::class))->not->toBeEmpty();
});

it('registers the package routes', function (): void {
    expect(Route::has('chatom.presence.heartbeat'))->toBeTrue();
});
