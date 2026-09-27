<?php

declare(strict_types=1);

use Chatom\Webhooks\WebhooksServiceProvider;

it('registers the package provider', function (): void {
    expect(app()->getProviders(WebhooksServiceProvider::class))->not->toBeEmpty();
});
