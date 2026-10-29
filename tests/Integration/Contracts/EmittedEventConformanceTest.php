<?php

declare(strict_types=1);

use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Channels\Models\Channel;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Http\Internal\Contract\EventContractFiles;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Realtime\Internal\Services\PresenceService;
use Chatom\Realtime\Internal\Services\TypingService;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Testkit\ContractSchema;
use Chatom\Tests\Golden\Support\GoldenWorld;
use Chatom\Webhooks\Internal\Jobs\DeliverWebhook;
use Chatom\Webhooks\Internal\Services\WebhookDispatcher;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(DatabaseMigrations::class);

afterEach(function (): void {
    Carbon::setTestNow();
    Str::createUuidsNormally();
});

/** @param list<string> $types */
function assertEmittedFamilyCoverage(array $types): void
{
    $missing = array_diff(array_map(fn ($family) => $family->type(), app(EventFamilyRegistry::class)->all()), $types);

    if ($missing !== []) {
        throw new RuntimeException('Unemitted event families: '.implode(', ', $missing));
    }
    expect($missing)->toBeEmpty();
}

it('conforms every actually emitted realtime webhook and outbox fact to its owned schema', function (): void {
    $world = new GoldenWorld($this, captureWebhooks: true);
    $world->request('chatom.channels.update', ['channel' => $world->channel], ['name' => 'updated', 'revision' => $world->channelRevision()])->assertSuccessful();
    $world->request('chatom.messages.update', ['message' => $world->messages[0]], ['body' => 'edited', 'revision' => $world->messageRevision($world->messages[0])])->assertSuccessful();
    $world->request('chatom.messages.destroy', ['message' => $world->messages[2]], ['revision' => $world->messageRevision($world->messages[2])])->assertSuccessful();
    $world->request('chatom.reactions.destroy', ['message' => $world->messages[0]], ['emoji' => '👍'], 'bob')->assertSuccessful();
    $world->request('chatom.pins.destroy', ['message' => $world->messages[1]])->assertSuccessful();
    $world->request('chatom.nodes.actions', ['message' => $world->poll, 'instance' => 'poll-1'], ['action_id' => 'vote', 'value' => 'A', 'idempotency_key' => 'golden-vote'])->assertSuccessful();
    $channel = Channel::query()->findOrFail($world->channel);
    $membership = ChannelMember::query()->where('channel_id', $world->channel)->where('actor_id', fakeId('bob'))->firstOrFail();
    app(ChannelService::class)->updateRole($channel, $world->actor('bob'), MemberRole::Moderator, (int) $membership->revision, $world->actor('alice'));
    $world->request('chatom.channels.members.destroy', ['channel' => $world->channel, 'member' => fakeId('bob')])->assertSuccessful();
    $world->request('chatom.channels.archive', ['channel' => $world->channel], ['revision' => $world->channelRevision()])->assertSuccessful();
    $world->request('chatom.forum.messages.hide', ['id' => $world->posts[1]], ['revision' => $world->messageRevision($world->posts[1])])->assertSuccessful();
    $world->request('chatom.forum.messages.restore', ['id' => $world->posts[1]], ['revision' => $world->messageRevision($world->posts[1])])->assertSuccessful();
    foreach (WebhookDelivery::query()->orderBy('id')->get() as $delivery) {
        (new DeliverWebhook((string) $delivery->getKey()))->handle(app(WebhookDispatcher::class));
    }
    $captured = [];
    foreach (Http::recorded() as [$request, $response]) {
        $payload = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
        $captured[] = $payload;
    }
    app(TypingService::class)->start($channel, $world->actor('alice'));
    app(TypingService::class)->stop($channel, $world->actor('alice'));
    app(PresenceService::class)->heartbeat($world->actor('alice'));

    foreach ($captured as $webhook) {
        if (isset($world->broadcast->events[$webhook['type']])) {
            expect(array_column($world->broadcast->events[$webhook['type']], 'id'))->toContain($webhook['id']);
        }
    }

    foreach ($world->broadcast->events as $type => $payloads) {
        foreach ($payloads as $payload) {
            expect($payload['type'])->toBe($type);
            $captured[] = $payload;
        }
    }
    $families = [];
    foreach (app(EventFamilyRegistry::class)->all() as $family) {
        $families[$family->type()] = $family;
    }
    $roles = [
        'message.created' => 'sender', 'channel.created' => 'created_by',
        'member.added' => 'member', 'member.removed' => 'member', 'member.role_changed' => 'member',
        'message.read' => 'reader', 'viewer.read' => 'reader',
        'reaction.added' => 'reactor', 'reaction.removed' => 'reactor',
        'message.pinned' => 'pinned_by', 'extension.updated' => 'actor',
        'viewer.extension_state' => 'actor', 'typing.started' => 'actor',
        'typing.stopped' => 'actor', 'presence.changed' => 'actor',
    ];
    foreach ($captured as $payload) {
        $family = $families[$payload['type']];
        expect($payload['dataschema'])->toBe($family->dataschema());
        ContractSchema::assertFile(EventContractFiles::schema('envelope'), $payload);
        ContractSchema::assertNoUndeclared(EventContractFiles::schema('envelope'), $payload);
        ContractSchema::assertFile(EventContractFiles::schema($family), $payload['data']);
        ContractSchema::assertNoUndeclared(EventContractFiles::schema($family), $payload['data']);

        if (isset($roles[$family->wireKey])) {
            expect($payload['data'][$roles[$family->wireKey]])->toHaveKeys(['type', 'id']);
        }
    }
    $captured = [...$captured, ...$world->forumEventEnvelopes()];
    assertEmittedFamilyCoverage(array_column($captured, 'type'));

    foreach (app(SpaceDefinitions::class)->all() as $space) {
        $connection = app(SpaceTransactions::class)->connection($space->spaceId());
        foreach ($connection->table($space->table('outbox'))->get() as $record) {
            $family = app(EventFamilyRegistry::class)->requireWire($record->event);
            $data = json_decode($record->payload, true, flags: JSON_THROW_ON_ERROR);
            $data = $data['envelope']['data'] ?? $data;
            unset($data['__broadcast'], $data['event_id'], $data['__resource_revision'], $data['__channel_position'], $data['__actor'], $data['__time']);
            ContractSchema::assertFile(EventContractFiles::schema($family), $data);
            ContractSchema::assertNoUndeclared(EventContractFiles::schema($family), $data);
        }
    }
});

it('rejects undeclared producer fields at the root and nested ActorRef', function (): void {
    $path = EventContractFiles::schema('message.created');
    $data = ['id' => '1', 'channel_id' => '2', 'sender' => ['type' => 'user', 'id' => '3'], 'type' => 'regular'];
    ContractSchema::assertFile($path, $data + ['extra' => true]);
    expect(fn () => ContractSchema::assertNoUndeclared($path, $data + ['extra' => true]))->toThrow(RuntimeException::class, 'Undeclared');
    $data['sender']['extra'] = true;
    expect(fn () => ContractSchema::assertNoUndeclared($path, $data))->toThrow(RuntimeException::class, '$.sender.extra');
});

it('rejects omitted event scenarios with a complete list of missing families', function (): void {
    expect(fn () => assertEmittedFamilyCoverage(['chatom.message.created']))
        ->toThrow(RuntimeException::class, 'chatom.typing.stopped');
});

it('checks array items through local schema references', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'chatom-producer-schema-');

    try {
        file_put_contents($file, json_encode([
            '$schema' => 'https://json-schema.org/draft/2020-12/schema', '$id' => 'urn:chatom:test:array',
            'type' => 'object', 'properties' => ['actors' => ['type' => 'array', 'items' => ['$ref' => '#/$defs/actor']]],
            '$defs' => ['actor' => ['type' => 'object', 'properties' => ['type' => ['type' => 'string'], 'id' => ['type' => 'string']]]],
        ], JSON_THROW_ON_ERROR));
        ContractSchema::assertNoUndeclared($file, ['actors' => [['type' => 'user', 'id' => '1']]]);
        expect(fn () => ContractSchema::assertNoUndeclared($file, ['actors' => [['type' => 'user', 'id' => '1', 'extra' => true]]]))
            ->toThrow(RuntimeException::class, '$.actors[0].extra');
    } finally {
        unlink($file);
    }
});

it('keeps distinct action ids across poll votes without treating schema version as revision', function (): void {
    $world = new GoldenWorld($this, captureWebhooks: true);
    foreach (['A', 'B'] as $choice) {
        $world->request('chatom.nodes.actions', ['message' => $world->poll, 'instance' => 'poll-1'], ['action_id' => 'vote', 'value' => $choice, 'idempotency_key' => 'vote-'.$choice], 'bob')->assertSuccessful();
    }
    $events = $world->broadcast->events['chatom.extension.updated'];
    expect($events)->toHaveCount(2)
        ->and(array_unique(array_column($events, 'id')))->toHaveCount(2);
    $deliveries = WebhookDelivery::query()->where('event', 'extension.updated')->get();
    expect($deliveries->pluck('event_id')->all())->toEqualCanonicalizing(array_column($events, 'id'));
    foreach ($events as $event) {
        expect($event)->not->toHaveKey('chatomrevision')
            ->and($event['data']['version'])->toBe(1);
    }
    foreach ($deliveries as $delivery) {
        (new DeliverWebhook((string) $delivery->getKey()))->handle(app(WebhookDispatcher::class));
    }
    foreach (Http::recorded() as [$request]) {
        $event = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
        expect($event)->not->toHaveKey('chatomrevision');
    }
});

it('identifies every presence audience separately and preserves last seen on offline', function (): void {
    $world = new GoldenWorld($this);
    $world->request('chatom.channels.store', [], ['type' => 'messaging', 'name' => 'second audience'])->assertCreated();
    $actor = $world->actor('alice');
    $presence = app(PresenceService::class);
    $presence->heartbeat($actor);
    $lastSeen = $presence->lastSeen($actor)?->format(DATE_ATOM);
    Carbon::setTestNow(now()->addSecond());
    $presence->markOffline($actor);
    $events = $world->broadcast->events['chatom.presence.changed'];
    $pairs = array_map(fn (array $event): string => $event['source'].'#'.$event['id'], $events);
    expect($lastSeen)->not->toBeNull()
        ->and($events)->toHaveCount(6)
        ->and(array_unique($pairs))->toHaveCount(6);
    $online = array_values(array_filter($events, fn (array $event): bool => $event['data']['online']));
    $offline = array_values(array_filter($events, fn (array $event): bool => ! $event['data']['online']));
    expect(array_column($online, 'subject'))->toEqualCanonicalizing(array_column($offline, 'subject'));
    foreach ($events as $event) {
        expect($event['data']['last_seen_at'])->toBe($lastSeen);
        ContractSchema::assertFile(EventContractFiles::schema('envelope'), $event);
        ContractSchema::assertFile(EventContractFiles::schema('presence.changed'), $event['data']);
    }
});

it('keeps each typing occurrence distinct even within the same second', function (): void {
    $world = new GoldenWorld($this);
    $channel = Channel::query()->findOrFail($world->channel);
    $typing = app(TypingService::class);
    $actor = $world->actor('alice');

    $typing->start(channel: $channel, actor: $actor);
    $typing->stop(channel: $channel, actor: $actor);
    $typing->start(channel: $channel, actor: $actor);
    $typing->stop(channel: $channel, actor: $actor);

    $events = [
        ...$world->broadcast->events['chatom.typing.started'],
        ...$world->broadcast->events['chatom.typing.stopped'],
    ];
    $identities = array_map(static fn (array $event): string => $event['source'].'#'.$event['id'], $events);
    expect($events)->toHaveCount(4)
        ->and(array_unique(array_column($events, 'time')))->toHaveCount(1)
        ->and(array_unique($identities))->toHaveCount(4);
});
