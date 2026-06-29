<?php

declare(strict_types=1);

namespace Chatom\Support;

use Chatom\Exceptions\InvalidChannelTypeException;

/**
 * In-memory registry of channel-type definitions (ADR-005). Resolved as a
 * container singleton in Unit 8; here it is a plain registry so the definitions
 * can be registered programmatically or built from config presets.
 */
final class ChannelTypeRegistry
{
    /**
     * @var array<string, ChannelTypeDefinition>
     */
    private array $types = [];

    /**
     * Build a registry from the config presets map. Each preset is a plain array
     * hydrated through ChannelTypeDefinition::fromArray (config-cache safe).
     *
     * @param  array<string, array<string, mixed>>  $types
     */
    public static function fromConfig(array $types): self
    {
        $registry = new self;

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
            throw new InvalidChannelTypeException("Unknown channel type [{$type}].");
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
