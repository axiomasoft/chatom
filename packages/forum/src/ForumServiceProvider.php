<?php

declare(strict_types=1);

namespace Chatom\Forum;

use Chatom\Enums\ChannelTypes\ChannelAction;
use Chatom\Enums\Members\MemberRole;
use Chatom\Events\Messages\MessageDeleted;
use Chatom\Events\Messages\MessageEdited;
use Chatom\Events\Messages\MessageSent;
use Chatom\Forum\Console\Commands\RerankTopicsCommand;
use Chatom\Forum\Listeners\Ranking\MarkTopicNeedsRerank;
use Chatom\Forum\Listeners\Search\ProjectSearchDocument;
use Chatom\Forum\Panels\ForumPanelProvider;
use Chatom\Forum\Pipeline\Pipes\ContentLimitsPipe;
use Chatom\Forum\Repair\ForumRankRebuilder;
use Chatom\Forum\Repair\ForumSearchRebuilder;
use Chatom\Forum\Repair\ForumVoteRebuilder;
use Chatom\Forum\Services\Panels\ForumCompanionContext;
use Chatom\Panels\PanelRegistry;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the `forum_topic` channel type into a host app and mounts the forum REST
 * surface and migrations. The package depends on chatom/core; core never depends
 * back.
 *
 * Channel-type registration is config-cache safe BY DESIGN — mirroring how
 * PollServiceProvider registers its extension kind, but on the channel-type axis.
 * Rather than mutating the already-resolved ChannelTypeRegistry singleton
 * (timing-fragile) or merging a closure into config (cache-unsafe), it PUSHES the
 * type's plain scalar/array config block onto chatom.channel_types in register(),
 * BEFORE the registry singleton is lazily built from config. ChannelTypeRegistry
 * then hydrates it through ChannelTypeDefinition::fromArray exactly like any
 * application-declared type. A host app that pre-declares `forum_topic` in its own
 * chatom.channel_types WINS (we never clobber an explicit override).
 */
final class ForumServiceProvider extends ServiceProvider
{
    /**
     * The channel-type name this package owns.
     */
    public const TYPE = 'forum_topic';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/forum.php', 'forum');

        $this->registerChannelType();
        $this->registerPanel();
        $this->app->tag([
            ForumVoteRebuilder::class,
            ForumRankRebuilder::class,
            ForumSearchRebuilder::class,
        ], 'chatom.repair.rebuilders');
    }

    public function boot(): void
    {
        $this->app->booted(function (): void {
            if (! $this->app->bound(PanelRegistry::class)) {
                return;
            }

            app(ForumCompanionContext::class)->assertSingleContext(
                app(PanelRegistry::class)->all(),
            );
        });

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadRoutesFrom(__DIR__.'/../routes/api.php');

        $this->registerRerankListener();
        $this->registerSearchProjectionListeners();
        $this->registerCommands();
    }

    /**
     * Dirty-flag a forum topic when a new post lands in it: a listener on core's
     * MessageSent, scoped to the forum panel, flips forum_topics.needs_rerank so the
     * out-of-band reranker recomputes. It NEVER computes hot_score inline — only marks
     * the topic — and correctness never depends on it (the command also sweeps
     * activity-changed topics).
     */
    private function registerRerankListener(): void
    {
        Event::listen(MessageSent::class, MarkTopicNeedsRerank::class);
    }

    /**
     * Feed the forum search projection (chatom_forum_search_document) from the core
     * message lifecycle: MessageSent upserts a doc from the new post (forum panel only —
     * a chat message never creates a forum search doc), MessageEdited re-projects the
     * edited body, MessageDeleted drops the doc. The projection is a fast, out-of-band
     * index rebuild; it never mutates the post that triggered it.
     */
    private function registerSearchProjectionListeners(): void
    {
        Event::listen(MessageSent::class, [ProjectSearchDocument::class, 'onSent']);
        Event::listen(MessageEdited::class, [ProjectSearchDocument::class, 'onEdited']);
        Event::listen(MessageDeleted::class, [ProjectSearchDocument::class, 'onDeleted']);
    }

    /**
     * Register the reranker artisan command (chatom:forum:rerank) so it is
     * schedulable — it is the SOURCE OF TRUTH for hot/top and is idempotent.
     */
    private function registerCommands(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->commands([RerankTopicsCommand::class]);
    }

    /**
     * Push the forum_topic definition onto chatom.channel_types so the lazily-built
     * ChannelTypeRegistry hydrates it from config. Skipped when the host app already
     * declares the type (an explicit override always wins).
     */
    private function registerChannelType(): void
    {
        /** @var array<string, array<string, mixed>> $types */
        $types = $this->app['config']->get('chatom.channel_types', []);

        if (array_key_exists(self::TYPE, $types)) {
            return;
        }

        $types[self::TYPE] = self::definition();

        $this->app['config']->set('chatom.channel_types', $types);
    }

    /**
     * Push the forum panel provider FQCN onto chatom.panels so the lazily-built
     * PanelRegistry resolves it from config (D12). Config-cache safe by DESIGN —
     * a plain FQCN string is appended in register(), BEFORE the registry singleton
     * is built from config — mirroring how the channel type is registered above.
     * The forum runs on its OWN panel so its conversational state lives in isolated
     * forum_* tables, separate from the default chat messenger. Skipped when the
     * provider is already registered (an explicit host declaration always wins).
     */
    private function registerPanel(): void
    {
        /** @var array<int, class-string> $panels */
        $panels = $this->app['config']->get('chatom.panels', []);

        if (in_array(ForumPanelProvider::class, $panels, strict: true)) {
            return;
        }

        $panels[] = ForumPanelProvider::class;

        $this->app['config']->set('chatom.panels', $panels);
    }

    /**
     * The config-cache-safe definition block for forum_topic — scalars and arrays
     * only, hydrated by ChannelTypeDefinition::fromArray. A threaded, moderated
     * topic: threads on, reactions on, a slow-mode floor to curb floods, and a
     * moderation-leaning grant matrix where only owners and moderators delete any
     * message or lock the room (UpdateChannel).
     *
     * The forum pre-publish gate pipe (ContentLimitsPipe, a REJECT gate) is appended as
     * this type's extra_pipes, so it runs on the send pipeline ONLY for forum posts
     * (never chat) — and it is DEFAULT-OFF, a no-op until a host raises a threshold in
     * config('forum.moderation.*'). The APPROVAL-HOLD status gate is DEFERRED (see the
     * config('forum.moderation') docblock).
     *
     * @return array<string, mixed>
     */
    public static function definition(): array
    {
        return [
            'typing_events' => true,
            'read_events' => true,
            'reactions' => true,
            'threads' => true,
            'attachments' => true,
            'slow_mode_seconds' => 5,
            'grants' => self::grants(),
            'extra_pipes' => [
                ContentLimitsPipe::class,
            ],
        ];
    }

    /**
     * Role => list<ChannelAction value> grant matrix for forum_topic, derived from
     * the ChannelAction and MemberRole enums (no magic strings, so an enum-case
     * rename propagates by construction).
     *
     * @return array<string, array<int, string>>
     */
    private static function grants(): array
    {
        return [
            MemberRole::Owner->value => self::allActions(),
            MemberRole::Moderator->value => self::values([
                ChannelAction::SendMessage,
                ChannelAction::EditOwnMessage,
                ChannelAction::DeleteOwnMessage,
                ChannelAction::DeleteAnyMessage,
                ChannelAction::UpdateChannel,
                ChannelAction::RemoveMembers,
                ChannelAction::PinMessage,
                ChannelAction::MuteMembers,
                ChannelAction::AddReaction,
                ChannelAction::InteractWithExtension,
                ChannelAction::CreateTopic,
                ChannelAction::AcceptAnswer,
                ChannelAction::ManageTags,
            ]),
            MemberRole::Member->value => self::values([
                ChannelAction::SendMessage,
                ChannelAction::EditOwnMessage,
                ChannelAction::DeleteOwnMessage,
                ChannelAction::AddReaction,
                ChannelAction::InteractWithExtension,
                ChannelAction::CreateTopic,
                ChannelAction::AcceptAnswer,
            ]),
            MemberRole::Guest->value => self::values([
                ChannelAction::AddReaction,
            ]),
        ];
    }

    /**
     * Every ChannelAction value — the owner's full grant set. Derived from the
     * enum, so a new case automatically widens the owner grant.
     *
     * @return array<int, string>
     */
    private static function allActions(): array
    {
        return self::values(ChannelAction::cases());
    }

    /**
     * Lower a list of ChannelAction enums to their string values.
     *
     * @param  array<int, ChannelAction>  $actions
     * @return array<int, string>
     */
    private static function values(array $actions): array
    {
        return array_map(
            static fn (ChannelAction $action): string => $action->value,
            $actions,
        );
    }
}
