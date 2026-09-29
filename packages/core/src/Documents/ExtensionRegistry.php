<?php

declare(strict_types=1);

namespace Chatom\Documents;

use Chatom\Attributes\Spi;
use Chatom\Documents\Data\ExtensionTypeDefinition;
use Chatom\Documents\Exceptions\DuplicateExtensionException;
use Chatom\Documents\Exceptions\UnknownExtensionException;
use Chatom\Documents\Internal\ExtensionPresets;

/**
 * In-memory registry of extension-type definitions (ADR, Part A1), mirroring
 * ChannelTypeRegistry. Resolved as a container singleton in ChatomServiceProvider;
 * here it is a plain registry so the definitions can be registered
 * programmatically or built from config presets.
 *
 * The crucial divergence from ChannelTypeRegistry: register() THROWS on a slug
 * collision rather than silently overwriting (Mattermost's last-write-wins is a
 * documented pitfall). Presets register first, then config layers on top — but a
 * config block may only OVERRIDE a preset by hydrating a definition that REPLACES
 * the preset wholesale, never by re-registering the same slug into a populated
 * registry; the layering is done by fromConfig() which seeds the preset slugs and
 * then replaces matching slugs in place.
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
     * built-ins) FIRST, then lay the config map on top. For each slug present in
     * config the plain array is hydrated through ExtensionTypeDefinition::fromArray
     * (config-cache safe): a slug that matches a preset REPLACES that preset
     * wholesale; a slug only in config is added as a custom extension. So the code
     * owns the built-ins and config is the override/extend surface — an empty
     * config yields exactly the two typed built-ins.
     *
     * @param  array<string, array<string, mixed>>  $types
     */
    public static function fromConfig(array $types): self
    {
        $registry = new self;

        foreach (ExtensionPresets::definitions() as $definition) {
            $registry->register(definition: $definition);
        }

        foreach ($types as $slug => $config) {
            $definition = ExtensionTypeDefinition::fromArray(self::withSlug(config: $config, slug: $slug));

            $registry->replace(definition: $definition);
        }

        return $registry;
    }

    /**
     * Register a definition, keyed by its slug. THROWS on a slug collision — a
     * duplicate slug is never silently overwritten. Use replace() for the
     * deliberate config-override path.
     */
    public function register(ExtensionTypeDefinition $definition): void
    {
        if (isset($this->types[$definition->slug])) {
            throw DuplicateExtensionException::forMessage(
                "An extension with slug [{$definition->slug}] is already registered; slugs must be unique.",
            );
        }

        $this->types[$definition->slug] = $definition;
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

    /**
     * The config-override path: replace a slug's definition wholesale (preset or
     * custom). Distinct from register() so a duplicate slug WITHIN config still
     * surfaces — config is a map, so its own keys are unique by construction, and
     * the only legitimate overwrite is a config slug replacing a preset slug.
     */
    private function replace(ExtensionTypeDefinition $definition): void
    {
        $this->types[$definition->slug] = $definition;
    }

    /**
     * Inject the config map key as the definition's `slug` when the block omits it,
     * so `'chatom.image' => [...]` works without repeating the slug inside.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private static function withSlug(array $config, string $slug): array
    {
        $config['slug'] ??= $slug;

        return $config;
    }
}
