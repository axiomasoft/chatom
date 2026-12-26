<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Authorization\Policies\ChannelPolicy;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Forum\Configuration\ForumOptions;
use Chatom\Forum\Internal\Plugin\ForumPurgeMember;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\ReadState\Internal\Models\ForumTopicUserState;
use Chatom\Forum\Search\Internal\Models\ForumSearchDocument;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\DeleteMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Exceptions\MessageNotFoundException;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\Internal\Actors\TestActor;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Internal\Plugin\WebhookPurgeGuard;
use Chatom\Webhooks\Internal\Services\WebhookEgress;
use Chatom\Webhooks\Internal\Settings\EgressProfile;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('persists ForumOptions moderation content limits through fromArray()', function (): void {
    $options = ForumOptions::fromArray([
        'moderation' => [
            'default_trust_level' => 1,
            'content_limits' => [
                'below_trust_level' => 2,
                'max_links' => 3,
                'max_mentions' => 5,
            ],
        ],
    ]);

    expect($options->contentLimits)->toBe([
        'below_trust_level' => 2,
        'max_links' => 3,
        'max_mentions' => 5,
    ]);
});

it('blocks message purge in WebhookPurgeGuard for nested SharedIntegrationPayload message ids', function (): void {
    $endpoint = WebhookEndpoint::query()->create([
        'space' => 'default',
        'url' => 'https://hooks.example.test/events',
        'events' => ['message.created'],
        'secret_version' => 1,
        'signing_secret' => 'whsec_test_secret_value_1234567890',
    ]);

    $messageId = (string) Str::uuid7();
    $otherMessageId = (string) Str::uuid7();

    WebhookDelivery::query()->create([
        'endpoint_id' => $endpoint->getKey(),
        'event_id' => (string) Str::uuid7(),
        'event' => 'message.created',
        'payload' => [
            'schema' => 1,
            'envelope' => [
                'id' => (string) Str::uuid7(),
                'type' => 'forum.post.voted',
                'data' => [
                    'message_id' => $messageId,
                    'channel_id' => (string) Str::uuid7(),
                ],
            ],
        ],
        'status' => 'pending',
        'attempts' => 0,
        'next_retry_at' => now(),
    ]);

    $guard = app(WebhookPurgeGuard::class);

    expect($guard->blocksPurge(SpaceId::from('default'), MessageId::from($messageId)))->toBeTrue()
        ->and($guard->blocksPurge(SpaceId::from('default'), MessageId::from($otherMessageId)))->toBeFalse();
});

it('allows @ in webhook URL path or query while denying userinfo in the authority segment', function (): void {
    $dns = new class implements DnsResolver
    {
        public function resolve(string $host): array
        {
            return ['93.184.216.34'];
        }
    };

    $egress = new WebhookEgress($dns);
    $profile = EgressProfile::public();

    $allowedPath = $egress->inspect('https://hooks.example.test/users/@bot/events?actor=a@b', $profile);
    $deniedAuthority = $egress->inspect('https://user@hooks.example.test/events', $profile);

    expect($allowedPath->allowed)->toBeTrue()
        ->and($deniedAuthority->allowed)->toBeFalse()
        ->and($deniedAuthority->reason)->toBe('userinfo_denied');
});

it('cleans up forum search documents, read pointers, and accepted answer in ForumPurgeMember', function (): void {
    $forumSpace = app(ForumSettings::class)->space;
    $resolvedSpace = app(SpaceDefinitions::class)->get(SpaceId::from($forumSpace));
    $channelClass = $resolvedSpace->model('channel');
    $messageClass = $resolvedSpace->model('message');
    $channel = $channelClass::query()->create([
        'type' => 'forum_topic',
        'created_by_type' => 'user',
        'created_by_id' => '1',
    ]);
    $channelId = (string) $channel->getKey();
    $message = $messageClass::query()->create([
        'channel_id' => $channelId,
        'sender_type' => 'user',
        'sender_id' => '1',
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => 'searchable body',
        'content' => MessageDocument::fromPlainText('searchable body')->toArray(),
        'revision' => 1,
    ]);
    $messageId = (string) $message->getKey();

    $topic = ForumTopic::query()->create([
        'channel_id' => $channelId,
        'slug' => 'purge-cleanup-topic',
        'accepted_message_id' => $messageId,
        'hot_score' => 0,
        'hot_rank_key' => 0,
        'top_rank_key' => 0,
        'needs_rerank' => false,
    ]);

    ForumSearchDocument::query()->create([
        'message_id' => $messageId,
        'channel_id' => $channelId,
        'author_type' => 'user',
        'author_id' => '1',
        'body_text' => 'searchable body',
        'created_at' => now(),
    ]);

    ForumTopicUserState::query()->create([
        'member_type' => 'user',
        'member_id' => '2',
        'channel_id' => $channelId,
        'last_seen_post_number' => 1,
        'last_seen_message_id' => $messageId,
        'last_read_at' => now(),
    ]);

    $now = new DateTimeImmutable;
    $snapshot = new MessageSnapshot(
        id: MessageId::from($messageId),
        channel: ChannelId::from($channelId),
        sender: ActorRef::of('user', '1'),
        type: MessageType::Regular,
        status: MessageStatus::Sent,
        content: MessageDocument::fromPlainText('searchable body'),
        body: 'searchable body',
        silent: false,
        parent: null,
        threadRoot: null,
        replyTo: null,
        position: 1,
        revision: 1,
        createdAt: $now,
        updatedAt: $now,
        editedAt: null,
    );

    app(ForumPurgeMember::class)->purge(SpaceId::from($forumSpace), $snapshot);

    expect(ForumSearchDocument::query()->where('message_id', $messageId)->exists())->toBeFalse()
        ->and(DB::table((new ForumTopicUserState)->getTable())->where('channel_id', $channelId)->value('last_seen_message_id'))->toBeNull()
        ->and($topic->fresh()?->accepted_message_id)->toBeNull()
        ->and((bool) $topic->fresh()?->needs_rerank)->toBeTrue();
});

function hardeningBindHeaderActors(): void
{
    $provider = new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function fromRequest(Request $request): ?Actor
        {
            $id = $request->header('X-Chatom-Actor');

            return is_string($id) && $id !== '' ? $this->resolveById($id) : null;
        }

        public function resolveById(string|int $id): ?Actor
        {
            return new TestActor((string) $id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$provider::class]);
    app()->instance($provider::class, $provider);
}

it('rejects non-regular message types over HTTP while preserving regular HTTP sends and PHP API system sends', function (): void {
    hardeningBindHeaderActors();
    $actorId = (string) Str::uuid7();

    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user',
        'created_by_id' => $actorId,
    ]);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user',
        'actor_id' => $actorId,
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    foreach (['system', 'error', 'ephemeral', 'deleted'] as $spoofedType) {
        $this->postJson(
            route('chatom.messages.store', ['channel' => $channel->getKey()]),
            ['body' => 'spoofed', 'type' => $spoofedType],
            ['X-Chatom-Actor' => $actorId],
        )->assertStatus(422);
    }

    $this->postJson(
        route('chatom.messages.store', ['channel' => $channel->getKey()]),
        ['body' => 'regular explicit', 'type' => 'regular'],
        ['X-Chatom-Actor' => $actorId],
    )->assertCreated();

    $this->postJson(
        route('chatom.messages.store', ['channel' => $channel->getKey()]),
        ['body' => 'regular omitted'],
        ['X-Chatom-Actor' => $actorId],
    )->assertCreated();

    $system = app(Messages::class)->send(new SendMessage(
        channel: ChannelId::from((string) $channel->getKey()),
        sender: ActorRef::of('user', $actorId),
        content: MessageDocument::fromPlainText('server system notice'),
        type: MessageType::System,
    ))->message;

    expect($system->type)->toBe(MessageType::System);
});

it('rejects reserved chatom and agentools extra_data keys over HTTP while preserving server-owned chatom keys on edit', function (): void {
    hardeningBindHeaderActors();
    $actorId = (string) Str::uuid7();

    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user',
        'created_by_id' => $actorId,
    ]);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user',
        'actor_id' => $actorId,
        'channel_role' => MemberRole::Owner,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    foreach (['chatom', 'chatom.agent.depth', 'CHATOM.agent.depth', 'agentools', 'agentools.response'] as $reservedKey) {
        $this->postJson(
            route('chatom.messages.store', ['channel' => $channel->getKey()]),
            ['body' => 'hello', 'extra_data' => [$reservedKey => 99]],
            ['X-Chatom-Actor' => $actorId],
        )->assertStatus(422);

        $this->postJson(
            route('chatom.channels.store'),
            ['type' => 'messaging', 'name' => 'bad', 'extra_data' => [$reservedKey => 99]],
            ['X-Chatom-Actor' => $actorId],
        )->assertStatus(422);

        $this->patchJson(
            route('chatom.channels.update', ['channel' => $channel->getKey()]),
            ['name' => 'renamed', 'revision' => 1, 'extra_data' => [$reservedKey => 99]],
            ['X-Chatom-Actor' => $actorId],
        )->assertStatus(422);
    }

    // Internal PHP API may still write server-owned chatom.agent.depth.
    $sent = app(Messages::class)->send(new SendMessage(
        channel: ChannelId::from((string) $channel->getKey()),
        sender: ActorRef::of('user', $actorId),
        content: MessageDocument::fromPlainText('agent reply'),
        extraData: ['chatom.agent.depth' => 2, 'note' => 'v1'],
    ))->message;

    expect($sent->extraData)->toBe(['chatom.agent.depth' => 2, 'note' => 'v1']);

    // HTTP edit cannot supply a reserved key...
    $this->patchJson(
        route('chatom.messages.update', ['message' => $sent->id->value]),
        ['body' => 'edited', 'revision' => $sent->revision, 'extra_data' => ['chatom.agent.depth' => 0]],
        ['X-Chatom-Actor' => $actorId],
    )->assertStatus(422);

    // ...and replacing extra_data on edit preserves existing server-owned chatom.* keys.
    $edited = $this->patchJson(
        route('chatom.messages.update', ['message' => $sent->id->value]),
        ['body' => 'edited cleanly', 'revision' => $sent->revision, 'extra_data' => ['note' => 'v2']],
        ['X-Chatom-Actor' => $actorId],
    )->assertOk();

    expect($edited->json('data.extra_data'))->toBe([
        'note' => 'v2',
        'chatom.agent.depth' => 2,
    ]);
});

it('enforces ChannelPolicy::view() under Messages::delete(), blocks author delete of hidden messages, and keeps archived-channel delete working', function (): void {
    hardeningBindHeaderActors();
    $authorId = (string) Str::uuid7();
    $modId = (string) Str::uuid7();

    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user',
        'created_by_id' => $modId,
    ]);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user',
        'actor_id' => $authorId,
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user',
        'actor_id' => $modId,
        'channel_role' => MemberRole::Moderator,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    $messages = app(Messages::class);
    $authorRef = ActorRef::of('user', $authorId);
    $modRef = ActorRef::of('user', $modId);

    // 1. Hidden message cannot be deleted by its author (who only holds DeleteOwnMessage); body stays intact.
    $hiddenMsg = $messages->send(new SendMessage(
        channel: ChannelId::from((string) $channel->getKey()),
        sender: $authorRef,
        content: MessageDocument::fromPlainText('moderated evidence'),
    ))->message;

    Message::query()
        ->whereKey($hiddenMsg->id->value)
        ->update(['status' => MessageStatus::Hidden->value]);

    expect(fn () => $messages->delete(new DeleteMessage(
        message: $hiddenMsg->id,
        actor: $authorRef,
        scope: DeleteScope::Everyone,
        expectedRevision: $hiddenMsg->revision,
    )))->toThrow(MessageNotFoundException::class);

    $afterAuthorAttempt = Message::withTrashed()->findOrFail($hiddenMsg->id->value);
    expect($afterAuthorAttempt->trashed())->toBeFalse()
        ->and($afterAuthorAttempt->body)->toBe('moderated evidence');

    // A moderator with DeleteAnyMessage may still delete the hidden message.
    $messages->delete(new DeleteMessage(
        message: $hiddenMsg->id,
        actor: $modRef,
        scope: DeleteScope::Everyone,
        expectedRevision: $hiddenMsg->revision,
    ));
    expect(Message::withTrashed()->findOrFail($hiddenMsg->id->value)->trashed())->toBeTrue();

    // 2. Archived-channel deletion remains allowed under ChannelAccessIntent::Read.
    $archivedMsg = $messages->send(new SendMessage(
        channel: ChannelId::from((string) $channel->getKey()),
        sender: $authorRef,
        content: MessageDocument::fromPlainText('before archive'),
    ))->message;

    $channel->forceFill(['archived_at' => now()])->save();

    $messages->delete(new DeleteMessage(
        message: $archivedMsg->id,
        actor: $authorRef,
        scope: DeleteScope::Everyone,
        expectedRevision: $archivedMsg->revision,
    ));
    expect(Message::withTrashed()->findOrFail($archivedMsg->id->value)->trashed())->toBeTrue();

    // 3. Custom ChannelPolicy::view() returning false blocks Messages::delete() under lock.
    $channel->forceFill(['archived_at' => null])->save();
    $policyMsg = $messages->send(new SendMessage(
        channel: ChannelId::from((string) $channel->getKey()),
        sender: $authorRef,
        content: MessageDocument::fromPlainText('policy protected'),
    ))->message;

    $denyViewPolicy = new readonly class(app(Authorizer::class), app(ActorDirectory::class)) extends ChannelPolicy
    {
        public function view(Actor $user, Channel $channel): bool
        {
            return false;
        }
    };
    app()->bind(ChannelPolicy::class, static fn () => $denyViewPolicy);

    expect(fn () => $messages->delete(new DeleteMessage(
        message: $policyMsg->id,
        actor: $authorRef,
        scope: DeleteScope::Everyone,
        expectedRevision: $policyMsg->revision,
    )))->toThrow(ActionNotAllowedException::class);

    expect(Message::withTrashed()->findOrFail($policyMsg->id->value)->trashed())->toBeFalse()
        ->and(Message::withTrashed()->findOrFail($policyMsg->id->value)->body)->toBe('policy protected');
});

it('rejects unregistered channel types and guards direct channel creation on the forum space', function (): void {
    hardeningBindHeaderActors();
    $actorId = (string) Str::uuid7();

    // 1. Unregistered channel type over HTTP returns 422.
    $this->postJson(
        route('chatom.channels.store'),
        ['type' => 'unregistered_phantom_type', 'name' => 'Nope'],
        ['X-Chatom-Actor' => $actorId],
    )->assertStatus(422);

    // 2. Direct POST /channels?space=forum with a non-forum channel type (messaging) is rejected with 422.
    $this->postJson(
        route('chatom.channels.store', ['space' => 'forum']),
        ['type' => 'messaging', 'name' => 'Sneaky chat channel in forum'],
        ['X-Chatom-Actor' => $actorId],
    )->assertStatus(422);

    // 3. Direct POST /channels?space=forum with forum_topic is rejected with 403 when CreateTopic is revoked.
    ChatomConfig::set('chatom-forum.creator_role', 'guest');

    $this->postJson(
        route('chatom.channels.store', ['space' => 'forum']),
        ['type' => 'forum_topic', 'name' => 'Bypassed topic'],
        ['X-Chatom-Actor' => $actorId],
    )->assertStatus(403);

    // 4. When CreateTopic is allowed, forum topic creation continues to work seamlessly.
    ChatomConfig::set('chatom-forum.creator_role', 'member');

    $this->postJson(
        route('chatom.forum.topics.store', ['space' => 'forum']),
        ['title' => 'Allowed topic', 'body' => 'First post'],
        ['X-Chatom-Actor' => $actorId],
    )->assertCreated();
});
