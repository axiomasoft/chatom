<?php

declare(strict_types=1);

namespace Chatom\Tests\Golden\Support;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Forum\Taxonomy\Internal\Models\ForumCategory;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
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

        return $this->test->json($method, route($name, $parameters), $body, $actor === null ? [] : ['X-Chatom-Actor' => fakeId($actor)]);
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
