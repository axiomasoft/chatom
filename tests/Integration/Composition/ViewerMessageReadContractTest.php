<?php

declare(strict_types=1);

use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\MessageHistory;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageReferenceId;
use Chatom\Messages\Data\ViewerMessageHistory;
use Chatom\Messages\Enums\MessageHistoryOrder;
use Chatom\Messages\Enums\MessageReadVisibility;
use Chatom\ReadState\Contracts\ReadState;
use Chatom\ReadState\Data\ReadBy;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Tests\Fixtures\Composition\PortRows;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Carbon;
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

it('starts history at its first page even when the host request is paging another list', function (): void {
    $channel = PortRows::channel();
    PortRows::seat($channel);
    $first = PortRows::message($channel, position: 1);
    $last = PortRows::message($channel, position: 2);
    $space = SpaceId::from('default');
    $id = ChannelId::from($channel->getKey());
    request()->merge(['cursor' => (new Cursor(['position' => 1, 'id' => $first->getKey()]))->encode()]);

    $viewer = app(ViewerMessageReader::class)->history(new ViewerMessageHistory(
        $space, $id, PortRows::viewer(), MessageHistoryOrder::PositionDescending, limit: 1,
    ));
    $history = app(Messages::class)->history(new MessageHistory($id, $space, limit: 1));

    expect($viewer->items)->toHaveCount(1)
        ->and($viewer->items[0]->id->value)->toBe($last->getKey())
        ->and($history->items)->toHaveCount(1)
        ->and($history->items[0]->id->value)->toBe($last->getKey());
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

it('returns a list of typed readers who reached the message excluding its author', function (): void {
    $channel = PortRows::channel();
    $message = PortRows::message($channel, position: 2);
    foreach (['writer' => 2, 'before' => 1, 'reader' => 2, 'later' => 3] as $actor => $position) {
        PortRows::seat($channel, $actor)->forceFill(['last_read_position' => $position])->save();
    }

    $readers = app(ReadState::class)->readBy(new ReadBy(MessageId::from($message->getKey())));

    expect(array_is_list($readers))->toBeTrue()
        ->and(array_map(strval(...), $readers))->toEqualCanonicalizing(['user:reader', 'user:later']);
});

it('keeps message and channel IDs paired when classifying a mixed batch', function (): void {
    $left = PortRows::channel('left');
    $right = PortRows::channel('right');
    PortRows::seat($left);
    PortRows::seat($right);
    $first = PortRows::message($left);
    $second = PortRows::message($right);
    $wrong = PortRows::message($right);
    $leftId = ChannelId::from($left->getKey());
    $rightId = ChannelId::from($right->getKey());

    $result = app(ViewerMessageReader::class)->visibilityOf(SpaceId::from('default'), PortRows::viewer(), [
        new MessageReferenceId($rightId, MessageId::from($second->getKey())),
        new MessageReferenceId($leftId, MessageId::from($wrong->getKey())),
        new MessageReferenceId($leftId, MessageId::from('not-a-uuid')),
        new MessageReferenceId($leftId, MessageId::from($first->getKey())),
    ]);

    expect($result)->toBe([
        $second->getKey() => MessageReadVisibility::Visible,
        $wrong->getKey() => MessageReadVisibility::Missing,
        'not-a-uuid' => MessageReadVisibility::Missing,
        $first->getKey() => MessageReadVisibility::Visible,
    ]);
});

it('bounds pointer classification in a page-sized batch and rejects oversized input', function (): void {
    $channel = PortRows::channel();
    PortRows::seat($channel);
    $message = PortRows::message($channel, 'pending');
    $reference = new MessageReferenceId(ChannelId::from($channel->getKey()), MessageId::from($message->getKey()));
    $reader = app(ViewerMessageReader::class);
    Carbon::setTestNow('2026-12-12 12:00:00');
    DB::enableQueryLog();
    DB::flushQueryLog();
    try {
        $space = SpaceId::from('default');
        $viewer = PortRows::viewer();
        $one = $reader->visibilityOf($space, $viewer, [$reference]);
        $bindings = DB::getQueryLog()[0]['bindings'];
        DB::flushQueryLog();
        $many = $reader->visibilityOf($space, $viewer, array_fill(0, 200, $reference));
        expect($many)->toBe($one)
            ->and(DB::getQueryLog())->toHaveCount(1)
            ->and(DB::getQueryLog()[0]['bindings'])->toEqual($bindings)
            ->and(fn () => $reader->visibilityOf(SpaceId::from('default'), PortRows::viewer(), array_fill(0, 201, $reference)))
            ->toThrow(InvalidArgumentException::class);
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
        Carbon::setTestNow();
    }
});
