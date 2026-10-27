<?php

declare(strict_types=1);

use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageReferenceId;
use Chatom\Messages\Data\ViewerMessageHistory;
use Chatom\Messages\Enums\MessageReadVisibility;
use Chatom\Outbox\Data\DeliveryResult;
use Chatom\Outbox\Internal\DeliveryClock;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Tests\Fixtures\Composition\PortRows;
use Chatom\Tests\Support\Outbox\RelayFixture as F;

pest()->group('committed-baseline');
beforeEach(fn () => F::boot());

it('rechecks current owner visibility on retry and never sends stale content to a revoked recipient', function (string $revocation): void {
    $channel = PortRows::channel();
    $seat = PortRows::seat($channel);
    $message = PortRows::message($channel);
    $id = F::stage(extra: ['channel_id' => $channel->getKey(), 'message_id' => $message->getKey()]);
    $canonical = F::row()->value('payload');
    $calls = 0;
    $transport = [];
    F::$handler = function ($delivery) use (&$calls, &$transport): DeliveryResult {
        $calls++;
        $reader = app(ViewerMessageReader::class);
        $channel = ChannelId::from($delivery->payload['channel_id']);
        $message = MessageId::from($delivery->payload['message_id']);
        $visibility = $reader->visibilityOf($delivery->space, PortRows::viewer(), [new MessageReferenceId($channel, $message)]);

        if (($visibility[$message->value] ?? null) !== MessageReadVisibility::Visible) {
            return DeliveryResult::cancelled('RECIPIENT_OR_MESSAGE_REVOKED');
        }
        $current = $reader->history(new ViewerMessageHistory($delivery->space, $channel, PortRows::viewer()));
        expect($current->items)->not->toBeEmpty();

        if ($calls === 1) {
            return DeliveryResult::retry(DeliveryClock::read(app(SpaceTransactions::class)->connection($delivery->space)), 'TRANSPORT_UNAVAILABLE');
        }
        $transport[] = $current->items[0];

        return DeliveryResult::succeeded();
    };
    app(DeliveryRelay::class)->processSpace(F::space(), 1);
    match ($revocation) {
        'hidden' => $message->update(['status' => 'hidden']),
        'deleted' => $message->delete(),
        'recipient_left' => $seat->update(['left_at' => '2026-01-01 00:00:00']),
    };
    F::due();
    app(DeliveryRelay::class)->processSpace(F::space(), 1);
    expect($calls)->toBe(2)->and($transport)->toBe([])->and(F::row()->value('status'))->toBe('cancelled')
        ->and(F::row()->value('payload'))->toBe($canonical)->and(F::row()->value('delivery_id'))->toBe($id->value);
})->with(['hidden', 'deleted', 'recipient_left']);

it('parks a changed destination policy instead of silently retargeting the captured revision', function (): void {
    F::stage();
    $transport = [];
    F::$handler = function ($delivery) use (&$transport): DeliveryResult {
        if ($delivery->payload['destination_revision'] !== 'endpoint-v2') {
            return DeliveryResult::permanentFailure('DELIVERY_DESTINATION_REVISION_REVOKED');
        }
        $transport[] = 'new endpoint';

        return DeliveryResult::succeeded();
    };
    app(DeliveryRelay::class)->processSpace(F::space(), 1);
    expect($transport)->toBe([])->and(F::row()->value('status'))->toBe('dead')
        ->and(json_decode(F::row()->value('payload'), true)['destination_revision'])->toBe('endpoint-v1');
});
