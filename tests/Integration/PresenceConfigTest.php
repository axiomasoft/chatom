<?php

declare(strict_types=1);

use Chatom\Configuration\Config;

it('reads the configured presence driver name', function (): void {
    expect(Config::driver('presence'))->toBe('cache');
});
