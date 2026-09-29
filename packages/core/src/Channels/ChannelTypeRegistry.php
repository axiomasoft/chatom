<?php

declare(strict_types=1);

namespace Chatom\Channels;

use Chatom\Attributes\Spi;
use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Channels\Exceptions\InvalidChannelTypeException;
use Chatom\Channels\Internal\ChannelTypePresets;

/**
 * In-memory registry of channel-type definitions (ADR-005). Resolved as a
 * container singleton in Unit 8; here it is a plain registry so the definitions
 * can be registered programmatically or built from config presets.
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
final class ChannelTypeRegistry
{
    /**
     * @param  array<string, ChannelTypeDefinition>  $types
     */
    public function __construct(private array $types = []) {}

    /**
     * Build a registry over the typed default presets (ChannelTypePresets — the
     * source of truth, derived from the ChannelAction/MemberRole enums), then lay
     * the config map on top. For each type present in config the plain array is
     * hydrated through ChannelTypeDefinition::fromArray (config-cache safe) and
     * REPLACES the default of that type wholesale; types absent from config keep
     * their typed default; types only in config are added as custom types. So the
     * code owns the defaults and config is the override/extend surface: an empty
     * config yields exactly the three typed defaults.
     *
     * @param  array<string, array<string, mixed>>  $types
     */
    public static function fromConfig(array $types): self
    {
        $registry = new self;

        foreach (ChannelTypePresets::definitions() as $type => $definition) {
            $registry->register(type: $type, definition: $definition);
        }

        foreach ($types as $type => $config) {
            $registry->register(type: $type, definition: ChannelTypeDefinition::fromArray($config));
        }

        return $registry;
    }

    public function register(string $type, ChannelTypeDefinition $definition): void
    {
        $this->types[$type] = $definition;
    }

    public function has(string $type): bool
    {
        return isset($this->types[$type]);
    }

    public function get(string $type): ChannelTypeDefinition
    {
        if (! isset($this->types[$type])) {
            throw InvalidChannelTypeException::forMessage("Unknown channel type [{$type}].");
        }

        return $this->types[$type];
    }

    /**
     * @return array<string, ChannelTypeDefinition>
     */
    public function all(): array
    {
        return $this->types;
    }
}
