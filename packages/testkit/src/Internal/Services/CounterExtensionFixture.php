<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Services;

use Chatom\Documents\Data\ExtensionTypeDefinition;
use Chatom\Documents\ExtensionRegistry;
use Chatom\Schema\Internal\SpaceTablesBuilder;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Space;
use Illuminate\Support\Facades\Schema;

/**
 * Turnkey wiring for the in-tests stateful `test.counter` extension (Slice 4).
 * It registers the kind into the live ExtensionRegistry, exposes the matching
 * config block, and creates/drops the typed child table through the GENERIC
 * SpaceTablesBuilder::createExtensionTable — proving the whole stateful tier
 * (write child row keyed by instanceId + read-side state merge) without shipping
 * a stateful built-in in core.
 *
 * The test-writer calls install()/uninstall() in beforeEach/afterEach (the table
 * lives outside the default-space schema, so RefreshDatabase does not own it —
 * drop it by hand, like SpaceTablesBuilderTest).
 */
final class CounterExtensionFixture
{
    public const SLUG = 'test.counter';

    /**
     * Register the kind into the bound registry AND create its child table, so a
     * send carrying a `test.counter` node validates, attaches a child row, and
     * surfaces in nodes[].
     */
    public static function install(): void
    {
        self::register();
        self::migrate();
    }

    public static function uninstall(): void
    {
        Schema::dropIfExists(CounterExtension::TABLE);
    }

    /**
     * Rebind an immutable ExtensionRegistry with the fixture kind so the
     * DocumentValidator allowlists it and PersistExtensionNodeState resolves its child
     * model. The fixture replaces the test container binding without mutating
     * the compiled configuration snapshot.
     */
    public static function register(): void
    {
        $registry = app(ExtensionRegistry::class);
        app()->instance(ExtensionRegistry::class, new ExtensionRegistry([
            ...$registry->all(),
            self::SLUG => self::definition(),
        ]));
    }

    public static function migrate(): void
    {
        (new SpaceTablesBuilder)->createExtensionTable(
            space: self::space(),
            tableName: CounterExtension::TABLE,
        );
    }

    public static function definition(): ExtensionTypeDefinition
    {
        return new ExtensionTypeDefinition(
            slug: self::SLUG,
            version: 1,
            payload: CounterData::class,
            interactive: true,
            storage: ExtensionTypeDefinition::STORAGE_CHILD_TABLE,
            referencePolicy: ExtensionTypeDefinition::POLICY_BOTH,
            handler: CounterHandler::class,
            nodeKind: ExtensionTypeDefinition::NODE_BLOCK,
            model: CounterExtension::class,
        );
    }

    /**
     * The config-block shape (config-cache safe) a consumer would drop into
     * chatom.nodes to register the same kind — handy for a config-path test.
     *
     * @return array<string, mixed>
     */
    public static function config(): array
    {
        return [
            'version' => 1,
            'payload' => CounterData::class,
            'interactive' => true,
            'storage' => ExtensionTypeDefinition::STORAGE_CHILD_TABLE,
            'reference_policy' => ExtensionTypeDefinition::POLICY_BOTH,
            'handler' => CounterHandler::class,
            'model' => CounterExtension::class,
            'node_kind' => ExtensionTypeDefinition::NODE_BLOCK,
        ];
    }

    private static function space(): Space
    {
        return app(SpaceDefinitions::class)->default();
    }
}
