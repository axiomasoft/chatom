<?php

declare(strict_types=1);

use Chatom\Poll\PollServiceProvider;

it('registers the package provider', function (): void {
    expect(app()->getProviders(PollServiceProvider::class))->not->toBeEmpty();
});
