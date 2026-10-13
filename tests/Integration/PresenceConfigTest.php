<?php

declare(strict_types=1);

use Chatom\Configuration\Data\DriverSettings;

pest()->group('database-free');

it('reads the configured presence driver name', function (): void {
    expect(app(DriverSettings::class)->for('presence'))->toBe('cache');
});
