<?php

declare(strict_types=1);

namespace Chatom\Capabilities\Internal\Services;

use Chatom\Capabilities\Enums\Capability;
use Chatom\Capabilities\Enums\CapabilityState;

/**
 * Immutable capability map for one compiled panel id.
 *
 * @phpstan-type CapabilityMap array<value-of<Capability>, CapabilityState>
 */
final readonly class PanelCapabilities
{
    /**
     * @param  CapabilityMap  $states
     */
    public function __construct(
        public string $panelId,
        private array $states,
    ) {}

    public function state(Capability $capability): CapabilityState
    {
        return $this->states[$capability->value] ?? CapabilityState::Absent;
    }

    public function allowsRead(Capability $capability): bool
    {
        return $this->state($capability)->allowsRead();
    }

    public function allowsWrite(Capability $capability): bool
    {
        return $this->state($capability)->allowsWrite();
    }

    /**
     * @return CapabilityMap
     */
    public function all(): array
    {
        return $this->states;
    }
}
