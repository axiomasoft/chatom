<?php

declare(strict_types=1);

namespace Chatom\Documents;

use Chatom\Attributes\Spi;
use Chatom\Documents\Data\ExtensionTypeDefinition;
use Chatom\Documents\Exceptions\UnknownExtensionException;
use Chatom\Documents\Internal\ExtensionPresets;

/**
 * Immutable registry of extension-type definitions (ADR, Part A1), mirroring
 * ChannelTypeRegistry. Typed config overrides replace matching presets wholesale;
 * the resulting registry is never mutated after construction.
 *
 * The registry doubles as the node-schema allowlist (Part A2): the DocumentValidator
 * consults has()/get() so a document may only carry registered extension slugs.
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
final class ExtensionRegistry
{
    /**
     * @param  array<string, ExtensionTypeDefinition>  $types
     */
    public function __construct(private array $types = []) {}

    /**
     * Build a registry over the typed presets (ExtensionPresets — the in-core
     * built-ins) FIRST, then lay the compiled definitions on top.
     * A slug that matches a preset REPLACES that preset
     * wholesale; a slug only in config is added as a custom extension. So the code
     * owns the built-ins and config is the override/extend surface — an empty
     * config yields exactly the two typed built-ins.
     *
     * @param  array<string, ExtensionTypeDefinition>  $types
     */
    public static function withPresets(array $types): self
    {
        $presets = [];
        foreach (ExtensionPresets::definitions() as $definition) {
            $presets[$definition->slug] = $definition;
        }

        return new self([...$presets, ...$types]);
    }

    public function has(string $slug): bool
    {
        return isset($this->types[$slug]);
    }

    public function get(string $slug): ExtensionTypeDefinition
    {
        if (! isset($this->types[$slug])) {
            throw UnknownExtensionException::forMessage("Unknown extension [{$slug}].");
        }

        return $this->types[$slug];
    }

    /**
     * Whether any extension is registered. The DocumentValidator reads this to
     * degrade gracefully in a minimal/unit context where no registry is bound:
     * an empty registry means "skip the registry allowlist, shape-check only".
     */
    public function isEmpty(): bool
    {
        return $this->types === [];
    }

    /**
     * @return array<string, ExtensionTypeDefinition>
     */
    public function all(): array
    {
        return $this->types;
    }
}
