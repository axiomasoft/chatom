<?php

declare(strict_types=1);

namespace Chatom\Capabilities;

use Chatom\Capabilities\Enums\Capability;
use Chatom\Capabilities\Exceptions\CapabilityAbsentException;
use Chatom\Capabilities\Internal\Services\PanelCapabilities;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;

/**
 * Compiled capability posture for every panel in the current generation (D05).
 */
final readonly class CapabilityRegistry
{
    /**
     * @param  array<string, PanelCapabilities>  $panels
     */
    public function __construct(
        private array $panels,
    ) {}

    public function forPanel(?string $panelId): PanelCapabilities
    {
        $id = $panelId ?? 'default';

        if (array_key_exists($id, $this->panels)) {
            return $this->panels[$id];
        }

        if (array_key_exists('default', $this->panels)) {
            return $this->panels['default'];
        }

        throw new InvalidConfigurationException("Unknown panel [{$id}] for capability lookup.");
    }

    /**
     * @return array<string, PanelCapabilities>
     */
    public function all(): array
    {
        return $this->panels;
    }

    /**
     * Fail closed when a caller asks to use a capability that this generation
     * does not offer. Disabled features keep their specific exceptions at the
     * owning service; Absent/Misconfigured never become a missing-class or
     * accidental query failure.
     */
    public function requireEnabled(string $panelId, Capability $capability): void
    {
        $state = $this->forPanel($panelId)->state($capability);

        if ($state->allowsWrite()) {
            return;
        }

        throw new CapabilityAbsentException(capability: $capability, state: $state);
    }
}
