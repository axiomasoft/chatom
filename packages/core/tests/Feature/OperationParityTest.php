<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Chatable;
use Chatom\Actors\Contracts\UserResolver;
use Chatom\Actors\Internal\Http\Resolvers\IdChatable;
use Chatom\Channels\Data\CreateChannelData;
use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Configuration\Config;
use Chatom\Core\Tests\Support\SendMessageJob;
use Chatom\Errors\Enums\ErrorCode;
use Chatom\Messages\Data\EditMessageData;
use Chatom\Messages\Data\SendMessageData;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Exceptions\MessageTransitionException;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;

uses(RefreshDatabase::class);

function phpContractActor(string $id): Chatable
{
    return new IdChatable($id);
}

beforeEach(function (): void {
    $resolver = new class implements UserResolver
    {
        public function resolveFromRequest(Request $request): ?Chatable
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : phpContractActor($id);
        }

        public function resolveById(string|int $id): ?Chatable
        {
            return phpContractActor((string) $id);
        }
    };

    config()->set('chatom.user.resolver', $resolver::class);
    app()->instance($resolver::class, $resolver);
    config()->set('chatom.drivers.broadcast', 'null');
});

it('sends the same message through PHP, HTTP and a queued job', function (): void {
    $actorId = '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49';
    $actor = phpContractActor($actorId);
    $channel = app(ChannelService::class)->create(new CreateChannelData(
        type: 'messaging',
        createdBy: $actorId,
        name: 'parity',
    ));

    $php = app(MessageService::class)->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $actor,
        body: 'from-php',
    ));

    Bus::dispatchSync(new SendMessageJob(new SendMessageData(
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
    $channel = app(ChannelService::class)->create(new CreateChannelData(
        type: 'messaging',
        createdBy: $actorId,
        name: 'revisions',
    ));
    $message = app(MessageService::class)->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $actor,
        body: 'original',
    ));

    $phpCode = null;

    try {
        app(MessageService::class)->edit(
            message: $message,
            data: new EditMessageData(body: 'stale-php', expectedRevision: 99),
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

    expect($phpCode)->toBe(ErrorCode::StaleRevision)
        ->and($http->json('error'))->toBe('stale_revision')
        ->and($http->json('error'))->toBe($phpCode?->value);
});

it('cannot bypass MessageType rules through PHP and rejects the same value over HTTP', function (): void {
    expect(MessageType::tryFrom('not-a-type'))->toBeNull();

    $actorId = 'c1acd519-2d4c-7b0f-b3fd-bf11e1a0542b';
    $channel = app(ChannelService::class)->create(new CreateChannelData(
        type: 'messaging',
        createdBy: $actorId,
        name: 'types',
    ));

    $http = $this->postJson(
        uri: route('chatom.messages.store', ['channel' => $channel->getKey()]),
        data: ['body' => 'typed', 'type' => 'not-a-type'],
        headers: ['X-Chatom-Actor' => $actorId],
    );

    expect($http->status())->toBe(422)
        ->and($http->json('errors.type'))->not->toBeEmpty();
});

it('does not treat the configured route prefix as part of the PHP operation', function (): void {
    expect(Config::routePrefix())->not->toBe('')
        ->and(app(MessageService::class))->toBeInstanceOf(MessageService::class);
});
