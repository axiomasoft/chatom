<?php

declare(strict_types=1);

namespace Chatom\Forum;

use Chatom\Attributes\Spi;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Forum\Internal\Console\RerankTopicsCommand;
use Chatom\Forum\Internal\Pipeline\ContentLimitsPipe;
use Chatom\Forum\Internal\Repair\ForumRankRebuilder;
use Chatom\Forum\Internal\Repair\ForumSearchRebuilder;
use Chatom\Forum\Internal\Repair\ForumVoteRebuilder;
use Chatom\Forum\Internal\Sections\ForumContentLimitsSection;
use Chatom\Forum\Internal\Sections\ForumModerationSection;
use Chatom\Forum\Internal\Sections\ForumSection;
use Chatom\Forum\Internal\Services\ForumCompanionContext;
use Chatom\Forum\Ranking\Internal\Listeners\MarkTopicNeedsRerank;
use Chatom\Forum\Search\Internal\Listeners\ProjectSearchDocument;
use Chatom\Members\Enums\MemberRole;
use Chatom\Messages\Events\MessageDeleted;
use Chatom\Messages\Events\MessageEdited;
use Chatom\Messages\Events\MessageSent;
use Chatom\Plugins\LegacyRegistration;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Register cache-safe definitions while preserving explicit host overrides.
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
final class ForumServiceProvider extends ServiceProvider
{
    /**
     * The channel-type name this package owns.
     */
    public const TYPE = 'forum_topic';

    public const CONFIG_SECTIONS = [ForumSection::class, ForumModerationSection::class, ForumContentLimitsSection::class];

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/chatom-forum.php', 'chatom-forum');
        LegacyRegistration::configSections($this->app, ...self::CONFIG_SECTIONS);

        $this->registerChannelType();
        $this->registerSpace();
        $this->app->tag([
            ForumVoteRebuilder::class,
            ForumRankRebuilder::class,
            ForumSearchRebuilder::class,
        ], 'chatom.repair.rebuilders');
    }

    public function boot(): void
    {
        $this->app->booted(function (): void {
            if (! $this->app->bound(SpaceDefinitions::class)) {
                return;
            }

            app(ForumCompanionContext::class)->assertSingleContext(
                app(SpaceDefinitions::class)->all(),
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
     * MessageSent, scoped to the forum space, flips forum_topics.needs_rerank so the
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
     * message lifecycle: MessageSent upserts a doc from the new post (forum space only —
     * a message never creates a forum search doc), MessageEdited re-projects the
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

    /** Preserve an explicit host declaration. */
    private function registerChannelType(): void
    {
        LegacyRegistration::channelType($this->app, self::TYPE, self::definition());
    }

    /** Preserve an explicit host declaration. */
    private function registerSpace(): void
    {
        LegacyRegistration::space($this->app, ForumSpaceProvider::class);
    }

    /**
     * The config-cache-safe definition block for forum_topic — scalars and arrays
     * only, hydrated by ChannelTypeDefinition::fromArray. A threaded, moderated
     * topic: threads on, reactions on, a slow-mode floor to curb floods, and a
     * moderation-leaning grant matrix where only owners and moderators delete any
     * message or lock the channel (UpdateChannel).
     *
     * The forum pre-publish gate pipe (ContentLimitsPipe, a REJECT gate) is appended as
     * this type's extra_pipes, so it runs on the send pipeline ONLY for forum posts
     * (never chat) — and it is DEFAULT-OFF, a no-op until a host raises a threshold in
     * config('chatom-forum.moderation.*'). The APPROVAL-HOLD status gate is DEFERRED (see the
     * config('chatom-forum.moderation') docblock).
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
