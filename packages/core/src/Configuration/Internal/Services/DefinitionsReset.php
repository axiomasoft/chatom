<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Services;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Facade;

/**
 * Forgets every resolved chatom instance so the next resolution recompiles from the current config.
 * Only for tests and tooling (including the installer) that deliberately change config after boot.
 */
final readonly class DefinitionsReset
{
    public function __construct(private Application $app) {}

    public function reset(): void
    {
        foreach (array_keys($this->app->getBindings()) as $abstract) {
            if (str_starts_with($abstract, 'Chatom\\') || $abstract === 'chatom') {
                $this->app->forgetInstance($abstract);
            }
        }
        Facade::clearResolvedInstance('chatom');
    }
}
