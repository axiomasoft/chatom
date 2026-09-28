<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Services;

use Chatom\Capabilities\CapabilityRegistry;
use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Documents\ExtensionRegistry;
use Chatom\Spaces\PanelRegistry;

/**
 * Immutable compiled snapshot for one configuration generation (D05). Registries
 * are the public lookup adapters; panel value objects inside `panels` are frozen
 * clones. `digest` identifies the generation and is identical for cached and
 * uncached boots of the same array.
 */
final readonly class RuntimeDefinitions
{
    /**
     * @param  array<string, string>  $drivers
     */
    public function __construct(
        public PanelRegistry $panels,
        public ChannelTypeRegistry $channelTypes,
        public ExtensionRegistry $extensions,
        public CapabilityRegistry $capabilities,
        public array $drivers,
        public string $digest,
    ) {}
}
