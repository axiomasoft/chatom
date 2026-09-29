<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Services;

use Chatom\Capabilities\Internal\CapabilityRegistry;
use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Documents\ExtensionRegistry;
use Chatom\Spaces\Internal\SpaceRegistry;

/**
 * Immutable compiled snapshot for one configuration generation (D05). Registries
 * are the public lookup adapters; space value objects inside `spaces` are frozen
 * clones. `digest` identifies the generation and is identical for cached and
 * uncached boots of the same array.
 */
final readonly class RuntimeDefinitions
{
    /**
     * @param  array<string, string>  $drivers
     */
    public function __construct(
        public SpaceRegistry $spaces,
        public ChannelTypeRegistry $channelTypes,
        public ExtensionRegistry $nodes,
        public CapabilityRegistry $capabilities,
        public array $drivers,
        public string $digest,
    ) {}
}
