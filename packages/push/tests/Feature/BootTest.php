<?php

declare(strict_types=1);

use Chatom\Push\PushServiceProvider;

it('registers the package provider', function (): void {
    expect(app()->getProviders(PushServiceProvider::class))->not->toBeEmpty();
});
