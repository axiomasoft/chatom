<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Exceptions\ExtensionNotInteractiveException;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Documents\Internal\Pipeline\NodeActions;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Chatom\Testkit\Internal\Services\CounterExtensionFixture;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * An action is only routed to a node the registry shows as known (§Ex-7): an opaque node — newer than its plugin,
 * unregistered or with a broken version — accepts none.
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
    $resolver = new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function fromRequest(Request $request): ?Actor
        {
            return null;
        }

        public function resolveById(string|int $id): ?Actor
        {
            return nodeActionActor($id);
        }
    };
    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);
    CounterExtensionFixture::install();
});

afterEach(fn () => CounterExtensionFixture::uninstall());

function nodeActionActor(string|int $id = '136304e6-b54e-b7f0-ba31-897fcb5d783a'): Actor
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
            return 'Author';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function storeNodeActionCounter(): Message
{
    $sender = nodeActionActor();
    $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => (string) $sender->getChatomId()]);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(), 'actor_type' => 'user', 'actor_id' => $sender->getChatomId(),
        'channel_role' => MemberRole::Member, 'joined_at' => now(), 'notifications' => true,
    ]);
    $document = new MessageDocument(MessageDocument::SCHEMA_VERSION, [['type' => 'extension', 'attrs' => [
        'ext' => CounterExtensionFixture::SLUG, 'instanceId' => 'cnt-1', 'version' => 1, 'fallbackText' => '[counter]',
        'data' => ['label' => 'Votes', 'count' => 0],
    ]]]);

    return app(MessageService::class)->send(new SendMessageInput(channelId: (string) $channel->getKey(), sender: $sender, body: '', content: $document))->fresh();
}

function setStoredCounterVersion(Message $message, int $version): void
{
    $content = $message->getAttribute('content');
    $content['content'][0]['attrs']['version'] = $version;
    DB::table($message->getTable())->where($message->getKeyName(), $message->getKey())->update(['content' => json_encode($content)]);
}

it('routes an action to a node of the current version', function (): void {
    $message = storeNodeActionCounter();

    $resolved = app(NodeActions::class)->resolve((string) $message->getKey(), 'cnt-1', 'default');

    expect($resolved->definition->slug)->toBe(CounterExtensionFixture::SLUG)
        ->and($resolved->version)->toBe(1);
});

it('refuses an action on a node stored at a newer version than its plugin (a rolled back plugin)', function (): void {
    $message = storeNodeActionCounter();
    setStoredCounterVersion($message, 2);

    expect(fn () => app(NodeActions::class)->resolve((string) $message->getKey(), 'cnt-1', 'default'))
        ->toThrow(ExtensionNotInteractiveException::class, 'is opaque (future_version) and accepts no actions');
});

it('refuses an action on a node whose slug is no longer registered', function (): void {
    $message = storeNodeActionCounter();
    app()->forgetInstance(NodeRegistry::class);

    expect(fn () => app(NodeActions::class)->resolve((string) $message->getKey(), 'cnt-1', 'default'))
        ->toThrow(ExtensionNotInteractiveException::class, 'not registered for interaction');
});
