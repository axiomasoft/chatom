<?php

declare(strict_types=1);

use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Channels\Models\Channel;
use Chatom\Events\EventEnvelope;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Tests\Golden\Support\GoldenFiles;
use Chatom\Tests\Golden\Support\GoldenWorld;
use Chatom\Webhooks\Internal\Jobs\DeliverWebhook;
use Chatom\Webhooks\Internal\Services\WebhookDispatcher;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

// Domain envelopes are dispatched after commit; no enclosing test transaction.
uses(DatabaseMigrations::class);

afterEach(function (): void {
    Carbon::setTestNow();
    Str::createUuidsNormally();
});

it('preserves all registered wire event contracts', function (): void {
    $world = new GoldenWorld($this, captureWebhooks: true);
    $world->request('chatom.channels.update', ['channel' => $world->channel], ['name' => 'updated', 'revision' => $world->channelRevision()])->assertSuccessful();
    $world->request('chatom.messages.update', ['message' => $world->messages[0]], ['body' => 'edited', 'revision' => $world->messageRevision($world->messages[0])])->assertSuccessful();
    $world->request('chatom.messages.destroy', ['message' => $world->messages[2]], ['revision' => $world->messageRevision($world->messages[2])])->assertSuccessful();
    $world->request('chatom.reactions.destroy', ['message' => $world->messages[0]], ['emoji' => '👍'], 'bob')->assertSuccessful();
    $world->request('chatom.pins.destroy', ['message' => $world->messages[1]])->assertSuccessful();
    $world->request('chatom.nodes.actions', ['message' => $world->poll, 'instance' => 'poll-1'], ['action_id' => 'vote', 'value' => 'A', 'idempotency_key' => 'golden-vote'])->assertSuccessful();
    $channel = Channel::query()->findOrFail($world->channel);
    $membership = ChannelMember::query()->where('channel_id', $world->channel)->where('user_id', fakeId('bob'))->firstOrFail();
    app(ChannelService::class)->updateRole($channel, $world->actor('bob'), MemberRole::Moderator, (int) $membership->revision, $world->actor('alice'));
    $world->request('chatom.channels.members.destroy', ['channel' => $world->channel, 'member' => fakeId('bob')])->assertSuccessful();
    $world->request('chatom.channels.archive', ['channel' => $world->channel], ['revision' => $world->channelRevision()])->assertSuccessful();
    foreach (WebhookDelivery::query()->orderBy('id')->get() as $delivery) {
        (new DeliverWebhook((string) $delivery->getKey()))->handle(app(WebhookDispatcher::class));
    }
    $webhooks = [];
    foreach (Http::recorded() as [$request, $response]) {
        $payload = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
        $webhooks[$payload['event']] ??= $payload;
    }
    $synthetic = [
        'viewer.read' => ['channel_id' => $world->channel, 'unread_count' => 2, 'last_read_position' => 2],
        'viewer.extension_state' => ['message_id' => $world->poll, 'instance_id' => 'poll-1', 'viewer_state' => ['voted' => ['A']]],
        'presence.changed' => ['channel_id' => $world->channel, 'user_id' => fakeId('alice'), 'online' => true],
        'typing.started' => ['channel_id' => $world->channel, 'user_id' => fakeId('alice')],
        'typing.stopped' => ['channel_id' => $world->channel, 'user_id' => fakeId('alice')],
    ];
    $manifest = GoldenFiles::manifest();
    expect(array_keys($synthetic))->toEqualCanonicalizing($manifest['events']['synthetic']);
    expect(app(EventFamilyRegistry::class)->all())->toHaveCount(21);
    foreach (app(EventFamilyRegistry::class)->all() as $family) {
        $key = $family->wireKey;

        if (isset($manifest['events']['exempt'][$key])) {
            expect($key)->toBe('message.sending');

            continue;
        }
        $payload = isset($synthetic[$key])
            ? EventEnvelope::wrap($key, fakeId('event-'.$key), $synthetic[$key], 'default', fakeId('alice'), shared: false)
            : ($world->broadcast->events[$key][0] ?? $webhooks[$key] ?? null);
        expect($payload)->toBeArray($key.' must be captured from a domain action');
        GoldenFiles::assert('events/'.$key.'.json', $payload);
    }
});
