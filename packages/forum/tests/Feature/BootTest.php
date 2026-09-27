<?php

declare(strict_types=1);

use Chatom\Forum\ForumServiceProvider;
use Illuminate\Support\Facades\Route;

it('registers the package provider', function (): void {
    expect(app()->getProviders(ForumServiceProvider::class))->not->toBeEmpty();
});

it('merges the package configuration', function (): void {
    expect(config('chatom-forum'))->toBeArray();
});

it('registers the package routes', function (): void {
    expect(Route::has('chatom.forum.topics.index'))->toBeTrue();
});
