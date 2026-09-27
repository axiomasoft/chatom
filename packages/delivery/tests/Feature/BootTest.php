<?php

declare(strict_types=1);

use Chatom\Delivery\DeliveryServiceProvider;

it('registers the package provider', function (): void {
    expect(app()->getProviders(DeliveryServiceProvider::class))->not->toBeEmpty();
});
