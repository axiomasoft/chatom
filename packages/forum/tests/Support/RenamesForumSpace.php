<?php

declare(strict_types=1);

namespace Chatom\Forum\Tests\Support;

use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\ExtensionRegistry;
use Chatom\Schema\Internal\SpaceTablesBuilder;
use Chatom\Spaces\Internal\SpaceRegistry;

/**
 * Test helper that RENAMES the forum's own space to a dedicated custom name and rebuilds
 * everything that hangs off config('chatom-forum.space') — the SINGLE source the space provider,
 * the per-space models and the side-table migrations all read.
 *
 * The shared Chatom\Tests\TestCase already migrated the forum space under its default
 * 'forum' name (RefreshDatabase runs in setUp, and Pest forbids binding a second concrete
 * TestCase onto one Feature file). So a rename in the test body must, in order:
 *   1. flip config('chatom-forum.space') to the new name,
 *   2. forget the compiled RuntimeDefinitions snapshot (and the registries it
 *      owns) so the next resolve recompiles from config and re-maps the
 *      provider's id + table map to {name}_*,
 *   3. physically build the renamed space's conversational tables via SpaceTablesBuilder
 *      (the exact path the 100000_create_chatom_forum_space_tables migration takes),
 * after which the concrete per-space models (whose chatomSpaceName() reads the same config)
 * resolve getTable() to {name}_* and rows persist into the renamed schema.
 */
final class RenamesForumSpace
{
    /**
     * Rename the forum space to $name, rebuild the registry and create its tables.
     * Returns the rebuilt SpaceRegistry for convenience.
     */
    public static function to(string $name): SpaceRegistry
    {
        ChatomConfig::set('chatom-forum.space', $name);

        app()->forgetInstance(RuntimeDefinitions::class);
        app()->forgetInstance(SpaceRegistry::class);
        app()->forgetInstance(ChannelTypeRegistry::class);
        app()->forgetInstance(ExtensionRegistry::class);

        $registry = app(SpaceRegistry::class);

        (new SpaceTablesBuilder)->createAll($registry->get($name));

        return $registry;
    }
}
