<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Documents\Data\ExtensionTypeDefinition;
use Chatom\Documents\ExtensionRegistry;

final class NodesSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom';
    }

    public function settingsClass(): string
    {
        return ExtensionRegistry::class;
    }

    public function compile(ConfigReader $config): ExtensionRegistry
    {
        return ExtensionRegistry::withPresets($config->each('nodes', static fn (ConfigReader $reader, string $slug): ExtensionTypeDefinition => ExtensionTypeDefinition::fromReader($reader, $slug), doc: 'Message document node and extension type definitions that override or extend the built-in presets.'));
    }
}
