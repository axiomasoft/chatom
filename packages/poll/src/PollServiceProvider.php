<?php

declare(strict_types=1);

namespace Chatom\Poll;

use Chatom\Poll\Data\PollData;
use Chatom\Poll\Handlers\PollHandler;
use Chatom\Poll\Models\PollExtension;
use Chatom\Poll\Repair\PollTallyRebuilder;
use Chatom\Support\ExtensionTypeDefinition;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the `chatom.poll` interactive extension into a host app: it registers the
 * kind's ExtensionTypeDefinition (config-cache safe) and loads the package's two
 * migrations. The package depends on chatom/core; core never depends back.
 *
 * Registration is config-cache safe by DESIGN. Rather than re-registering on the
 * already-resolved ExtensionRegistry singleton (timing-fragile) or merging a
 * closure into config (cache-unsafe), it PUSHES the kind's plain scalar/FQCN config
 * block into chatom.extensions in register(), BEFORE the registry singleton is
 * lazily built from config. ExtensionRegistry::fromConfig then hydrates it through
 * ExtensionTypeDefinition::fromArray exactly like any consumer-declared extension —
 * so the registry owns the kind, the document allowlist accepts a `chatom.poll`
 * node, AttachExtensions resolves its child model, and ExtensionActionService routes
 * a `vote` to PollHandler. An app that pre-declares chatom.poll in its own config
 * WINS (we never clobber an explicit override).
 */
final class PollServiceProvider extends ServiceProvider
{
    /**
     * The registry slug this package owns.
     */
    public const SLUG = 'chatom.poll';

    public function register(): void
    {
        $this->registerDefinition();
        $this->app->tag([PollTallyRebuilder::class], 'chatom.repair.rebuilders');
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }

    /**
     * Push the poll definition into chatom.extensions so the lazily-built
     * ExtensionRegistry hydrates it from config. Skipped when the host app already
     * declares the slug (an explicit override always wins).
     */
    private function registerDefinition(): void
    {
        /** @var array<string, array<string, mixed>> $extensions */
        $extensions = $this->app['config']->get('chatom.extensions', []);

        if (array_key_exists(self::SLUG, $extensions)) {
            return;
        }

        $extensions[self::SLUG] = self::definition();

        $this->app['config']->set('chatom.extensions', $extensions);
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
