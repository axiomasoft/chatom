<?php

declare(strict_types=1);

namespace Chatom\Forum\Tests\Support;

use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Documents\ExtensionRegistry;
use Chatom\Schema\PanelTablesBuilder;
use Chatom\Spaces\PanelRegistry;

/**
 * Test helper that RENAMES the forum's own panel to a dedicated custom name and rebuilds
 * everything that hangs off config('chatom-forum.panel') — the SINGLE source the panel provider,
 * the per-panel models and the side-table migrations all read.
 *
 * The shared Chatom\Tests\TestCase already migrated the forum panel under its default
 * 'forum' name (RefreshDatabase runs in setUp, and Pest forbids binding a second concrete
 * TestCase onto one Feature file). So a rename in the test body must, in order:
 *   1. flip config('chatom-forum.panel') to the new name,
 *   2. forget the compiled RuntimeDefinitions snapshot (and the registries it
 *      owns) so the next resolve recompiles from config and re-maps the
 *      provider's id + table map to {name}_*,
 *   3. physically build the renamed panel's conversational tables via PanelTablesBuilder
 *      (the exact path the 100000_create_chatom_forum_panel_tables migration takes),
 * after which the concrete per-panel models (whose chatomPanelName() reads the same config)
 * resolve getTable() to {name}_* and rows persist into the renamed schema.
 */
final class RenamesForumPanel
{
    /**
     * Rename the forum panel to $name, rebuild the registry and create its tables.
     * Returns the rebuilt PanelRegistry for convenience.
     */
    public static function to(string $name): PanelRegistry
    {
        config()->set('chatom-forum.panel', $name);

        app()->forgetInstance(RuntimeDefinitions::class);
        app()->forgetInstance(PanelRegistry::class);
        app()->forgetInstance(ChannelTypeRegistry::class);
        app()->forgetInstance(ExtensionRegistry::class);

        $registry = app(PanelRegistry::class);

        (new PanelTablesBuilder)->createAll($registry->get($name));

        return $registry;
    }
}
