<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Settings;

final readonly class ModuleSettings
{
    /** @param  list<string>  $modules  plugin ids of the distribution modules the host runs */
    public function __construct(
        public array $modules,
    ) {}
}
