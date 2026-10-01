<?php

declare(strict_types=1);

use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Configuration\Data\CompileContext;
use Chatom\Configuration\Data\IdStrategySettings;
use Chatom\Configuration\Data\StorageSettings;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Services\CompileJournal;
use Chatom\Configuration\Internal\Services\JournalingConfigReader;
use Chatom\Documents\Data\ExtensionTypeDefinition;
use Chatom\Documents\ExtensionRegistry;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;

/** Run a section factory over a test config and enforce its aggregate diagnostics. */
function compileDefinitionFixture(callable $factory, array $values): object
{
    $journal = new CompileJournal;
    $reader = new JournalingConfigReader('fixture', $values, $journal,
        new CompileContext('testing', 'testing', ['testing'], User::class, false));
    $definition = $factory($reader);

    if ($journal->problems() !== []) {
        throw InvalidConfigurationException::fromProblems($journal->problems());
    }

    return $definition;
}

function channelTypeFixture(array $values): ChannelTypeDefinition
{
    return compileDefinitionFixture(ChannelTypeDefinition::fromReader(...), $values);
}

function extensionTypeFixture(array $values): ExtensionTypeDefinition
{
    return compileDefinitionFixture(ExtensionTypeDefinition::fromReader(...), $values);
}

function channelTypesFixture(array $values): ChannelTypeRegistry
{
    return ChannelTypeRegistry::withPresets(array_map(channelTypeFixture(...), $values));
}

function extensionsFixture(array $values): ExtensionRegistry
{
    $types = [];
    foreach ($values as $slug => $value) {
        $types[$slug] = extensionTypeFixture(['slug' => $slug, ...$value]);
    }

    return ExtensionRegistry::withPresets($types);
}

function materializeSpaceFixture(Space $space): Space
{
    $storage = app(StorageSettings::class);

    return $space->materialize($storage->tables, $storage->models,
        app(IdStrategySettings::class)->default->value,
        DB::getDefaultConnection(), config('auth.providers.users.model'));
}

function spaceRegistryFixture(SpaceRegistry $registry, Space $space): SpaceRegistry
{
    $space = materializeSpaceFixture($space);
    $next = new SpaceRegistry([...$registry->all(), $space->getId() => $space]);
    app()->instance(SpaceRegistry::class, $next);

    return $next;
}

function channelTypeRegistryFixture(ChannelTypeRegistry $registry, string $type, ChannelTypeDefinition $definition): ChannelTypeRegistry
{
    return new ChannelTypeRegistry([...$registry->all(), $type => $definition]);
}

function bindExtensionFixture(ExtensionTypeDefinition $definition): void
{
    $registry = app(ExtensionRegistry::class);
    app()->instance(ExtensionRegistry::class, new ExtensionRegistry([
        ...$registry->all(), $definition->slug => $definition,
    ]));
}
