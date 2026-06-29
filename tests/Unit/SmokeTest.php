<?php

declare(strict_types=1);

it('merges the chatom config defaults', function (): void {
    expect(config('chatom.route.prefix'))->toBe('api/v1/chatom')
        ->and(config('chatom.ids.default'))->toBe('uuid7')
        ->and(config('chatom.extra_data.enabled'))->toBeTrue();
});
