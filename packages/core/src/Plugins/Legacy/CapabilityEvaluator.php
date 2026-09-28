<?php

declare(strict_types=1);

namespace Chatom\Plugins\Legacy;

use Chatom\Capabilities\Enums\CapabilityState;
use Chatom\Spaces\Space;

/** @internal Temporary seam; replaced by the plugin registrar. */
interface CapabilityEvaluator
{
    /** @param array<string, mixed> $config */
    public function state(Space $space, array $config): CapabilityState;
}
