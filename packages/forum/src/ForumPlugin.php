<?php

declare(strict_types=1);

namespace Chatom\Forum;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Diagnostics\Data\HealthCheckDefinition;
use Chatom\Forum\Audit\Internal\ForumFlagAuditConsumer;
use Chatom\Forum\Internal\Console\RerankTopicsCommand;
use Chatom\Forum\Internal\Events\ForumEventCatalogue;
use Chatom\Forum\Internal\Events\RecordForumEvents;
use Chatom\Forum\Internal\ForumContextHealthCheck;
use Chatom\Forum\Internal\Pipeline\ContentLimitsStage;
use Chatom\Forum\Internal\Pipeline\LockForumChannel;
use Chatom\Forum\Internal\Pipeline\LockPostAuthority;
use Chatom\Forum\Internal\Pipeline\MarkTopicNeedsRerank;
use Chatom\Forum\Internal\Pipeline\ProjectSearchDocument;
use Chatom\Forum\Internal\Pipeline\RecordForumAudit;
use Chatom\Forum\Internal\Repair\ForumRankRebuilder;
use Chatom\Forum\Internal\Repair\ForumSearchRebuilder;
use Chatom\Forum\Internal\Repair\ForumVoteRebuilder;
use Chatom\Forum\Internal\Schema\ForumSchemaComponent;
use Chatom\Forum\Internal\Sections\ForumContentLimitsSection;
use Chatom\Forum\Internal\Sections\ForumModerationSection;
use Chatom\Forum\Internal\Sections\ForumSection;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Moderation\Internal\Data\FlagPostCommand;
use Chatom\Forum\Moderation\Internal\Data\HidePostCommand;
use Chatom\Forum\Moderation\Internal\Data\ResolveFlagCommand;
use Chatom\Forum\Moderation\Internal\Data\RestorePostCommand;
use Chatom\Forum\Moderation\Internal\Pipeline\AuthorizeModeration;
use Chatom\Forum\Moderation\Internal\Pipeline\PersistFlagPost;
use Chatom\Forum\Moderation\Internal\Pipeline\PersistHidePost;
use Chatom\Forum\Moderation\Internal\Pipeline\PersistResolveFlag;
use Chatom\Forum\Moderation\Internal\Pipeline\PersistRestorePost;
use Chatom\Forum\ReadState\Internal\Data\MarkTopicReadCommand;
use Chatom\Forum\ReadState\Internal\Pipeline\AuthorizeRead;
use Chatom\Forum\ReadState\Internal\Pipeline\PersistMarkRead;
use Chatom\Forum\Search\Internal\Services\ProjectForumSearchChanges;
use Chatom\Forum\Search\Internal\Services\RetractPrivateChannelSearch;
use Chatom\Forum\Subscriptions\Internal\Data\DeleteSubscriptionCommand;
use Chatom\Forum\Subscriptions\Internal\Data\SetSubscriptionCommand;
use Chatom\Forum\Subscriptions\Internal\Pipeline\AuthorizeSubscription;
use Chatom\Forum\Subscriptions\Internal\Pipeline\PersistDeleteSubscription;
use Chatom\Forum\Subscriptions\Internal\Pipeline\PersistSetSubscription;
use Chatom\Forum\Topics\Enums\ForumAction;
use Chatom\Forum\Topics\Internal\Data\AcceptAnswerCommand;
use Chatom\Forum\Topics\Internal\Data\CreateTopicCommand;
use Chatom\Forum\Topics\Internal\Pipeline\AuthorizeAcceptAnswer;
use Chatom\Forum\Topics\Internal\Pipeline\AuthorizeCreateTopic;
use Chatom\Forum\Topics\Internal\Pipeline\CreateTopicReceipts;
use Chatom\Forum\Topics\Internal\Pipeline\PersistAcceptAnswer;
use Chatom\Forum\Topics\Internal\Pipeline\PersistCreateTopic;
use Chatom\Forum\Topics\Internal\Pipeline\ValidateCreateTopic;
use Chatom\Forum\Votes\Internal\Data\CastVoteCommand;
use Chatom\Forum\Votes\Internal\Pipeline\AuthorizeVote;
use Chatom\Forum\Votes\Internal\Pipeline\PersistCastVote;
use Chatom\Members\Enums\MemberRole;
use Chatom\Operations\Pipeline\CoreStages;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\OperationDefinition;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Outbox\Data\OutboxConsumerDefinition;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\Data\CommandDefinition;
use Chatom\Plugins\Data\ConfigSectionDefinition;
use Chatom\Plugins\Data\SchemaDefinition;
use Chatom\Plugins\Data\SpaceDefinition;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Repair\Data\RebuilderDefinition;

/**
 * Forum topics over the chat core: the `forum_topic` channel type and its space, the forum tables, ranking, search and
 * moderation, and the ten forum operations (every write the HTTP API makes). Files use core's MessageFileSource slot
 * when the host enables attachments and binds a file model (`chatom-forum.models`); forum has no attachments dependency.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class ForumPlugin implements Plugin
{
    public const string ID = 'chatom.forum';

    /** The channel-type name this package owns. */
    public const string TYPE = 'forum_topic';

    public const array CONFIG_SECTIONS = [ForumSection::class, ForumModerationSection::class, ForumContentLimitsSection::class];

    public const string CREATE_TOPIC = 'forum.create-topic';

    public const string ACCEPT_ANSWER = 'forum.accept-answer';

    public const string CAST_VOTE = 'forum.cast-vote';

    public const string FLAG_POST = 'forum.flag-post';

    public const string HIDE_POST = 'forum.hide-post';

    public const string RESTORE_POST = 'forum.restore-post';

    public const string RESOLVE_FLAG = 'forum.resolve-flag';

    public const string SET_SUBSCRIPTION = 'forum.set-subscription';

    public const string DELETE_SUBSCRIPTION = 'forum.delete-subscription';

    public const string MARK_READ = 'forum.mark-read';

    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: self::ID, resourceRoot: dirname(__DIR__).'/resources');
    }

    public function register(PluginRegistrar $registrar): void
    {
        foreach (ForumEventCatalogue::families() as $family) {
            $registrar->eventFamily($family);
        }
        $registrar
            ->outboxConsumerDefinition(new OutboxConsumerDefinition('chatom.forum.flag-audit', ForumFlagAuditConsumer::class))
            ->configDefinitions(new ConfigSectionDefinition('chatom-forum', ForumSection::class), new ConfigSectionDefinition('chatom-forum.moderation', ForumModerationSection::class), new ConfigSectionDefinition('chatom-forum.moderation.content_limits', ForumContentLimitsSection::class))
            ->schemaDefinition(new SchemaDefinition('forum', ForumSchemaComponent::class))
            ->channelType(self::TYPE, self::channelType())
            ->channelActions(ForumAction::class)
            ->spaceDefinition(new SpaceDefinition('forum', ForumSpaceProvider::class, ForumSettings::class, 'space'))
            ->rebuilderDefinition(new RebuilderDefinition('PRJ-FORUM-VOTE', ForumVoteRebuilder::class))
            ->rebuilderDefinition(new RebuilderDefinition('PRJ-FORUM-RANK', ForumRankRebuilder::class))
            ->rebuilderDefinition(new RebuilderDefinition('PRJ-FORUM-SEARCH', ForumSearchRebuilder::class))
            ->routes(__DIR__.'/../routes/api.php')
            ->commandDefinitions(new CommandDefinition('chatom:forum:rerank', RerankTopicsCommand::class))
            ->healthCheckDefinition(new HealthCheckDefinition('forum.context', ForumContextHealthCheck::class));

        foreach (self::stages() as $stage) {
            $registrar->stage($stage);
        }

        $this->operations($registrar);
    }

    /**
     * The `message.send` / `message.edit` / `message.delete` stages of forum topics.
     *
     * @return list<StageDefinition>
     */
    public static function stages(): array
    {
        return [
            StageDefinition::make('forum.content-limits')->for('message.send')->in(Phase::Validate)
                ->onlyFor(channelType: self::TYPE)->handledBy(ContentLimitsStage::class),
            // A new post marks its topic for the next rerank in the transaction that stores the post: a crash after the
            // commit cannot leave a post in the stream whose topic was never marked.
            StageDefinition::make('forum.mark-rerank')->for('message.send')->in(Phase::Project)
                ->effects(Effects::Db)->onlyFor(channelType: self::TYPE)->handledBy(MarkTopicNeedsRerank::class),
            // The deleted post and its recoverable dirty marker commit together.
            StageDefinition::make('forum.mark-rerank-deleted')->for('message.delete')->in(Phase::Project)
                ->effects(Effects::Db)->onlyFor(channelType: self::TYPE)->handledBy(MarkTopicNeedsRerank::class),
            // Compatibility stage ID; the polling reranker owns score recovery.
            StageDefinition::make('forum.rescore-deleted')->for('message.delete')->in(Phase::AfterCommit)
                ->effects(Effects::Dispatch)->onlyFor(channelType: self::TYPE)->before(CoreStages::DISPATCH_EVENTS)->handledBy(MarkTopicNeedsRerank::class),
            StageDefinition::make('forum.project-search')->for('message.send', 'message.edit', 'message.delete')->in(Phase::Project)
                ->effects(Effects::Db)->onlyFor(channelType: self::TYPE)->handledBy(ProjectSearchDocument::class),
            StageDefinition::make('forum.project-owned-search')->for(self::ACCEPT_ANSWER, self::CAST_VOTE, self::HIDE_POST, self::RESTORE_POST)
                ->in(Phase::Project)->effects(Effects::Db)->handledBy(ProjectForumSearchChanges::class),
            StageDefinition::make('forum.retract-private-search')->for('channel.update')->in(Phase::Project)
                ->effects(Effects::Db)->onlyFor(channelType: self::TYPE)->handledBy(RetractPrivateChannelSearch::class),
        ];
    }

    /**
     * The threaded, moderated topic: threads on, reactions on, a slow-mode floor to curb floods, and
     * a moderation-leaning grant matrix where only owners and moderators delete any message or lock the channel
     * (UpdateChannel). The host may still override it under `chatom.channel_types.forum_topic`.
     */
    public static function channelType(): ChannelTypeDefinition
    {
        return new ChannelTypeDefinition(
            typingEvents: true,
            readEvents: true,
            reactions: true,
            threads: true,
            slowModeSeconds: 5,
            grants: self::grants(),
        );
    }

    /**
     * Each forum operation: its command, the Authorize stage that gates it (before a single row is written) and runs
     * again as its Reauthorize stage on the locked rows, its Persist stage (the write of the old Action, inside the
     * operation's one space transaction) and, where the old Action did, the after-commit audit row.
     */
    private function operations(PluginRegistrar $registrar): void
    {
        $postOperations = [self::ACCEPT_ANSWER, self::CAST_VOTE, self::FLAG_POST, self::HIDE_POST, self::RESTORE_POST, self::RESOLVE_FLAG];
        $registrar->stage(StageDefinition::make('forum.record-integration-events')
            ->for(...[self::CREATE_TOPIC, ...$postOperations, self::SET_SUBSCRIPTION, self::DELETE_SUBSCRIPTION, self::MARK_READ])
            ->in(Phase::Record)->effects(Effects::Db)->handledBy(RecordForumEvents::class));
        $registrar->stage(StageDefinition::make('forum.lock-post-authority')->for(...$postOperations)->in(Phase::Lock)->handledBy(LockPostAuthority::class));
        $registrar->stage(StageDefinition::make('forum.lock-channel-authority')->for(self::MARK_READ, self::SET_SUBSCRIPTION)->in(Phase::Lock)->handledBy(LockForumChannel::class));
        foreach ([['forum.reauthorize-post-moderation', 'forum.reauthorize-moderation', [self::FLAG_POST, self::HIDE_POST, self::RESTORE_POST, self::RESOLVE_FLAG]], ['forum.reauthorize-post-vote', 'forum.reauthorize-vote', [self::CAST_VOTE]], ['forum.reauthorize-post-answer', 'forum.reauthorize-accept-answer', [self::ACCEPT_ANSWER]]] as [$id, $after, $operations]) {
            $registrar->stage(StageDefinition::make($id)->for(...$operations)->in(Phase::Reauthorize)->after($after)->handledBy(LockPostAuthority::class));
        }
        $registrar
            ->operation(OperationDefinition::make(self::CREATE_TOPIC)->receipts(CreateTopicReceipts::class)->command(CreateTopicCommand::class))
            ->stage(self::authorize('forum.authorize-create-topic', AuthorizeCreateTopic::class, self::CREATE_TOPIC))
            ->stage(self::reauthorize('forum.reauthorize-create-topic', AuthorizeCreateTopic::class, self::CREATE_TOPIC))
            ->stage(StageDefinition::make('forum.validate-create-topic')->for(self::CREATE_TOPIC)->in(Phase::Validate)->handledBy(ValidateCreateTopic::class))
            ->stage(self::persist('forum.persist-create-topic', PersistCreateTopic::class, self::CREATE_TOPIC))
            ->operation(OperationDefinition::make(self::ACCEPT_ANSWER)->command(AcceptAnswerCommand::class))
            ->stage(self::authorize('forum.authorize-accept-answer', AuthorizeAcceptAnswer::class, self::ACCEPT_ANSWER))
            ->stage(self::reauthorize('forum.reauthorize-accept-answer', AuthorizeAcceptAnswer::class, self::ACCEPT_ANSWER))
            ->stage(self::persist('forum.persist-accept-answer', PersistAcceptAnswer::class, self::ACCEPT_ANSWER))
            ->operation(OperationDefinition::make(self::CAST_VOTE)->command(CastVoteCommand::class))
            ->stage(self::authorize('forum.authorize-vote', AuthorizeVote::class, self::CAST_VOTE))
            ->stage(self::reauthorize('forum.reauthorize-vote', AuthorizeVote::class, self::CAST_VOTE))
            ->stage(self::persist('forum.persist-cast-vote', PersistCastVote::class, self::CAST_VOTE))
            ->operation(OperationDefinition::make(self::FLAG_POST)->command(FlagPostCommand::class))
            ->operation(OperationDefinition::make(self::HIDE_POST)->command(HidePostCommand::class))
            ->operation(OperationDefinition::make(self::RESTORE_POST)->command(RestorePostCommand::class))
            ->operation(OperationDefinition::make(self::RESOLVE_FLAG)->command(ResolveFlagCommand::class))
            ->stage(self::authorize('forum.authorize-moderation', AuthorizeModeration::class, self::FLAG_POST, self::HIDE_POST, self::RESTORE_POST, self::RESOLVE_FLAG))
            ->stage(self::reauthorize('forum.reauthorize-moderation', AuthorizeModeration::class, self::FLAG_POST, self::HIDE_POST, self::RESTORE_POST, self::RESOLVE_FLAG))
            ->stage(self::persist('forum.persist-flag-post', PersistFlagPost::class, self::FLAG_POST))
            ->stage(self::persist('forum.persist-hide-post', PersistHidePost::class, self::HIDE_POST))
            ->stage(self::persist('forum.persist-restore-post', PersistRestorePost::class, self::RESTORE_POST))
            ->stage(self::persist('forum.persist-resolve-flag', PersistResolveFlag::class, self::RESOLVE_FLAG))
            ->operation(OperationDefinition::make(self::SET_SUBSCRIPTION)->command(SetSubscriptionCommand::class))
            ->operation(OperationDefinition::make(self::DELETE_SUBSCRIPTION)->command(DeleteSubscriptionCommand::class))
            ->stage(self::authorize('forum.authorize-subscription', AuthorizeSubscription::class, self::SET_SUBSCRIPTION, self::DELETE_SUBSCRIPTION))
            ->stage(self::reauthorize('forum.reauthorize-subscription', AuthorizeSubscription::class, self::SET_SUBSCRIPTION, self::DELETE_SUBSCRIPTION))
            ->stage(self::persist('forum.persist-set-subscription', PersistSetSubscription::class, self::SET_SUBSCRIPTION))
            ->stage(self::persist('forum.persist-delete-subscription', PersistDeleteSubscription::class, self::DELETE_SUBSCRIPTION))
            ->operation(OperationDefinition::make(self::MARK_READ)->command(MarkTopicReadCommand::class))
            ->stage(self::authorize('forum.authorize-read', AuthorizeRead::class, self::MARK_READ))
            ->stage(self::reauthorize('forum.reauthorize-read', AuthorizeRead::class, self::MARK_READ))
            ->stage(self::persist('forum.persist-mark-read', PersistMarkRead::class, self::MARK_READ))
            ->stage(StageDefinition::make('forum.record-audit')->for(self::ACCEPT_ANSWER, self::HIDE_POST, self::RESTORE_POST)->in(Phase::Record)
                ->effects(Effects::Db)->handledBy(RecordForumAudit::class));
    }

    /** @param class-string<Stage> $handler */
    private static function authorize(string $id, string $handler, string ...$operations): StageDefinition
    {
        return StageDefinition::make($id)->for(...$operations)->in(Phase::Authorize)->handledBy($handler);
    }

    /**
     * The same Authorize stage again inside the space transaction: it locks the channel row, then the actor's seat,
     * and repeats its decision on those rows (ForumActorGuard).
     *
     * @param  class-string<Stage>  $handler
     */
    private static function reauthorize(string $id, string $handler, string ...$operations): StageDefinition
    {
        return StageDefinition::make($id)->for(...$operations)->in(Phase::Reauthorize)->handledBy($handler);
    }

    /** @param class-string<Stage> $handler */
    private static function persist(string $id, string $handler, string $operation): StageDefinition
    {
        return StageDefinition::make($id)->for($operation)->in(Phase::Persist)->effects(Effects::Db)->handledBy($handler);
    }

    /**
     * Role => list of grant keys for forum_topic, built from core's ChannelAction and the forum's own ForumAction, so
     * an enum-case rename propagates by construction.
     *
     * @return array<string, array<int, string>>
     */
    private static function grants(): array
    {
        return [
            MemberRole::Owner->value => self::values([...ChannelAction::cases(), ...ForumAction::cases()]),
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
                ForumAction::CreateTopic,
                ForumAction::AcceptAnswer,
                ForumAction::ManageTags,
            ]),
            MemberRole::Member->value => self::values([
                ChannelAction::SendMessage,
                ChannelAction::EditOwnMessage,
                ChannelAction::DeleteOwnMessage,
                ChannelAction::AddReaction,
                ChannelAction::InteractWithExtension,
                ForumAction::CreateTopic,
                ForumAction::AcceptAnswer,
            ]),
            MemberRole::Guest->value => self::values([
                ChannelAction::AddReaction,
            ]),
        ];
    }

    /**
     * Lower a list of actions to their grant keys.
     *
     * @param  array<int, ChannelAction|ForumAction>  $actions
     * @return array<int, string>
     */
    private static function values(array $actions): array
    {
        return array_map(
            static fn (ChannelAction|ForumAction $action): string => $action->value,
            $actions,
        );
    }
}
