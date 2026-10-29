<?php

declare(strict_types=1);

use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Channels\Models\Channel;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Realtime\Internal\Services\PresenceService;
use Chatom\Realtime\Internal\Services\TypingService;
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
    $membership = ChannelMember::query()->where('channel_id', $world->channel)->where('actor_id', fakeId('bob'))->firstOrFail();
    app(ChannelService::class)->updateRole($channel, $world->actor('bob'), MemberRole::Moderator, (int) $membership->revision, $world->actor('alice'));
    $world->request('chatom.channels.members.destroy', ['channel' => $world->channel, 'member' => fakeId('bob')])->assertSuccessful();
    $world->request('chatom.channels.archive', ['channel' => $world->channel], ['revision' => $world->channelRevision()])->assertSuccessful();
    $world->request('chatom.forum.messages.hide', ['id' => $world->posts[1]], ['revision' => $world->messageRevision($world->posts[1])])->assertSuccessful();
    $world->request('chatom.forum.messages.restore', ['id' => $world->posts[1]], ['revision' => $world->messageRevision($world->posts[1])])->assertSuccessful();
    foreach (WebhookDelivery::query()->orderBy('id')->get() as $delivery) {
        (new DeliverWebhook((string) $delivery->getKey()))->handle(app(WebhookDispatcher::class));
    }
    $webhooks = [];
    foreach (Http::recorded() as [$request, $response]) {
        $payload = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
        $webhooks[$payload['type']] ??= $payload;
    }
    app(TypingService::class)->start($channel, $world->actor('alice'));
    app(TypingService::class)->stop($channel, $world->actor('alice'));
    app(PresenceService::class)->heartbeat($world->actor('alice'));
    $forum = array_column($world->forumEventEnvelopes(), null, 'type');
    expect(app(EventFamilyRegistry::class)->all())->toHaveCount(32);
    foreach (app(EventFamilyRegistry::class)->all() as $family) {
        $key = $family->wireKey;

        $payload = $world->broadcast->events[$family->type()][0] ?? $webhooks[$family->type()] ?? $forum[$family->type()] ?? null;
        expect($payload)->toBeArray($key.' must be captured from a domain action');
        GoldenFiles::assert('events/'.$key.'.json', $payload);
    }
});
