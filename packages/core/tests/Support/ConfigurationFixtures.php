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
use Chatom\Documents\Internal\LegacyNodeDefinition;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Documents\NodeDefinition;
use Chatom\Plugins\Internal\PluginGraphCompiler;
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

/** A NodeDefinition from the array shape of LegacyRegistration::extension() (slug included). */
function nodeDefinitionFixture(array $values): NodeDefinition
{
    return LegacyNodeDefinition::fromArray($values['slug'], $values)[0];
}

function channelTypesFixture(array $values): ChannelTypeRegistry
{
    return ChannelTypeRegistry::withPresets(array_map(channelTypeFixture(...), $values));
}

/** The built-in nodes plus the given definitions (array shape of LegacyRegistration::extension(), keyed by slug). */
function extensionsFixture(array $values): NodeRegistry
{
    $nodes = [];
    $payloads = [];
    foreach (PluginGraphCompiler::coreNodes() as $core) {
        $nodes[$core->slug] = $core;
    }
    foreach ($values as $slug => $value) {
        [$nodes[$slug], $payload] = LegacyNodeDefinition::fromArray($slug, $value);

        if ($payload !== null) {
            $payloads[$slug] = $payload;
        }
    }

    return new NodeRegistry($nodes, $payloads);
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

function bindExtensionFixture(NodeDefinition $definition): void
{
    app()->instance(NodeRegistry::class, app(NodeRegistry::class)->with($definition));
}
