<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Chatable;
use Chatom\Actors\Contracts\UserResolver;
use Chatom\Channels\Data\CreateChannelData;
use Chatom\Channels\Internal\Services\ChannelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

uses(RefreshDatabase::class);

function concurrencyActor(string $id): Chatable
{
    return new class($id) implements Chatable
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

beforeEach(function (): void {
    $resolver = new class implements UserResolver
    {
        public function resolveFromRequest(Request $request): ?Chatable
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : concurrencyActor($id);
        }

        public function resolveById(string|int $id): ?Chatable
        {
            return concurrencyActor((string) $id);
        }
    };
    config()->set('chatom.user.resolver', $resolver::class);
    app()->instance($resolver::class, $resolver);
    config()->set('chatom.drivers.broadcast', 'null');
});

it('accepts If-Match as the same revision clock and returns 412 when it is stale', function (): void {
    $actor = '25f2b827-1f7f-fa7e-5a33-96421f54155f';
    $channel = app(ChannelService::class)->create(new CreateChannelData(
        type: 'messaging',
        createdBy: $actor,
        name: 'etag',
    ));
    $sent = $this->postJson(
        route('chatom.messages.store', ['channel' => $channel->getKey()]),
        ['body' => 'original'],
        ['X-Chatom-Actor' => $actor],
    )->assertCreated();

    $etag = $sent->headers->get('ETag');
    $id = $sent->json('data.id');

    $this->patchJson(
        route('chatom.messages.update', ['message' => $id]),
        ['body' => 'edited'],
        ['X-Chatom-Actor' => $actor, 'If-Match' => $etag],
    )->assertOk()->assertHeader('ETag');

    $this->patchJson(
        route('chatom.messages.update', ['message' => $id]),
        ['body' => 'stale', 'revision' => 1],
        ['X-Chatom-Actor' => $actor],
    )->assertStatus(412)->assertJsonPath('error', 'stale_revision');

    $this->patchJson(
        route('chatom.messages.update', ['message' => $id]),
        ['body' => 'stale-header'],
        ['X-Chatom-Actor' => $actor, 'If-Match' => '"1"'],
    )->assertStatus(412)->assertJsonPath('error', 'stale_revision');
});

it('rejects a missing revision and a mismatched If-Match/body pair', function (): void {
    $actor = 'a6048cbd-ca02-ecd4-9376-1171122c6735';
    $channel = app(ChannelService::class)->create(new CreateChannelData(
        type: 'messaging',
        createdBy: $actor,
        name: 'precondition',
    ));
    $id = $this->postJson(
        route('chatom.messages.store', ['channel' => $channel->getKey()]),
        ['body' => 'n'],
        ['X-Chatom-Actor' => $actor],
    )->json('data.id');

    $this->patchJson(
        route('chatom.messages.update', ['message' => $id]),
        ['body' => 'no-revision'],
        ['X-Chatom-Actor' => $actor],
    )->assertStatus(422)->assertJsonPath('error', 'validation_failed');

    $this->patchJson(
        route('chatom.messages.update', ['message' => $id]),
        ['body' => 'mismatch', 'revision' => 1],
        ['X-Chatom-Actor' => $actor, 'If-Match' => '"9"'],
    )->assertStatus(412)->assertJsonPath('error', 'stale_revision');
});

it('returns 409 fingerprint_mismatch when the same client key carries a different body', function (): void {
    $actor = 'c1acd519-2d4c-7b0f-b3fd-bf11e1a0542b';
    $channel = app(ChannelService::class)->create(new CreateChannelData(
        type: 'messaging',
        createdBy: $actor,
        name: 'receipt',
    ));

    $this->postJson(
        route('chatom.messages.store', ['channel' => $channel->getKey()]),
        ['body' => 'first', 'client_message_id' => 'same-key'],
        ['X-Chatom-Actor' => $actor],
    )->assertCreated();

    $this->postJson(
        route('chatom.messages.store', ['channel' => $channel->getKey()]),
        ['body' => 'other', 'client_message_id' => 'same-key'],
        ['X-Chatom-Actor' => $actor],
    )->assertStatus(409)->assertJsonPath('error', 'fingerprint_mismatch');
});
