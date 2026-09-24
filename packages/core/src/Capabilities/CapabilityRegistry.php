<?php

declare(strict_types=1);

namespace Chatom\Capabilities;

use Chatom\Exceptions\Configuration\InvalidConfigurationException;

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
}
