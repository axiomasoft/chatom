<?php

declare(strict_types=1);

use Chatom\Attachments\AttachmentsServiceProvider;
use Illuminate\Support\Facades\Route;

it('registers the package provider', function (): void {
    expect(app()->getProviders(AttachmentsServiceProvider::class))->not->toBeEmpty();
});

it('registers the package routes', function (): void {
    expect(Route::has('chatom.channels.attachments'))->toBeTrue();
});
