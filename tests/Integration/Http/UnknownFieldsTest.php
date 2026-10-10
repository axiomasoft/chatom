<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Internal\Data\CreateChannelInput;
use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Http\Requests\ChatomFormRequest;
use Chatom\Messages\Models\Message;
use Chatom\Testkit\Internal\Actors\TestActor;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

uses(RefreshDatabase::class);

const UNKNOWN_FIELDS_OWNER = '3c9f2a10-6b7e-4d21-9e11-000000000001';

final readonly class UnknownFieldsProvider implements ActorProvider
{
    use ProvidesTestActorType;

    public function resolveById(string|int $id): Actor
    {
        return new TestActor((string) $id);
    }

    public function fromRequest(Request $request): ?Actor
    {
        $id = $request->header('X-Chatom-Actor');

        return is_string($id) && $id !== '' ? new TestActor($id) : null;
    }
}

beforeEach(function (): void {
    ChatomConfig::set('chatom.actors.providers', [UnknownFieldsProvider::class]);
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

function unknownFieldsChannel(): string
{
    return (string) app(ChannelService::class)->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', UNKNOWN_FIELDS_OWNER),
        name: 'unknown-fields',
    ))->getKey();
}

it('rejects a misspelled send field instead of creating a non-reply', function (): void {
    $channel = unknownFieldsChannel();
    $headers = ['X-Chatom-Actor' => UNKNOWN_FIELDS_OWNER];
    $parent = $this->postJson(route('chatom.messages.store', ['channel' => $channel]), ['body' => 'first'], $headers)->assertCreated();

    $response = $this->postJson(
        route('chatom.messages.store', ['channel' => $channel]),
        ['body' => 'answer', 'reply_to' => $parent->json('data.id')],
        $headers,
    )->assertStatus(422);

    expect($response->json('code'))->toBe('validation_failed')
        ->and($response->json('errors'))->toBe([['pointer' => '#/reply_to', 'detail' => ChatomFormRequest::UNKNOWN_FIELD]])
        ->and(Message::query()->where('channel_id', $channel)->count())->toBe(1);
});

it('rejects unknown fields on every body-carrying core write the same way', function (string $route, string $method, array $body): void {
    $channel = unknownFieldsChannel();
    $headers = ['X-Chatom-Actor' => UNKNOWN_FIELDS_OWNER];
    $message = $this->postJson(route('chatom.messages.store', ['channel' => $channel]), ['body' => 'target'], $headers)->assertCreated()->json('data.id');
    $parameters = ['channel' => $channel, 'message' => $message, 'member' => UNKNOWN_FIELDS_OWNER];

    $response = $this->json($method, route($route, $parameters), [...$body, 'bogus' => true], $headers)->assertStatus(422);

    expect($response->json('code'))->toBe('validation_failed')
        ->and($response->json('errors'))->toContain(['pointer' => '#/bogus', 'detail' => ChatomFormRequest::UNKNOWN_FIELD]);
})->with([
    'channels.store' => ['chatom.channels.store', 'POST', ['type' => 'messaging']],
    'channels.update' => ['chatom.channels.update', 'PATCH', ['revision' => 1]],
    'channels.archive' => ['chatom.channels.archive', 'POST', ['revision' => 1]],
    'channels.members.store' => ['chatom.channels.members.store', 'POST', ['user_id' => 'someone']],
    'messages.update' => ['chatom.messages.update', 'PATCH', ['body' => 'x', 'revision' => 1]],
    'messages.destroy' => ['chatom.messages.destroy', 'DELETE', ['revision' => 1]],
    'reactions.store' => ['chatom.reactions.store', 'POST', ['emoji' => '👍']],
    'reads.store' => ['chatom.reads.store', 'POST', []],
    'pins.store' => ['chatom.pins.store', 'POST', []],
    'pins.destroy' => ['chatom.pins.destroy', 'DELETE', []],
    'channels.members.destroy' => ['chatom.channels.members.destroy', 'DELETE', []],
    'typing.start' => ['chatom.typing.start', 'POST', []],
    'typing.stop' => ['chatom.typing.stop', 'POST', []],
    'presence.heartbeat' => ['chatom.presence.heartbeat', 'POST', []],
]);

it('keeps accepting the space selector and query parameters', function (): void {
    $channel = unknownFieldsChannel();

    $this->postJson(
        route('chatom.messages.store', ['channel' => $channel, 'trace' => 'query-is-not-body']),
        ['body' => 'with space', 'space' => 'default'],
        ['X-Chatom-Actor' => UNKNOWN_FIELDS_OWNER],
    )->assertCreated();
});
