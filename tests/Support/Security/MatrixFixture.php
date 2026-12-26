<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Security;

use Chatom\Actors\Data\ActorRef;
use Chatom\Agents\Contracts\AgentTrigger;
use Chatom\Agents\Data\AgentDefinition;
use Chatom\Agents\Data\AgentInvocation;
use Chatom\Agents\Data\AgentMessageSnapshot;
use Chatom\Agents\Internal\Services\AgentInvocationFactory;
use Chatom\Agents\Triggers\MentionTrigger;
use Chatom\Attachments\Internal\Services\AttachmentService;
use Chatom\Authorization\Internal\Jobs\ReauthorizeScopedWork;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data as ChannelCommands;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Contracts\Documents;
use Chatom\Documents\Data\ActOnNode;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Forum\Internal\Services\ForumOperations;
use Chatom\Forum\Moderation\Internal\Data as ModerationCommands;
use Chatom\Forum\Moderation\Internal\Models\ForumFlag;
use Chatom\Forum\Moderation\Internal\Models\ForumModerationAction;
use Chatom\Forum\ReadState\Internal\Data\MarkTopicReadCommand;
use Chatom\Forum\ReadState\Internal\Models\ForumTopicUserState;
use Chatom\Forum\Subscriptions\Internal\Data as SubscriptionCommands;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionLevel;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionTarget;
use Chatom\Forum\Subscriptions\Internal\Models\ForumSubscription;
use Chatom\Forum\Tests\Support\PortInputs;
use Chatom\Forum\Topics\Internal\Data as TopicCommands;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Votes\Internal\Data\CastVoteCommand;
use Chatom\Forum\Votes\Internal\Models\ForumMessageVote;
use Chatom\Members\Contracts\Members;
use Chatom\Members\Data as MemberCommands;
use Chatom\Members\Enums\MemberRole;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data as MessageCommands;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Messages\Internal\Views\MessageViewMapper;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Contracts\Operations;
use Chatom\Pins\Contracts\Pins;
use Chatom\Pins\Data\PinMessage;
use Chatom\Pins\Data\UnpinMessage;
use Chatom\Poll\Internal\Models\PollVote;
use Chatom\Poll\Models\Internal\PollExtension;
use Chatom\Reactions\Contracts\Reactions;
use Chatom\Reactions\Data\AddReaction;
use Chatom\Reactions\Data\RemoveReaction;
use Chatom\ReadState\Contracts\ReadState;
use Chatom\ReadState\Data\MarkRead;
use Chatom\Realtime\Contracts\Realtime;
use Chatom\Realtime\Data\PresenceOf;
use Chatom\Realtime\Data\TypingIn;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Testkit\Internal\Actors\TestActor;
use Chatom\Testkit\Internal\Plugins\FixturePlugins;
use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Enums\Internal\DeliveryScope;
use Chatom\Webhooks\Internal\Services\EndpointAudience;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

final class MatrixFixture
{
    public const string OWNER = '01970524-0000-7000-8000-000000000001';

    public const string ACTOR = '01970524-0000-7000-8000-000000000002';

    public const string TARGET = '01970524-0000-7000-8000-000000000003';

    public const string CHANNEL = '01970524-0000-7000-8000-000000000004';

    public Channel $channel;

    public Message $message;

    public ?ForumTopic $topic = null;

    public ?ForumFlag $flag = null;

    public TestActor $actor;

    public TestActor $owner;

    public TestActor $target;

    public ActorRef $ref;

    public SpaceId $space;

    public mixed $disk;

    public ?WebhookEndpoint $endpoint = null;

    public ?AgentInvocation $agentInvocation = null;

    public ?MatrixAgentHandler $agentHandler = null;

    public ?ReauthorizeScopedWork $scopeJob = null;

    public function __construct(public array $row, public string $role)
    {
        ChatomConfig::set('chatom.actors.providers', [MatrixActorProvider::class]);
        ChatomConfig::set('chatom.drivers.broadcast', 'null');
        $diskName = 'matrix-attachments-'.getmypid();
        ChatomConfig::set('chatom-attachments.disk', $diskName);
        app()->instance(DnsResolver::class, new class implements DnsResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
        Queue::fake();
        $this->disk = Storage::fake($diskName);
        $this->actor = new TestActor(self::ACTOR);
        $this->owner = new TestActor(self::OWNER);
        $this->target = new TestActor(self::TARGET);
        $this->ref = ActorRef::of('user', self::ACTOR);
        $this->space = SpaceId::from($row['space']);
        $definition = app(SpaceDefinitions::class)->get($this->space);
        $channelClass = $definition->model('channel');
        $memberClass = $definition->model('member');

        if ($row['space'] === 'forum') {
            $this->topic = app(ForumOperations::class)->runFor(ForumTopic::class, 'forum.create-topic', $this->owner, new TopicCommands\CreateTopicCommand('Matrix fixture', $this->owner, 'First post'));
            $this->channel = $channelClass::query()->findOrFail($this->topic->channel_id);
            $this->message = $definition->model('message')::query()->findOrFail($this->topic->first_message_id);
            $memberClass::query()->where('channel_id', $this->channel->getKey())->update(['channel_role' => 'owner']);
        } else {
            $this->channel = $channelClass::query()->create(['id' => self::CHANNEL, 'type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => self::OWNER]);
            $this->seat($memberClass, self::OWNER, MemberRole::Owner);
            $content = $row['op'] === 'node.act' ? self::pollDocument() : MessageDocument::fromPlainText('Existing post');
            $sent = app(Messages::class)->send(new MessageCommands\SendMessage(ChannelId::from($this->channel->getKey()), ActorRef::of('user', self::OWNER), $content, space: $this->space));
            $this->message = $definition->model('message')::query()->findOrFail($sent->message->id->value);
            // Own-message edit/delete rows need ownership even when the actor lacks a grant.
            $this->message->forceFill(['sender_id' => self::ACTOR])->save();
        }
        $this->seat($memberClass, self::TARGET, MemberRole::Member);

        if (($row['scenario'] ?? '') === 'replay') {
            // Commit a real receipt before applying the role or absence being tested.
            $this->seat($memberClass, self::ACTOR, MemberRole::Member);
            app(Documents::class)->act(new ActOnNode(MessageCommands\MessageId::from($this->message->getKey()), 'matrix-poll', 'vote', 'a', $this->ref, 'matrix-vote', $this->space));
            $memberClass::query()->where('channel_id', $this->channel->getKey())->where('actor_id', self::ACTOR)->delete();
        }

        if (! in_array($role, ['outsider', 'other_space'], true)) {
            $this->seat($memberClass, self::ACTOR, in_array($role, ['guest', 'moderator', 'owner'], true) ? MemberRole::from($role) : MemberRole::Member);

            if ($row['op'] === 'worker.scope') {
                $this->prepareScope();
            }

            if ($role === 'muted') {
                app(Members::class)->mute(new MemberCommands\MuteMember(ChannelId::from($this->channel->getKey()), $this->ref, now()->addHour()->toDateTimeImmutable(), ActorRef::of('user', self::OWNER), $this->space));
            }

            if ($role === 'removed') {
                app(Members::class)->remove(new MemberCommands\RemoveMember(ChannelId::from($this->channel->getKey()), $this->ref, ActorRef::of('user', self::OWNER), $this->space));
            }
        }

        if ($row['op'] === 'worker.scope' && ! $this->scopeJob instanceof ReauthorizeScopedWork) {
            $this->prepareScope();
        }

        if ($role === 'other_space') {
            $other = app(SpaceDefinitions::class)->get(SpaceId::from($row['space'] === 'default' ? 'forum' : 'default'));
            $other->model('channel')::query()->create(['id' => $this->channel->getKey(), 'type' => $row['space'] === 'default' ? 'forum_topic' : 'messaging', 'created_by_type' => 'user', 'created_by_id' => self::ACTOR]);
            $this->seat($other->model('member'), self::ACTOR, MemberRole::Owner);
        }
        $this->channel->refresh();

        if ($row['op'] === 'channel.unarchive') {
            app(Channels::class)->archive(new ChannelCommands\ArchiveChannel(ChannelId::from($this->channel->getKey()), ActorRef::of('user', self::OWNER), $this->channel->revision, $this->space));
            $this->channel->refresh();
        }

        if ($row['op'] === 'member.add') {
            $memberClass::query()->where('channel_id', $this->channel->getKey())->where('actor_id', self::TARGET)->delete();
        }

        if ($row['op'] === 'member.unmute') {
            $memberClass::query()->where('channel_id', $this->channel->getKey())->where('actor_id', self::TARGET)->update(['muted_until' => now()->addHour()]);
        }

        if ($row['op'] === 'pin.remove') {
            app(Pins::class)->pin(new PinMessage(MessageCommands\MessageId::from($this->message->getKey()), ActorRef::of('user', self::OWNER), $this->space));
        }

        if ($row['op'] === 'reaction.remove') {
            // A pre-existing own reaction may survive role/mute/removal changes.
            $definition->model('reaction')::query()->create(['message_id' => $this->message->getKey(), 'actor_type' => 'user', 'actor_id' => self::ACTOR, 'emoji' => '👍']);
        }

        if ($row['op'] === 'forum.restore-post') {
            app(Operations::class)->run('forum.hide-post', $this->space, ActorRef::of('user', self::OWNER), new ModerationCommands\HidePostCommand(PortInputs::message($this->message), PortInputs::channel($this->channel), $this->owner, $this->message->revision));
            $this->message->refresh();
        }

        if ($row['op'] === 'forum.resolve-flag') {
            $this->flag = ForumFlag::query()->create(['message_id' => $this->message->getKey(), 'flagger_member_type' => 'user', 'flagger_member_id' => self::TARGET, 'reason' => 'Fixture flag']);
        }

        if ($row['op'] === 'forum.delete-subscription') {
            ForumSubscription::query()->create(['member_type' => 'user', 'member_id' => ($row['scenario'] ?? '') === 'foreign-subscriber' ? self::TARGET : self::ACTOR, 'target_type' => 'topic', 'target_id' => $this->channel->getKey(), 'level' => 'watching']);
        }

        if ($row['op'] === 'webhooks.assign-egress-profile') {
            $this->endpoint = app(EndpointAudience::class)->create(url: 'https://hooks.example.test', events: ['message.created'], secret: 'whsec_s8U8CIKIR/EbMIOlsfqD3fZ1ERJlPw/Z1WN1QJLsZfc=', scope: DeliveryScope::TrustedGlobal, scopeAllowlist: ['default']);
        }

        if ($row['op'] === 'worker.agent') {
            $this->prepareAgent();
        }

        if (($row['scenario'] ?? '') === 'creator-denied') {
            ChatomConfig::set('chatom-forum.creator_role', 'guest');
        }
    }

    private function seat(string $class, string $id, MemberRole $role, string $type = 'user'): void
    {
        $class::query()->create(['channel_id' => $this->channel->getKey(), 'actor_type' => $type, 'actor_id' => $id, 'channel_role' => $role, 'joined_at' => now(), 'notifications' => false]);
    }

    public static function pollDocument(): MessageDocument
    {
        return MessageDocument::fromArray(['type' => 'doc', 'content' => [['type' => 'extension', 'attrs' => ['ext' => 'chatom.poll', 'version' => 1, 'instanceId' => 'matrix-poll', 'fallbackText' => 'Choose A or B', 'data' => ['question' => 'Choose', 'options' => [['id' => 'a', 'label' => 'A'], ['id' => 'b', 'label' => 'B']], 'allowMultiselect' => false]]]]]);
    }

    public function snapshot(): array
    {
        $result = [];
        foreach (['default', 'forum'] as $name) {
            $space = app(SpaceDefinitions::class)->get(SpaceId::from($name));
            $db = DB::connection($space->connectionName());
            foreach (['channels', 'members', 'messages', 'outbox', 'receipts', 'reactions', 'pins', 'attachments', 'webhook_endpoints', 'webhook_deliveries'] as $table) {
                // Compare data as well as counts: an unauthorized update/delete must be visible.
                $query = $db->table($space->table($table));
                $identity = $table === 'receipts' ? ['actor_type', 'actor_id', 'operation', 'target_key', 'client_key'] : ['id'];
                foreach ($identity as $column) {
                    $query->orderBy($column);
                }
                // MySQL's receipt key digest is binary: hex it, so the full row still encodes and is compared.
                $result[$name.'.'.$table] = json_encode($query->get()->map(static fn (object $row): array => array_map(
                    static fn (mixed $value): mixed => is_string($value) && ! mb_check_encoding($value, 'UTF-8') ? 'hex:'.bin2hex($value) : $value,
                    (array) $row,
                ))->all(), JSON_THROW_ON_ERROR);
            }
        }
        foreach ([ForumTopic::class, ForumFlag::class, ForumModerationAction::class, ForumSubscription::class, ForumTopicUserState::class, ForumMessageVote::class, PollVote::class, PollExtension::class] as $class) {
            // Composite-key and non-`id` models share no ordering column: order by the full row content.
            $result[$class] = $class::query()->get()->sortBy(static fn (Model $model): string => json_encode($model->getAttributes(), JSON_THROW_ON_ERROR))->values()->toJson();
        }
        $result['files'] = $this->disk->allFiles();

        if (in_array($this->row['op'], ['typing.start', 'typing.stop', 'presence.online', 'presence.heartbeat'], true)) {
            $realtime = app(Realtime::class);
            $result['typing'] = array_map(static fn (ActorRef $actor): string => (string) $actor, $realtime->typing(new TypingIn(ChannelId::from($this->channel->getKey()), $this->space)));
            $result['online'] = $realtime->isOnline(new PresenceOf($this->ref));
            $result['last_seen'] = $realtime->lastSeen(new PresenceOf($this->ref))?->format('c');
        }

        return $result;
    }

    public function php(): void
    {
        $op = $this->row['op'];
        $channel = ChannelId::from($this->channel->getKey());
        $message = MessageCommands\MessageId::from($this->message->getKey());
        $target = ActorRef::of('user', self::TARGET);

        if (str_starts_with($op, 'forum.')) {
            $subscriber = ($this->row['scenario'] ?? '') === 'foreign-subscriber' ? $this->target : $this->actor;
            $command = match ($op) {
                'forum.create-topic' => new TopicCommands\CreateTopicCommand('New matrix topic', $this->actor, 'New body'),
                'forum.accept-answer' => new TopicCommands\AcceptAnswerCommand($this->topic, PortInputs::channel($this->channel), $this->message->getKey(), $this->actor),
                'forum.cast-vote' => new CastVoteCommand(PortInputs::message($this->message), PortInputs::channel($this->channel), $this->actor, 1),
                'forum.flag-post' => new ModerationCommands\FlagPostCommand(PortInputs::message($this->message), PortInputs::channel($this->channel), $this->actor, 'Report'),
                'forum.hide-post' => new ModerationCommands\HidePostCommand(PortInputs::message($this->message), PortInputs::channel($this->channel), $this->actor, $this->message->revision),
                'forum.restore-post' => new ModerationCommands\RestorePostCommand(PortInputs::message($this->message), PortInputs::channel($this->channel), $this->actor, $this->message->revision),
                'forum.resolve-flag' => new ModerationCommands\ResolveFlagCommand($this->flag, PortInputs::channel($this->channel), $this->actor),
                'forum.mark-read' => new MarkTopicReadCommand(PortInputs::channel($this->channel), $this->actor, postNumber: 1),
                'forum.set-subscription' => new SubscriptionCommands\SetSubscriptionCommand($subscriber, ForumSubscriptionTarget::Topic, $channel->value, ForumSubscriptionLevel::Watching),
                'forum.delete-subscription' => new SubscriptionCommands\DeleteSubscriptionCommand($subscriber, ForumSubscriptionTarget::Topic, $channel->value),
            };
            app(Operations::class)->run($op, $this->space, $this->ref, $command);

            return;
        }
        match ($op) {
            'channel.create' => app(Channels::class)->create(new ChannelCommands\CreateChannel($this->space->value === 'forum' ? 'forum_topic' : 'messaging', $this->ref, $this->space, name: 'New channel')),
            'channel.open-direct' => app(Channels::class)->openDirect(new ChannelCommands\OpenDirectChannel($this->ref, $target, $this->space)),
            'channel.update' => app(Channels::class)->update(new ChannelCommands\UpdateChannel($channel, $this->ref, $this->channel->revision, $this->space, name: 'Changed')),
            'channel.archive' => app(Channels::class)->archive(new ChannelCommands\ArchiveChannel($channel, $this->ref, $this->channel->revision, $this->space)),
            'channel.unarchive' => app(Channels::class)->unarchive(new ChannelCommands\UnarchiveChannel($channel, $this->ref, $this->channel->revision, $this->space)),
            'channel.delete' => app(Channels::class)->delete(new ChannelCommands\DeleteChannel($channel, $this->ref, $this->channel->revision, $this->space)),
            'member.add' => app(Members::class)->add(new MemberCommands\AddMember($channel, $target, actor: $this->ref, space: $this->space)),
            'member.remove' => app(Members::class)->remove(new MemberCommands\RemoveMember($channel, $target, $this->ref, $this->space)),
            'member.change-role' => app(Members::class)->changeRole(new MemberCommands\ChangeMemberRole($channel, $target, MemberRole::Guest, expectedRevision: 1, actor: $this->ref, space: $this->space)),
            'member.mute' => app(Members::class)->mute(new MemberCommands\MuteMember($channel, $target, now()->addHour()->toDateTimeImmutable(), $this->ref, $this->space)),
            'member.unmute' => app(Members::class)->unmute(new MemberCommands\UnmuteMember($channel, $target, $this->ref, $this->space)),
            'message.send' => app(Messages::class)->send(new MessageCommands\SendMessage($channel, $this->ref, MessageDocument::fromPlainText('New body'), space: $this->space, clientMessageId: 'matrix-send')),
            'message.edit' => app(Messages::class)->edit(new MessageCommands\EditMessage($message, $this->ref, MessageDocument::fromPlainText('Changed'), $this->message->revision, $this->space)),
            'message.delete' => app(Messages::class)->delete(new MessageCommands\DeleteMessage($message, $this->ref, DeleteScope::Everyone, $this->message->revision, $this->space)),
            'pin.add' => app(Pins::class)->pin(new PinMessage($message, $this->ref, $this->space)),
            'pin.remove' => app(Pins::class)->unpin(new UnpinMessage($message, $this->ref, $this->space)),
            'reaction.add' => app(Reactions::class)->add(new AddReaction($message, $this->ref, '👍', $this->space)),
            'reaction.remove' => app(Reactions::class)->remove(new RemoveReaction($message, $this->ref, '👍', $this->space)),
            'read.mark' => app(ReadState::class)->markRead(new MarkRead($channel, $this->ref, $message, $this->space)),
            'node.act' => app(Documents::class)->act(new ActOnNode($message, 'matrix-poll', 'vote', 'a', $this->ref, 'matrix-vote', $this->space)),
            'attachments.upload' => app(AttachmentService::class)->uploadToChannel(ChannelId::from((string) $this->channel->getKey()), UploadedFile::fake()->image('matrix.png'), $this->space->value, $this->actor),
            'webhooks.assign-egress-profile' => $this->egress(),
        };
    }

    private function egress(): void
    {
        Gate::define('chatom.webhooks.manage-egress', fn (?object $user, $endpoint, $profile): bool => $this->role === 'owner');
        $audience = app(EndpointAudience::class);
        $audience->assignEgressProfile($this->endpoint, null, $this->ref);
    }

    private function prepareAgent(): void
    {
        ChatomConfig::set('chatom.actors.providers', [MatrixAgentProvider::class, MatrixActorProvider::class]);
        FixturePlugins::add(app(), __NAMESPACE__, [['agent', [new AgentDefinition('matrixbot', MatrixAgentHandler::class, MentionTrigger::class, 1, handlerKey: 'matrix')]]]);
        $definition = app(SpaceDefinitions::class)->get($this->space);
        $ref = ActorRef::of('matrixbot', self::ACTOR);
        $view = app(MessageViewMapper::class)->map($this->message, $definition);
        $bound = app(AgentInvocationFactory::class)->bind(new AgentTrigger($this->space, ChannelId::from($this->channel->getKey()), $view, $ref), 'matrix');
        $this->agentInvocation = new AgentInvocation(
            tenant: null,
            space: $bound->space,
            channel: $bound->channel,
            message: new AgentMessageSnapshot($view->id, $view->sender, $view->content, $view->position, $view->revision),
            agent: $bound->agent,
            handlerKey: 'matrix',
            handlerVersion: 1,
            invocationKey: $bound->invocationKey(),
        );

        if (! in_array($this->role, ['outsider', 'other_space'], true)) {
            $this->seat($definition->model('member'), self::ACTOR, in_array($this->role, ['guest', 'moderator', 'owner'], true) ? MemberRole::from($this->role) : MemberRole::Member, 'matrixbot');

            if ($this->role === 'muted') {
                app(Members::class)->mute(new MemberCommands\MuteMember(ChannelId::from($this->channel->getKey()), $ref, now()->addHour()->toDateTimeImmutable(), ActorRef::of('user', self::OWNER), $this->space));
            }

            if ($this->role === 'removed') {
                app(Members::class)->remove(new MemberCommands\RemoveMember(ChannelId::from($this->channel->getKey()), $ref, ActorRef::of('user', self::OWNER), $this->space));
            }
        }

        if ($this->role === 'other_space') {
            $other = app(SpaceDefinitions::class)->get(SpaceId::from('forum'));
            $this->seat($other->model('member'), self::ACTOR, MemberRole::Owner, 'matrixbot');
        }
        $this->agentHandler = new MatrixAgentHandler;
        app()->instance(MatrixAgentHandler::class, $this->agentHandler);
    }

    private function prepareScope(): void
    {
        $this->scopeJob = unserialize(serialize(new ReauthorizeScopedWork([
            'space' => $this->space->value, 'actor_id' => (string) $this->ref,
            'definition_digest' => app(ScopeResolver::class)->digest(),
            'channel_id' => $this->channel->getKey(), 'object_id' => $this->message->getKey(),
        ])));
    }
}
