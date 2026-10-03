<?php

declare(strict_types=1);

namespace Chatom\Forum;

use Chatom\Attributes\Spi;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Forum\Internal\Console\RerankTopicsCommand;
use Chatom\Forum\Internal\Pipeline\ContentLimitsStage;
use Chatom\Forum\Internal\Pipeline\MarkTopicNeedsRerank;
use Chatom\Forum\Internal\Pipeline\ProjectSearchDocument;
use Chatom\Forum\Internal\Repair\ForumRankRebuilder;
use Chatom\Forum\Internal\Repair\ForumSearchRebuilder;
use Chatom\Forum\Internal\Repair\ForumVoteRebuilder;
use Chatom\Forum\Internal\Schema\ForumSchemaComponent;
use Chatom\Forum\Internal\Sections\ForumContentLimitsSection;
use Chatom\Forum\Internal\Sections\ForumModerationSection;
use Chatom\Forum\Internal\Sections\ForumSection;
use Chatom\Forum\Internal\Services\ForumCompanionContext;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Members\Enums\MemberRole;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\LegacyRegistration;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Illuminate\Foundation\Application;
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
        $this->app->bind(ForumSchemaComponent::class, static fn (Application $app, array $parameters): ForumSchemaComponent => new ForumSchemaComponent($parameters['sections']->get(ForumSettings::class)->space));
        LegacyRegistration::schemaComponent($this->app, ForumSchemaComponent::class);

        LegacyRegistration::stage($this->app, StageDefinition::make('forum.content-limits')->for('message.send')->in(Phase::Validate)
            ->onlyFor(channelType: self::TYPE)->handledBy(ContentLimitsStage::class));
        foreach (self::stages() as $stage) {
            LegacyRegistration::stage($this->app, $stage);
        }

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

        $this->registerCommands();
    }

    /** @return list<StageDefinition> */
    public static function stages(): array
    {
        return [
            StageDefinition::make('forum.mark-rerank')->for('message.send')->in(Phase::AfterCommit)
                ->effects(Effects::External)->onlyFor(channelType: self::TYPE)->before('core.dispatch-events')->handledBy(MarkTopicNeedsRerank::class),
            StageDefinition::make('forum.project-search')->for('message.send', 'message.edit', 'message.delete')->in(Phase::AfterCommit)
                ->effects(Effects::External)->onlyFor(channelType: self::TYPE)->before('core.dispatch-events')->handledBy(ProjectSearchDocument::class),
        ];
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

        $this->publishes([__DIR__.'/../config/chatom-forum.php' => config_path('chatom-forum.php')], 'chatom-forum-config');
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
     * @return array<string, mixed>
     */
    public static function definition(): array
    {
        return [
            'typing_events' => true,
            'read_events' => true,
            'reactions' => true,
            'threads' => true,
            'features' => ['attachments' => true],
            'slow_mode_seconds' => 5,
            'grants' => self::grants(),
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
