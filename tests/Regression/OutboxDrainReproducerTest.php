<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;

/**
 * The outbox drain (chatom:relay) is owned by the webhooks package, so a core-only install
 * leaves open intents without a consumer. Target: the command lives in core.
 */
it('REG-F22: the outbox drain command is owned by core', function (): void {
    $command = app(Kernel::class)->all()['chatom:relay'] ?? null;
    $owner = $command === null ? 'missing' : $command::class;

    // Ownership is the package that holds the command's source, not its namespace. A missing command is F22 as
    // well: nothing drains the outbox. The core-only boot with an open intent is the proof P2 (T06) adds when it
    // promotes this scenario.
    $file = $command === null ? '' : (string) (new ReflectionClass($command))->getFileName();
    $observed = str_contains($file, '/packages/core/src/')
        ? 'core'
        : 'outbox-drain-owned-by-webhooks: '.$owner;

    expect($observed)->toBe('core');
});
