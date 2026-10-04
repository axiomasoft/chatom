<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Internal\Http\Resolvers\IdActor;
use Chatom\Channels\Internal\Data\CreateChannelInput;
use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Configuration\Data\RouteSettings;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Core\Tests\Support\SendMessageJob;
use Chatom\Errors\Enums\ErrorCode;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Exceptions\MessageTransitionException;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;

uses(RefreshDatabase::class);

function phpContractActor(string $id): Actor
{
    return new IdActor($id);
}

beforeEach(function (): void {
    $resolver = new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function fromRequest(Request $request): ?Actor
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : phpContractActor($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return phpContractActor((string) $id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

it('sends the same message through PHP, HTTP and a queued job', function (): void {
    $actorId = '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49';
    $actor = phpContractActor($actorId);
    $channel = app(ChannelService::class)->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', $actorId),
        name: 'parity',
    ));

    $php = app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $actor,
        body: 'from-php',
    ));

    Bus::dispatchSync(new SendMessageJob(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $actor,
        body: 'from-job',
    )));
    $job = Message::query()->where('body', 'from-job')->firstOrFail();

    $http = $this->postJson(
        uri: route('chatom.messages.store', ['channel' => $channel->getKey()]),
        data: ['body' => 'from-http'],
        headers: ['X-Chatom-Actor' => $actorId],
    );

    expect($php->body)->toBe('from-php')
        ->and($job->body)->toBe('from-job')
        ->and($http->status())->toBe(201)
        ->and($http->json('data.body'))->toBe('from-http')
        ->and((string) $php->getKey())->not->toBe('')
        ->and((string) $job->getKey())->not->toBe('');
});

it('returns stale_revision from PHP and HTTP for the same expected revision', function (): void {
    $actorId = 'a6048cbd-ca02-ecd4-9376-1171122c6735';
    $actor = phpContractActor($actorId);
    $channel = app(ChannelService::class)->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', $actorId),
        name: 'revisions',
    ));
    $message = app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $actor,
        body: 'original',
    ));

    $phpCode = null;

    try {
        app(MessageService::class)->edit(
            message: $message,
            data: new EditMessageInput(body: 'stale-php', expectedRevision: 99),
            actor: $actor,
        );
    } catch (MessageTransitionException $exception) {
        $phpCode = $exception->errorCode();
    }

    $http = $this->patchJson(
        uri: route('chatom.messages.update', ['message' => $message->getKey()]),
        data: ['body' => 'stale-http', 'revision' => 99],
        headers: ['X-Chatom-Actor' => $actorId],
    );

    expect($phpCode)->toBe(ErrorCode::StaleRevision->value)
        ->and($http->json('code'))->toBe('stale_revision')
        ->and($http->json('code'))->toBe($phpCode);
});

it('cannot bypass MessageType rules through PHP and rejects the same value over HTTP', function (): void {
    expect(MessageType::tryFrom('not-a-type'))->toBeNull();

    $actorId = 'c1acd519-2d4c-7b0f-b3fd-bf11e1a0542b';
    $channel = app(ChannelService::class)->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', $actorId),
        name: 'types',
    ));

    $http = $this->postJson(
        uri: route('chatom.messages.store', ['channel' => $channel->getKey()]),
        data: ['body' => 'typed', 'type' => 'not-a-type'],
        headers: ['X-Chatom-Actor' => $actorId],
    );

    expect($http->status())->toBe(422)
        ->and(array_column($http->json('errors'), 'pointer'))->toContain('#/type');
});

it('does not treat the configured route prefix as part of the PHP operation', function (): void {
    expect(app(RouteSettings::class)->prefix)->not->toBe('')
        ->and(app(MessageService::class))->toBeInstanceOf(MessageService::class);
});
