<?php

declare(strict_types=1);

namespace Chatom\Poll;

use Chatom\Attributes\Spi;
use Chatom\Documents\Data\ExtensionTypeDefinition;
use Chatom\Plugins\LegacyRegistration;
use Chatom\Poll\Data\PollData;
use Chatom\Poll\Internal\Handlers\PollHandler;
use Chatom\Poll\Internal\Repair\PollTallyRebuilder;
use Chatom\Poll\Internal\Schema\PollSchemaComponent;
use Chatom\Poll\Models\Internal\PollExtension;
use Illuminate\Support\ServiceProvider;

/**
 * Register cache-safe definitions while preserving explicit host overrides.
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
final class PollServiceProvider extends ServiceProvider
{
    /**
     * The registry slug this package owns.
     */
    public const SLUG = 'chatom.poll';

    public function register(): void
    {
        LegacyRegistration::schemaComponent($this->app, PollSchemaComponent::class);
        $this->registerDefinition();
        $this->app->tag([PollTallyRebuilder::class], 'chatom.repair.rebuilders');
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }

    /** Preserve an explicit host declaration. */
    private function registerDefinition(): void
    {
        LegacyRegistration::extension($this->app, self::SLUG, self::definition());
    }

    /**
     * The config-cache-safe definition block for chatom.poll — scalars and FQCN
     * strings only, hydrated by ExtensionTypeDefinition::fromArray. An interactive,
     * storage:child_table, snapshot-policy block: PollData validates the node, the
     * PollExtension child row holds the aggregate, PollHandler owns the vote.
     *
     * @return array<string, mixed>
     */
    public static function definition(): array
    {
        return [
            'version' => 1,
            'payload' => PollData::class,
            'interactive' => true,
            'storage' => ExtensionTypeDefinition::STORAGE_CHILD_TABLE,
            'reference_policy' => ExtensionTypeDefinition::POLICY_SNAPSHOT,
            'handler' => PollHandler::class,
            'model' => PollExtension::class,
            'node_kind' => ExtensionTypeDefinition::NODE_BLOCK,
        ];
    }
}
