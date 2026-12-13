<?php

declare(strict_types=1);

namespace Chatom\Tests\Golden\Support;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Channels\Contracts\ChannelSnapshotReader;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Internal\Services\ForumOperations;
use Chatom\Forum\Moderation\Internal\Data\FlagPostCommand;
use Chatom\Forum\Moderation\Internal\Data\HidePostCommand;
use Chatom\Forum\Moderation\Internal\Data\ResolveFlagCommand;
use Chatom\Forum\Moderation\Internal\Data\RestorePostCommand;
use Chatom\Forum\Moderation\Internal\Models\ForumFlag;
use Chatom\Forum\ReadState\Internal\Data\MarkTopicReadCommand;
use Chatom\Forum\Subscriptions\Internal\Data\DeleteSubscriptionCommand;
use Chatom\Forum\Subscriptions\Internal\Data\SetSubscriptionCommand;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionLevel;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionTarget;
use Chatom\Forum\Taxonomy\Internal\Models\ForumCategory;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Chatom\Forum\Tests\Support\TestActor;
use Chatom\Forum\Topics\Internal\Data\AcceptAnswerCommand;
use Chatom\Forum\Topics\Internal\Data\CreateTopicCommand;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Votes\Internal\Data\CastVoteCommand;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\DriverTesting;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Chatom\Tests\TestCase;
use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

final class GoldenWorld implements ActorProvider
{
    use ProvidesTestActorType;

    public string $channel;

    public array $messages = [];

    public string $poll;

    public string $topic;

    public string $topicChannel;

    public array $posts = [];

    public GoldenBroadcastDriver $broadcast;

    public function __construct(private readonly TestCase $test, bool $captureWebhooks = false)
    {
        config(['app.url' => 'http://localhost']);
        app('url')->forceRootUrl('http://localhost');
        Carbon::setTestNow('2026-01-01 12:00:00');
        $counter = 0;
        Str::createUuidsUsing(function () use (&$counter): string {
            return sprintf('00000000-0000-7000-8000-%012x', ++$counter);
        });
        ChatomConfig::override(['chatom.actors.providers' => [self::class], 'chatom.drivers.broadcast' => 'golden']);
        app()->instance(self::class, $this);
        $this->broadcast = new GoldenBroadcastDriver;
        DriverTesting::register(app(), 'broadcast', 'golden', fn () => $this->broadcast);
        Storage::fake(config('chatom.attachments.disk', 'local'));

        if ($captureWebhooks) {
            Bus::fake();
            Http::fake(['https://golden.test/events' => Http::response('', 200)]);
            app()->instance(DnsResolver::class, new class implements DnsResolver
            {
                public function resolve(string $host): array
                {
                    return ['93.184.216.34'];
                }
            });
            WebhookEndpoint::query()->create(['space' => 'default',
                'url' => 'https://golden.test/events',
                'events' => array_map(fn ($family) => $family->wireKey, array_filter(app(EventFamilyRegistry::class)->all(), fn ($family) => $family->shared())),
                'signing_secret' => 'whsec_FYGBOGrc4ydA/9KnAIKCtRpgZSewfzrOCg31iS4bkQ8=', 'is_active' => true, 'delivery_scope' => 'storage', 'revision' => 1, 'secret_version' => 1,
            ]);
        }
        $this->channel = $this->request('chatom.channels.store', [], ['type' => 'messaging', 'name' => 'general', 'member_ids' => [fakeId('bob')]])->assertCreated()->json('data.id');
        $this->request('chatom.channels.store', [], ['type' => 'messaging', 'name' => 'private'], 'carol')->assertCreated();
        foreach (['Hello world', 'Second message', 'Third message'] as $body) {
            $this->messages[] = $this->request('chatom.messages.store', ['channel' => $this->channel], ['body' => $body])->assertCreated()->json('data.id');
            Carbon::setTestNow(now()->addSeconds(10));
        }
        $this->request('chatom.reactions.store', ['message' => $this->messages[0]], ['emoji' => '👍'], 'bob')->assertSuccessful();
        $this->request('chatom.pins.store', ['message' => $this->messages[1]])->assertSuccessful();
        $this->request('chatom.reads.store', ['channel' => $this->channel], ['up_to' => $this->messages[1]])->assertSuccessful();
        $message = app(MessageService::class)->send(new SendMessageInput(
            channelId: $this->channel, sender: $this->actor('alice'), body: '',
            content: MessageDocument::fromArray(['type' => 'doc', 'content' => [[
                'type' => 'extension', 'attrs' => ['ext' => 'chatom.poll', 'instanceId' => 'poll-1', 'version' => 1, 'fallbackText' => '[poll] Pick a fruit', 'data' => ['question' => 'Pick a fruit', 'options' => [['id' => 'A', 'label' => 'Apple'], ['id' => 'B', 'label' => 'Banana']], 'allowMultiselect' => false]],
            ]]]),
        ));
        $this->poll = (string) $message->getKey();
        // Taxonomy has no public creation action; these are persisted seed records.
        ForumCategory::query()->create(['slug' => 'general', 'title' => 'General', 'position' => 1]);
        ForumTag::query()->create(['slug' => 'help', 'title' => 'Help', 'type' => 'facet', 'is_restricted' => false]);
        $topic = $this->request('chatom.forum.topics.store', [], ['title' => 'Golden topic', 'body' => 'First post'])->assertCreated()->json('data');
        $this->topic = $topic['slug'];
        $this->topicChannel = $topic['channel_id'];
        $this->posts[] = $topic['first_message_id'];
        foreach (['Reply one', 'Reply two'] as $body) {
            Carbon::setTestNow(now()->addSeconds(10));
            $this->posts[] = $this->request('chatom.messages.store', ['channel' => $this->topicChannel], ['body' => $body, 'space' => 'forum'])->assertCreated()->json('data.id');
        }
    }

    /** Real Forum operations supply every companion family, including moderator-only facts which are never broadcast. */
    public function forumEventEnvelopes(): array
    {
        $owner = new TestActor('11111111-1111-4111-8111-111111111111');
        $member = new TestActor('22222222-2222-4222-8222-222222222222');
        $topic = app(ForumOperations::class)->runFor(ForumTopic::class, ForumPlugin::CREATE_TOPIC, $owner,
            new CreateTopicCommand('Complete event catalog', $owner, 'private body never belongs to a fact', clientKey: 'golden-catalog'));
        ForumMember::query()->where('channel_id', $topic->channel_id)->update(['channel_role' => 'owner']);
        ForumMember::query()->create(['channel_id' => $topic->channel_id, 'actor_type' => 'user', 'actor_id' => $member->getChatomId(),
            'channel_role' => 'member', 'joined_at' => now(), 'notifications' => true]);
        foreach (['answer.accepted', 'vote.changed', 'flag.created', 'flag.resolved', 'subscription.changed', 'subscription.deleted', 'read.advanced', 'post.hidden', 'post.restored'] as $family) {
            $channel = app(ChannelSnapshotReader::class)->find(SpaceId::from('forum'), ChannelId::from((string) $topic->channel_id));
            $message = app(MessageSnapshotReader::class)->find(SpaceId::from('forum'), MessageId::from((string) $topic->first_message_id));
            [$operation, $actor, $command] = match ($family) {
                'answer.accepted' => [ForumPlugin::ACCEPT_ANSWER, $owner, new AcceptAnswerCommand($topic, $channel, $message->id->value, $owner)],
                'vote.changed' => [ForumPlugin::CAST_VOTE, $member, new CastVoteCommand($message, $channel, $member, 1)],
                'post.hidden' => [ForumPlugin::HIDE_POST, $owner, new HidePostCommand($message, $channel, $owner, $message->revision, 'spam', 'private note')],
                'post.restored' => [ForumPlugin::RESTORE_POST, $owner, new RestorePostCommand($message, $channel, $owner, $message->revision)],
                'flag.created' => [ForumPlugin::FLAG_POST, $member, new FlagPostCommand($message, $channel, $member, 'private reason')],
                'flag.resolved' => [ForumPlugin::RESOLVE_FLAG, $owner, new ResolveFlagCommand(ForumFlag::query()->where('message_id', $message->id->value)->firstOrFail(), $channel, $owner)],
                'subscription.changed' => [ForumPlugin::SET_SUBSCRIPTION, $member, new SetSubscriptionCommand($member, ForumSubscriptionTarget::Topic, $channel->id->value, ForumSubscriptionLevel::Watching)],
                'subscription.deleted' => [ForumPlugin::DELETE_SUBSCRIPTION, $member, new DeleteSubscriptionCommand($member, ForumSubscriptionTarget::Topic, $channel->id->value)],
                'read.advanced' => [ForumPlugin::MARK_READ, $member, new MarkTopicReadCommand($channel, $member, postNumber: 1)],
            };
            app(ForumOperations::class)->run($operation, $actor, $command);
        }
        $space = app(SpaceDefinitions::class)->get(SpaceId::from('forum'));

        return app(SpaceTransactions::class)->connection($space->spaceId())->table($space->table('outbox'))
            ->where('event', 'like', 'chatom.forum.%')->orderBy('id')->get()->map(
                static fn ($row): array => json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR)['envelope'],
            )->all();
    }

    public function actor(string $label): Actor
    {
        return $this->resolveById(fakeId($label));
    }

    public function resolveById(string|int $id): Actor
    {
        return new class($id) implements Actor
        {
            public function __construct(private readonly string|int $id) {}

            public function getChatomId(): string|int
            {
                return $this->id;
            }

            public function getChatomName(): string
            {
                return 'Golden actor';
            }

            public function getChatomAvatar(): ?string
            {
                return null;
            }
        };
    }

    public function fromRequest(Request $request): ?Actor
    {
        $id = $request->header('X-Chatom-Actor');

        return $id === null ? null : $this->resolveById($id);
    }

    public function request(string $name, array $parameters = [], array $body = [], ?string $actor = 'alice'): TestResponse
    {
        $method = app('router')->getRoutes()->getByName($name)->methods()[0];

        $response = $this->test->json($method, route($name, $parameters), $body, $actor === null ? [] : ['X-Chatom-Actor' => fakeId($actor)]);

        if (app('db')->connection()->transactionLevel() === 0) {
            foreach (app(SpaceDefinitions::class)->all() as $space) {
                app(DeliveryRelay::class)->processSpace($space->spaceId(), 100, allOrigins: true);
            }
        }

        return $response;
    }

    public function messageRevision(string $id): int
    {
        return (int) app(MessageRepository::class)->find($id, in_array($id, $this->posts, true) ? 'forum' : null)->revision;
    }

    public function channelRevision(): int
    {
        return (int) Channel::query()->findOrFail($this->channel)->revision;
    }
}
