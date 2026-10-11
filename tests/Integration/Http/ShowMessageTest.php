<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Internal\Data\CreateChannelInput;
use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Models\Message;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const SHOW_MEMBER = '9b4f4e55-9f75-4e5d-a7f6-1d8d1b0a9a01';
const SHOW_OUTSIDER = '3c0d5a8e-1c0e-4a88-8a4d-7e2d4a6a9b02';

beforeEach(function (): void {
    $resolver = new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function fromRequest(Request $request): ?Actor
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : $this->resolveById($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return new class((string) $id) implements Actor
            {
                public function __construct(private readonly string $id) {}

                public function getChatomId(): string|int
                {
                    return $this->id;
                }

                public function getChatomName(): string
                {
                    return $this->id;
                }

                public function getChatomAvatar(): ?string
                {
                    return null;
                }
            };
        }
    };
    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

/** @return array{0: string, 1: string} channel id and message id */
function showFixture(object $test): array
{
    $channel = app(ChannelService::class)->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', SHOW_MEMBER),
        name: 'show-message',
    ));
    $id = (string) $channel->getKey();
    $message = $test->postJson(route('chatom.messages.store', ['channel' => $id]), ['body' => 'hello'], ['X-Chatom-Actor' => SHOW_MEMBER])
        ->assertCreated()->json('data.id');

    return [$id, (string) $message];
}

function showMessage(object $test, string $message, ?string $actor = SHOW_MEMBER): TestResponse
{
    return $test->getJson(route('chatom.messages.show', ['message' => $message]), $actor === null ? [] : ['X-Chatom-Actor' => $actor]);
}

it('shows a message to a member with the same resource and viewer_state as history', function (): void {
    [$channel, $message] = showFixture($this);

    $shown = showMessage($this, $message)->assertOk();
    $history = $this->getJson(route('chatom.messages.index', ['channel' => $channel]), ['X-Chatom-Actor' => SHOW_MEMBER])->assertOk();

    expect($shown->json('data'))->toBe($history->json('data.0'))
        ->and($shown->json('data.viewer_state.capabilities'))->toBe(['can_edit' => true, 'can_delete' => true])
        ->and($shown->json('data.content.type'))->toBe('doc')
        ->and($shown->headers->get('ETag'))->not->toBeNull();
});

it('answers a non-member with the problem+json of a missing message', function (): void {
    [, $message] = showFixture($this);

    $response = showMessage($this, $message, SHOW_OUTSIDER)->assertStatus(404);

    expect($response->headers->get('Content-Type'))->toContain('application/problem+json')
        ->and($response->json('code'))->toBe('message_not_found');
});

it('answers an unknown message with a 404 problem+json', function (): void {
    $response = showMessage($this, '00000000-0000-4000-8000-000000000000')->assertNotFound();

    expect($response->headers->get('Content-Type'))->toContain('application/problem+json');
});

it('follows the history policy for deleted and hidden messages', function (): void {
    [, $message] = showFixture($this);

    Message::query()->whereKey($message)->update(['status' => MessageStatus::Hidden->value]);
    showMessage($this, $message)->assertNotFound();

    Message::query()->whereKey($message)->update(['status' => MessageStatus::Sent->value]);
    $this->deleteJson(route('chatom.messages.destroy', ['message' => $message]), ['scope' => 'everyone'], ['X-Chatom-Actor' => SHOW_MEMBER, 'If-Match' => '"1"'])->assertNoContent();
    showMessage($this, $message)->assertNotFound();
});
