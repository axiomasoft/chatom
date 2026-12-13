<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Actors\Internal\Http\Middleware\ResolveChatomUser;
use Chatom\Agents\Contracts\Agent;
use Chatom\Agents\Contracts\AgentTrigger;
use Chatom\Agents\Internal\Jobs\RunAgentHandler;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Models\Channel;
use Chatom\Chatom;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Core\Tests\Fixtures\CoreTestActor;
use Chatom\Core\Tests\Fixtures\SecIsolationAgentPlugin;
use Chatom\Core\Tests\Fixtures\SecIsolationAgentState;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\Http\Requests\ExtensionActionRequest;
use Chatom\Documents\Internal\Services\DocumentValidator;
use Chatom\Http\Internal\Contract\EntityTag;
use Chatom\Http\Internal\Contract\HistoryCursor;
use Chatom\Http\Internal\Requests\BoundedJsonPayload;
use Chatom\Http\Requests\ChatomFormRequest;
use Chatom\Members\Data\RemoveMember;
use Chatom\Members\Exceptions\NotAMemberException;
use Chatom\Messages\Data\DeleteMessage;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Contracts\RecoveryReader;
use Chatom\Messages\Internal\Data\RecoveryRequest;
use Chatom\Messages\Internal\Persistence\MessageHides;
use Chatom\Messages\Internal\Services\RecoveryService;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Pipeline\OperationSnapshot;
use Chatom\Plugins\Plugins;
use Chatom\Search\Internal\Http\Controllers\SearchController;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Support\Internal\CanonicalJson;
use Chatom\Telemetry\Signals;
use Illuminate\Container\Container;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

require_once __DIR__.'/../Fixtures/CoreHighScaleSupport.php';
require_once __DIR__.'/../Fixtures/SecIsolationAgentFixture.php';

uses(RefreshDatabase::class);

function secActor(int $n, string $type = 'user'): ActorRef
{
    return ActorRef::of($type, sprintf('bb%06d-0000-4000-8000-%012d', $n, $n));
}

final readonly class SecIsolationActorProvider implements ActorProvider
{
    public function type(): string
    {
        return 'user';
    }

    public function kind(): ActorKind
    {
        return ActorKind::Human;
    }

    public function resolveById(string|int $id): Actor
    {
        return new CoreTestActor((string) $id);
    }

    public function resolveMany(array $ids): array
    {
        $resolved = [];

        foreach ($ids as $id) {
            $resolved[$id] = $this->resolveById($id);
        }

        return $resolved;
    }

    public function fromRequest(Request $request): ?Actor
    {
        $id = $request->header('X-Chatom-Actor');

        return is_string($id) && $id !== '' ? new CoreTestActor($id) : null;
    }

    public function recognizes(Actor $actor): bool
    {
        return $actor instanceof CoreTestActor;
    }
}

final class SecIsolationAgent implements Agent
{
    public function __construct(private readonly string $id) {}

    public function getChatomId(): string|int
    {
        return $this->id;
    }

    public function getChatomName(): string
    {
        return 'Sec Agent';
    }

    public function getChatomAvatar(): ?string
    {
        return null;
    }

    public function handlerKey(): string
    {
        return 'sec-agent-handler';
    }
}

final readonly class SecIsolationAgentProvider implements ActorProvider
{
    public function type(): string
    {
        return 'sec-agent';
    }

    public function kind(): ActorKind
    {
        return ActorKind::Agent;
    }

    public function resolveMany(array $ids): array
    {
        $resolved = [];

        foreach ($ids as $id) {
            $resolved[$id] = new SecIsolationAgent($id);
        }

        return $resolved;
    }

    public function recognizes(Actor $actor): bool
    {
        return $actor instanceof SecIsolationAgent;
    }

    public function fromRequest(Request $request): ?Actor
    {
        return null;
    }
}

beforeEach(function (): void {
    SecIsolationAgentState::$runs = 0;
    ChatomConfig::resetFixtures(app());
    Plugins::add(app(), SecIsolationAgentPlugin::class);
    ChatomConfig::override([
        'chatom.actors.providers' => [SecIsolationActorProvider::class, SecIsolationAgentProvider::class],
        'chatom.drivers.broadcast' => 'null',
    ]);
});

it('rejects unknown fields on application/json POST requests even when route query params exist', function (): void {
    $owner = secActor(1);
    $channel = app(Chatom::class)->channels()->create(new CreateChannel(type: 'messaging', createdBy: $owner, name: 'json-unknown'));

    $response = $this->postJson(
        route('chatom.messages.store', ['channel' => $channel->id->value, 'include' => 'author']),
        ['body' => 'hello', 'unexpected_json_key' => 'boom'],
        ['X-Chatom-Actor' => $owner->id],
    )->assertStatus(422);

    expect($response->json('errors'))
        ->toContain(['pointer' => '#/unexpected_json_key', 'detail' => ChatomFormRequest::UNKNOWN_FIELD]);
});

it('enforces bounded payload sizes on extra_data, settings, member_ids, search query, and node action values', function (): void {
    $owner = secActor(2);
    $channel = app(Chatom::class)->channels()->create(new CreateChannel(type: 'messaging', createdBy: $owner, name: 'bounds'));
    $headers = ['X-Chatom-Actor' => $owner->id];

    $hugeBlob = str_repeat('a', 70 * 1024);

    // Oversized message extra_data (> 64 KiB)
    $this->postJson(
        route('chatom.messages.store', ['channel' => $channel->id->value]),
        ['body' => 'ok', 'extra_data' => ['blob' => $hugeBlob]],
        $headers,
    )->assertStatus(422);

    // Oversized channel settings (> 64 KiB)
    $this->postJson(
        route('chatom.channels.store'),
        ['type' => 'messaging', 'name' => 'too-big', 'settings' => ['blob' => $hugeBlob]],
        $headers,
    )->assertStatus(422);

    // Too many initial member_ids (> 1000)
    $tooMany = array_map(static fn (int $i): string => secActor(1000 + $i)->id, range(1, 1001));
    $this->postJson(
        route('chatom.channels.store'),
        ['type' => 'messaging', 'name' => 'crowd', 'member_ids' => $tooMany],
        $headers,
    )->assertStatus(422);

    // Oversized search query (> 512 chars)
    $searchRequest = Request::create('/search', 'GET', ['q' => str_repeat('x', 513)]);
    $searchRequest->attributes->set(ResolveChatomUser::ATTRIBUTE, new CoreTestActor($owner->id));
    expect(fn () => app(SearchController::class)->index($searchRequest, $channel->id->value))
        ->toThrow(HttpResponseException::class);

    // Deeply nested node action value (> depth 16)
    $deep = 'leaf';
    for ($i = 0; $i < 20; $i++) {
        $deep = ['nested' => $deep];
    }
    $validator = Validator::make(['value' => $deep], ['value' => ['nullable', 'array', BoundedJsonPayload::rule()]]);
    expect($validator->fails())->toBeTrue();

    // Direct request rule existence check on ExtensionActionRequest
    $actionRules = (new ExtensionActionRequest)->rules();
    expect($actionRules['value'])->toBeArray()->not->toBeEmpty();
});

it('fails closed on rejected documents and resets DocumentValidator traversal state via finally', function (): void {
    ChatomConfig::override(['chatom.messages.max_nodes' => 4]);
    $validator = app(DocumentValidator::class);

    // 3 nodes visited (doc block counts nodes inside content: paragraph + text + malicious link = 3) before rejecting
    $badDoc = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            [
                'type' => 'paragraph',
                'content' => [
                    ['type' => 'text', 'text' => 'hi'],
                    [
                        'type' => 'link',
                        'attrs' => ['href' => 'javascript:alert(1)'],
                        'content' => [['type' => 'text', 'text' => 'x']],
                    ],
                ],
            ],
        ],
    ]);

    expect(fn () => $validator->validate($badDoc))->toThrow(MessageRejectedException::class);

    // A subsequent 3-node document passes only because finally reset nodeCount back to 0 (< 4 limit)
    $cleanDoc = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            [
                'type' => 'paragraph',
                'content' => [
                    ['type' => 'text', 'text' => 'one'],
                    ['type' => 'text', 'text' => 'two'],
                ],
            ],
        ],
    ]);
    $validator->validate($cleanDoc);
    expect(true)->toBeTrue();
});

it('CanonicalJson sorts string keys consistently with SORT_STRING and enforces nesting depth limit', function (): void {
    $sorted = CanonicalJson::of(['2' => 'b', 'b' => 'c', '10' => 'a']);
    expect(array_keys($sorted))->toBe([10, 2, 'b']);

    $deep = ['x' => 1];
    for ($i = 0; $i < 65; $i++) {
        $deep = ['k' => $deep];
    }

    expect(fn () => CanonicalJson::of($deep))->toThrow(InvalidArgumentException::class);
});

it('isolates HistoryCursor by tenant scope across identical channel keys', function (): void {
    $wrappedDefault = HistoryCursor::wrap(
        'default:messages:default:chan-1:reader-1',
        (new Cursor(['id' => 10]))->encode(),
    );

    expect(fn () => HistoryCursor::unwrap($wrappedDefault, 'tenant-b:messages:tenant-b:chan-1:reader-1'))
        ->toThrow(HttpResponseException::class);

    $unwrapped = HistoryCursor::unwrap($wrappedDefault, 'default:messages:default:chan-1:reader-1');
    expect($unwrapped)->toBeString();
});

it('rejects non-digit and future-dated RecoveryService checkpoints', function (): void {
    $now = Carbon::create(2026, 5, 1, 12, 0, 0);
    Carbon::setTestNow($now);

    try {
        $reader = new class implements RecoveryReader
        {
            public function read(string $spaceId, string $channelId, ActorRef $actorId, int $messageLimit, ?Actor $viewer = null): array
            {
                return [
                    'history_continuation' => null,
                    'viewer_read_position' => 0,
                    'channel' => ['id' => $channelId],
                    'members' => [],
                    'removed_members' => [],
                    'messages' => [],
                    'reactions' => [],
                    'pins' => [],
                    'nodes' => [],
                    'high_position' => 0,
                ];
            }
        };

        $service = new RecoveryService($reader, app(Container::class), app(Signals::class));
        $connection = app(SpaceRegistry::class)->get('default')->connectionName();
        $snapshot = new OperationSnapshot(
            operationId: 'op-1',
            spaceId: 'default',
            connection: $connection,
            actor: new CoreTestActor('u-1'),
            channelId: 'chan-1',
            capabilities: [],
        );

        $resNonDigit = $service->snapshot(
            $snapshot,
            new RecoveryRequest('chan-1', 50, 'chatom-recovery.v1.default.chan-1.123abc'),
            false,
        );
        expect($resNonDigit['checkpoint_verdict'])->toBe('version_mismatch');

        $futureTs = (string) ($now->getTimestamp() + 60);
        $resFuture = $service->snapshot(
            $snapshot,
            new RecoveryRequest('chan-1', 50, 'chatom-recovery.v1.default.chan-1.'.$futureTs),
            false,
        );
        expect($resFuture['checkpoint_verdict'])->toBe('expired');
    } finally {
        Carbon::setTestNow();
    }
});

it('denies MemberAuthorizer::can when the channel is soft-deleted', function (): void {
    $owner = secActor(3);
    $channel = app(Chatom::class)->channels()->create(new CreateChannel(type: 'messaging', createdBy: $owner, name: 'soft-del'));

    $authorizer = app(Authorizer::class);
    expect($authorizer->can($owner, ChannelAction::SendMessage, $channel->id))->toBeTrue();

    Channel::query()->whereKey($channel->id->value)->firstOrFail()->delete();

    expect($authorizer->can($owner, ChannelAction::SendMessage, $channel->id))->toBeFalse();
});

it('RunAgentHandler aborts on revoked membership and skips deleted or hidden trigger messages', function (): void {
    $chatom = app(Chatom::class);
    $owner = secActor(4);
    $agentRef = secActor(9001, 'sec-agent');
    $channel = $chatom->channels()->create(new CreateChannel(
        type: 'messaging',
        createdBy: $owner,
        name: 'agent-toctou',
        members: [$agentRef],
    ));

    $sent = $chatom->messages()->send(new SendMessage(
        channel: $channel->id,
        sender: $owner,
        content: MessageDocument::fromPlainText('hey @bot'),
    ));

    $trigger = new AgentTrigger(
        space: SpaceId::from('default'),
        channel: $channel->id,
        message: $sent->message,
        agent: $agentRef,
    );

    // 1. Delete message after queueing -> handler must return early without executing handler
    $chatom->messages()->delete(new DeleteMessage(
        message: $sent->message->id,
        actor: $owner,
        scope: DeleteScope::Everyone,
        expectedRevision: $sent->message->revision,
    ));

    app()->call([new RunAgentHandler($trigger), 'handle']);
    expect(SecIsolationAgentState::$runs)->toBe(0);

    // 2. Send a visible message, hide it for the agent -> handler skips without running
    $sent2 = $chatom->messages()->send(new SendMessage(
        channel: $channel->id,
        sender: $owner,
        content: MessageDocument::fromPlainText('hidden target'),
    ));
    $msgModel2 = Message::query()->whereKey($sent2->message->id->value)->firstOrFail();
    app(MessageHides::class)->hide(SpaceId::from('default'), $msgModel2, $agentRef, (int) $msgModel2->revision);

    $trigger2 = new AgentTrigger(
        space: SpaceId::from('default'),
        channel: $channel->id,
        message: $sent2->message,
        agent: $agentRef,
    );

    app()->call([new RunAgentHandler($trigger2), 'handle']);
    expect(SecIsolationAgentState::$runs)->toBe(0);

    // 3. Remove agent membership -> handler throws NotAMemberException
    $chatom->members()->remove(new RemoveMember(
        channel: $channel->id,
        member: $agentRef,
        actor: $owner,
    ));

    expect(fn () => app()->call([new RunAgentHandler($trigger2), 'handle']))
        ->toThrow(NotAMemberException::class);
});

it('ValidateReferences blocks replying to a message the sender has hidden for themselves', function (): void {
    $chatom = app(Chatom::class);
    $owner = secActor(5);
    $channel = $chatom->channels()->create(new CreateChannel(type: 'messaging', createdBy: $owner, name: 'hidden-reply'));

    $target = $chatom->messages()->send(new SendMessage(
        channel: $channel->id,
        sender: $owner,
        content: MessageDocument::fromPlainText('hide me'),
    ));

    $model = Message::query()->whereKey($target->message->id->value)->firstOrFail();
    app(MessageHides::class)->hide(SpaceId::from('default'), $model, $owner, (int) $model->revision);

    expect(fn () => $chatom->messages()->send(new SendMessage(
        channel: $channel->id,
        sender: $owner,
        content: MessageDocument::fromPlainText('reply to hidden'),
        replyTo: $target->message->id,
    )))->toThrow(MessageRejectedException::class);
});

it('rejects comma-separated ETags and overflowing integers in EntityTag::revisionFromIfMatch', function (): void {
    expect(fn () => EntityTag::revisionFromIfMatch('"1", "2"'))->toThrow(HttpResponseException::class)
        ->and(fn () => EntityTag::revisionFromIfMatch('"99999999999999999999999999999"'))->toThrow(HttpResponseException::class)
        ->and(fn () => EntityTag::revisionFromIfMatch('"0"'))->toThrow(HttpResponseException::class)
        ->and(fn () => EntityTag::revisionFromIfMatch("W/\"1\"\n"))->toThrow(HttpResponseException::class)
        ->and(EntityTag::revisionFromIfMatch('"42"'))->toBe(42);
});
