<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Services;

use Chatom\Documents\Data\ExtensionTypeDefinition;
use Chatom\Documents\ExtensionRegistry;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Space;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Turnkey wiring for the in-tests stateful `test.counter` extension (Slice 4).
 * It registers the kind into the live ExtensionRegistry, exposes the matching
 * config block, and creates/drops the fixture-owned typed child table, proving
 * (write child row keyed by instanceId + read-side state merge) without shipping
 * a stateful built-in in core.
 *
 * The test-writer calls install()/uninstall() in beforeEach/afterEach (the table
 * lives outside the default-space schema, so RefreshDatabase does not own it —
 * drop it explicitly).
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
        Schema::connection(self::space()->connectionName())->dropIfExists((new CounterExtension)->getTable());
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

    public static function migrate(?Space $space = null, ?string $tableName = null): void
    {
        $space ??= self::space();
        Schema::connection($space->connectionName())->create($tableName ?? (new CounterExtension)->getTable(), static function (Blueprint $table) use ($space): void {
            $strategy = IdStrategy::from($space->idStrategyKey());
            match ($strategy) {
                IdStrategy::Bigint => $table->bigIncrements('id'),
                IdStrategy::Uuid7 => $table->uuid('id')->primary(),
                IdStrategy::Ulid => $table->ulid('id')->primary(),
            };
            match ($strategy) {
                IdStrategy::Bigint => $table->unsignedBigInteger('message_id'),
                IdStrategy::Uuid7 => $table->uuid('message_id'),
                IdStrategy::Ulid => $table->ulid('message_id'),
            };
            $table->string('instance_id', 64);
            $table->unsignedSmallInteger('version')->default(1);
            $table->json('data')->nullable();
            $table->string('source_type')->nullable();
            $table->string('source_id')->nullable();
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
            $table->foreign('message_id')->references('id')->on($space->table('messages'))->cascadeOnDelete();
            $table->unique(['message_id', 'instance_id']);
        });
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
