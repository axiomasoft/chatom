<?php

declare(strict_types=1);

namespace Chatom\Attachments\Legacy\Internal;

use Chatom\Attachments\Models\Attachment;
use Chatom\Capabilities\Contracts\CapabilityEvaluator;
use Chatom\Capabilities\Enums\CapabilityState;
use Chatom\Spaces\Space;

/** @internal Temporary seam; replaced by the plugin registrar. */
final class AttachmentsCapabilityEvaluator implements CapabilityEvaluator
{
    /** @param array<string,mixed> $config */
    public function state(Space $space, array $config): CapabilityState
    {
        if (! $space->featureEnabled('attachments')) {
            return CapabilityState::Disabled;
        }

        $models = is_array($config['models'] ?? null) ? $config['models'] : [];
        $class = $models['attachment'] ?? null;

        if ($class === Attachment::class && ! class_exists($class)) {
            return CapabilityState::Absent;
        }

        return (is_string($class) && $class !== '' && class_exists($class))
            ? CapabilityState::Enabled
            : CapabilityState::Misconfigured;
    }
}
