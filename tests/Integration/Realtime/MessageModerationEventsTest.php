<?php

declare(strict_types=1);

use Chatom\Broadcasting\Internal\Services\BroadcastDelivery;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Outbox\Contracts\OutboundEventSink;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Tests\Golden\Support\GoldenWorld;
use Chatom\Webhooks\Internal\Jobs\DeliverWebhook;
use Chatom\Webhooks\Internal\Services\WebhookDispatcher;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Hiding a message from the stream and restoring it are shared facts (C2, D22) that say which message and its status
 * and nothing of what it says; a stage that fans a sent message out asks MessageVisibility first (C5).
 */
uses(DatabaseMigrations::class);

afterEach(function (): void {
    Carbon::setTestNow();
    Str::createUuidsNormally();
});

it('publishes hide and restore to the channel without the content of the post, and stages them for outbound delivery', function (): void {
    $world = new GoldenWorld($this);
    $post = $world->posts[1];
    $secret = 'Reply one';

    $world->request('chatom.forum.messages.hide', ['id' => $post], ['revision' => $world->messageRevision($post)])->assertSuccessful();
    $world->request('chatom.forum.messages.restore', ['id' => $post], ['revision' => $world->messageRevision($post)])->assertSuccessful();
    app(DeliveryRelay::class)->processSpace(SpaceId::from('forum'), 100);

    $hidden = $world->broadcast->events['chatom.message.hidden'] ?? [];
    $restored = $world->broadcast->events['chatom.message.restored'] ?? [];

    expect($hidden)->toHaveCount(1)
        ->and($restored)->toHaveCount(1)
        ->and($hidden[0]['data'])->toEqual(['channel_id' => $world->topicChannel, 'id' => $post, 'status' => 'hidden'])
        ->and($restored[0]['data'])->toEqual(['channel_id' => $world->topicChannel, 'id' => $post, 'status' => 'sent'])
        ->and($hidden[0])->not->toHaveKey('chatomactor')
        ->and($hidden[0]['chatomorigin'])->toBe('system')
        ->and(json_encode([$hidden, $restored]))->not->toContain($secret);

    $space = app(SpaceDefinitions::class)->get(SpaceId::from('forum'));
    $staged = app(SpaceTransactions::class)->connection($space->spaceId())->table($space->table('outbox'))
        ->whereIn('event', ['message.hidden', 'message.restored'])->get();

    expect($staged)->toHaveCount(2)
        ->and(json_encode($staged->pluck('payload')))->not->toContain($secret);
});

it('delivers hide and restore to webhook endpoints of the space as ids and status only', function (): void {
    $world = new GoldenWorld($this, captureWebhooks: true);
    $channel = $world->channel;

    foreach ([OutboxEvent::MessageHidden, OutboxEvent::MessageRestored] as $event) {
        app(OutboundEventSink::class)->dispatch($event, [
            'id' => $world->messages[0], 'channel_id' => $channel, 'status' => $event === OutboxEvent::MessageHidden ? 'hidden' : 'sent',
            'event_id' => $event->value.':'.$world->messages[0].':9', '__resource_revision' => 9, '__channel_position' => 1,
            'body' => 'must not leave', 'viewer_state' => ['voted' => true],
        ], 'default');
    }

    foreach (WebhookDelivery::query()->orderBy('id')->get() as $delivery) {
        (new DeliverWebhook((string) $delivery->getKey()))->handle(app(WebhookDispatcher::class));
    }
    $bodies = [];

    foreach (Http::recorded() as [$request]) {
        $payload = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
        $bodies[$payload['type']][] = $payload;
    }

    expect($bodies['chatom.message.hidden'] ?? [])->toHaveCount(1)
        ->and($bodies['chatom.message.restored'] ?? [])->toHaveCount(1)
        ->and($bodies['chatom.message.hidden'][0]['data'])->toHaveKeys(['id', 'channel_id', 'status'])
        ->and($bodies['chatom.message.hidden'][0]['data'])->not->toHaveKey('viewer_state')
        ->and($bodies['chatom.message.hidden'][0]['chatomrevision'])->toBe(9)
        ->and($bodies['chatom.message.hidden'][0]['chatomposition'])->toBe(1);
});

it('announces nothing for a post that was already withheld before it was hidden', function (): void {
    $world = new GoldenWorld($this);
    $post = $world->posts[1];
    $row = ForumMessage::query()->findOrFail($post);
    $row->forceFill(['status' => MessageStatus::Pending])->save();

    $world->request('chatom.forum.messages.hide', ['id' => $post], ['revision' => $world->messageRevision($post)])->assertSuccessful();

    expect($world->broadcast->events['chatom.message.hidden'] ?? [])->toBe([]);
});

it('has every first-party stage that fans a sent message out ask MessageVisibility', function (): void {
    $pipeline = app(RuntimeDefinitions::class)->pipelines->get('message.send');
    $fanOut = ['core.notify-offline', 'agents.trigger'];
    $found = [];

    foreach ($pipeline->phase(Phase::AfterCommit) as $stage) {
        if (! in_array($stage->id, $fanOut, true)) {
            continue;
        }
        $found[] = $stage->id;
        $source = (string) file_get_contents((string) (new ReflectionClass($stage->handler))->getFileName());

        expect(str_contains($source, 'MessageVisibility::') || str_contains($source, '->status->isHiddenFromStream()'))
            ->toBeTrue($stage->id.' fans a sent message out without checking stream visibility');
    }

    expect($found)->toEqualCanonicalizing($fanOut);
    expect(app(RuntimeDefinitions::class)->plugins->deliveries['core.broadcast']->handler)
        ->toBe(BroadcastDelivery::class);

    // The projections of a module (forum.*) narrow when they read; a stage that reads a sent message and calls out
    // (Effects::External) with no channel-type condition is a fan-out and must be in the list above.
    foreach ($pipeline->phase(Phase::AfterCommit) as $stage) {
        $source = (string) file_get_contents((string) (new ReflectionClass($stage->handler))->getFileName());

        if ($stage->effects === Effects::External && $stage->channelTypes === [] && str_contains($source, 'SentMessage::class')) {
            expect($fanOut)->toContain($stage->id);
        }
    }
});
