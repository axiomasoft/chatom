<?php

declare(strict_types=1);

use Chatom\ChatomServiceProvider;
use Illuminate\Support\Facades\Route;

it('registers the package provider', function (): void {
    expect(app()->getProviders(ChatomServiceProvider::class))->not->toBeEmpty();
});

it('merges the package configuration', function (): void {
    expect(config('chatom'))->toBeArray();
});

it('registers the package routes', function (): void {
    expect(Route::has('chatom.channels.index'))->toBeTrue();
});
