<?php

declare(strict_types=1);

use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageReferenceId;
use Chatom\Messages\Data\ViewerMessageHistory;
use Chatom\Messages\Enums\MessageHistoryOrder;
use Chatom\Messages\Enums\MessageReadVisibility;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Tests\Fixtures\Composition\PortRows;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('filters hidden and deleted boundary rows before created-at and position paging for each viewer', function (): void {
    $channel = PortRows::channel();
    PortRows::seat($channel);
    PortRows::seat($channel, 'moderator', 'moderator');
    $first = PortRows::message($channel, position: 30, createdAt: '2026-01-01 00:00:01');
    $hidden = PortRows::message($channel, 'hidden', 20, '2026-01-01 00:00:03');
    $deleted = PortRows::message($channel, position: 40, createdAt: '2026-01-01 00:00:04');
    $deleted->delete();
    $last = PortRows::message($channel, position: 10, createdAt: '2026-01-01 00:00:02');
    $reader = app(ViewerMessageReader::class);
    $space = SpaceId::from('default');
    $id = ChannelId::from($channel->getKey());
    $page = $reader->history(new ViewerMessageHistory($space, $id, PortRows::viewer(), limit: 1));
    expect($page->items[0]->id->value)->toBe($last->getKey())->and($page->nextCursor)->not->toBeNull();
    $next = $reader->history(new ViewerMessageHistory($space, $id, PortRows::viewer(), cursor: $page->nextCursor, limit: 1));
    expect($next->items[0]->id->value)->toBe($first->getKey())->and($next->nextCursor)->toBeNull();
    $mod = $reader->history(new ViewerMessageHistory($space, $id, PortRows::viewer('moderator')));
    expect(array_map(fn ($view) => $view->id->value, $mod->items))->toBe([$hidden->getKey(), $last->getKey(), $first->getKey()]);
    $position = $reader->history(new ViewerMessageHistory($space, $id, PortRows::viewer(), MessageHistoryOrder::PositionDescending));
    expect($position->items[0]->id->value)->toBe($first->getKey());
    $visibility = $reader->visibilityOf($space, PortRows::viewer(), array_map(fn ($message) => new MessageReferenceId($id, MessageId::from($message->getKey())), [$first, $hidden, $deleted]));
    expect($visibility)->toBe([$first->getKey() => MessageReadVisibility::Visible, $hidden->getKey() => MessageReadVisibility::Withheld, $deleted->getKey() => MessageReadVisibility::Deleted]);
});

it('rejects cross-viewer and cross-order cursors and inaccessible history without disclosing content', function (): void {
    $channel = PortRows::channel();
    PortRows::seat($channel);
    PortRows::seat($channel, 'another');
    PortRows::message($channel);
    PortRows::message($channel, position: 2);
    $reader = app(ViewerMessageReader::class);
    $space = SpaceId::from('default');
    $id = ChannelId::from($channel->getKey());
    $cursor = $reader->history(new ViewerMessageHistory($space, $id, PortRows::viewer(), limit: 1))->nextCursor;
    expect(fn () => $reader->history(new ViewerMessageHistory($space, $id, PortRows::viewer('another'), cursor: $cursor)))
        ->toThrow(HttpResponseException::class)
        ->and(fn () => $reader->history(new ViewerMessageHistory($space, $id, PortRows::viewer(), MessageHistoryOrder::PositionDescending, $cursor)))
        ->toThrow(HttpResponseException::class)
        ->and(fn () => $reader->history(new ViewerMessageHistory($space, $id, PortRows::viewer('outsider'))))
        ->toThrow(ChannelNotFoundException::class);
});

it('bounds pointer classification in a page-sized batch and rejects oversized input', function (): void {
    $channel = PortRows::channel();
    PortRows::seat($channel);
    $message = PortRows::message($channel, 'pending');
    $reference = new MessageReferenceId(ChannelId::from($channel->getKey()), MessageId::from($message->getKey()));
    $reader = app(ViewerMessageReader::class);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $reader->visibilityOf(SpaceId::from('default'), PortRows::viewer(), array_fill(0, 200, $reference));
    expect(DB::getQueryLog())->toHaveCount(1)
        ->and(fn () => $reader->visibilityOf(SpaceId::from('default'), PortRows::viewer(), array_fill(0, 201, $reference)))
        ->toThrow(InvalidArgumentException::class);
});
