<?php

declare(strict_types=1);

namespace Chatom\Plugins\Legacy;

use Chatom\Capabilities\CapabilityState;
use Chatom\Panels\Panel;

/** @internal Temporary seam; replaced by the plugin registrar. */
interface CapabilityEvaluator
{
    /** @param array<string, mixed> $config */
    public function state(Panel $panel, array $config): CapabilityState;
}
