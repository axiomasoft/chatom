<?php

declare(strict_types=1);

use Chatom\Search\SearchServiceProvider;
use Illuminate\Support\Facades\Route;

it('registers the package provider', function (): void {
    expect(app()->getProviders(SearchServiceProvider::class))->not->toBeEmpty();
});

it('registers the package routes', function (): void {
    expect(Route::has('chatom.channels.search'))->toBeTrue();
});
