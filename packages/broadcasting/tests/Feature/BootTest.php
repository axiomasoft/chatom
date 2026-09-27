<?php

declare(strict_types=1);

use Chatom\Broadcasting\BroadcastingServiceProvider;

it('registers the package provider', function (): void {
    expect(app()->getProviders(BroadcastingServiceProvider::class))->not->toBeEmpty();
});
