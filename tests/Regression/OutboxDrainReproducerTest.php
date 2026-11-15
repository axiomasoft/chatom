<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;

/**
 * The outbox drain (chatom:relay) is owned by core, so a core-only install still completes open intents.
 */
it('REG-F22: the outbox drain command is owned by core', function (): void {
    $command = app(Kernel::class)->all()['chatom:relay'] ?? null;
    $owner = $command === null ? 'missing' : $command::class;

    // Ownership is the package that holds the command's source, not its namespace. A missing command fails as
    // well: nothing drains the outbox. CoreOutboxRelayTest proves the drain on a core-only boot with an open intent.
    $file = $command === null ? '' : (string) (new ReflectionClass($command))->getFileName();
    $observed = str_contains($file, '/packages/core/src/')
        ? 'core'
        : 'outbox-drain-owned-by-webhooks: '.$owner;

    expect($observed)->toBe('core');
});
