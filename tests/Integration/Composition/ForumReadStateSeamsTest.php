<?php

declare(strict_types=1);

use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Contracts\MessageStreamAggregates;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageReferenceId;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Tests\Fixtures\Composition\PortRows;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('derives ordinals from stream created-at keys and omits deleted hidden missing and wrong-channel references', function (): void {
    $channel = PortRows::channel();
    $other = PortRows::channel();
    $first = PortRows::message($channel, position: 8, createdAt: '2026-01-01 00:00:01');
    $hidden = PortRows::message($channel, 'hidden', 9, '2026-01-01 00:00:02');
    $last = PortRows::message($channel, position: 2, createdAt: '2026-01-01 00:00:03');
    $deleted = PortRows::message($channel, position: 10);
    $deleted->delete();
    $id = ChannelId::from($channel->getKey());
    $space = SpaceId::from('default');
    $aggregate = app(MessageStreamAggregates::class);
    expect($aggregate->ordinal($space, $id, MessageId::from($last->getKey())))->toBe(2)
        ->and($aggregate->ordinal($space, $id, MessageId::from($hidden->getKey())))->toBeNull()
        ->and($aggregate->ordinal($space, ChannelId::from($other->getKey()), MessageId::from($first->getKey())))->toBeNull();
    $refs = array_map(fn ($message) => new MessageReferenceId($id, MessageId::from($message->getKey())), [$last, $hidden, $deleted, $first, $last]);
    expect(array_map(fn ($message) => $message->value, $aggregate->visibleIds($space, $refs)))
        ->toBe([$last->getKey(), $first->getKey()]);
});
