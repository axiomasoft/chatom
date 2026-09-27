<?php

declare(strict_types=1);

namespace Chatom\Attachments\Legacy;

use Chatom\Attachments\Models\Attachment;
use Chatom\Capabilities\CapabilityState;
use Chatom\Panels\Panel;
use Chatom\Plugins\Legacy\CapabilityEvaluator;

/** @internal Temporary seam; replaced by the plugin registrar. */
final class AttachmentsCapabilityEvaluator implements CapabilityEvaluator
{
    /** @param array<string,mixed> $config */
    public function state(Panel $panel, array $config): CapabilityState
    {
        if (! $panel->featureEnabled('attachments')) {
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
