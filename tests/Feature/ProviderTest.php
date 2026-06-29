<?php

declare(strict_types=1);

use Chatom\ChatomServiceProvider;

it('registers the chatom service provider', function (): void {
    expect(app()->getProvider(ChatomServiceProvider::class))->not->toBeNull();
});
