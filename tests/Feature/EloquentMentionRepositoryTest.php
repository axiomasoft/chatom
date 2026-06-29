<?php

declare(strict_types=1);

use Carbon\CarbonInterface;
use Chatom\Contracts\Mentions\MentionRepository;
use Chatom\Enums\Messages\MessageStatus;
use Chatom\Enums\Messages\MessageType;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Mentions\Mention;
use Chatom\Models\Messages\Message;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Drives the panel-aware EloquentMentionRepository::forUser directly against the
 * default-panel SQLite schema (mirrors MessageRepositoriesTest): it must scope to
 * the given user_id, order newest-first by created_at, eager-load the message, and
 * cursor-paginate with the limit clamped to the configured maximum.
 */
uses(RefreshDatabase::class);

function mentionRepo(): MentionRepository
{
    return app(MentionRepository::class);
}

function mentionRepoChannel(): Channel
{
    return Channel::query()->create([
        'type' => 'messaging',
        'created_by' => 'creator',
    ]);
}

function mentionRepoMessage(Channel $channel, string $body = 'mentioning body'): Message
{
    return Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_id' => 'author-1',
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => $body,
    ]);
}

function mentionRepoRow(Message $message, string|int $userId, ?CarbonInterface $at = null): Mention
{
    return Mention::query()->create([
        'message_id' => $message->getKey(),
        'user_id' => $userId,
        'created_at' => $at ?? now(),
    ]);
}

// ---------------------------------------------------------------------------
// scope by user_id
// ---------------------------------------------------------------------------

it('returns only the given user mentions', function (): void {
    $channel = mentionRepoChannel();

    $mine = mentionRepoRow(mentionRepoMessage($channel), 'user-1');
    mentionRepoRow(mentionRepoMessage($channel), 'user-2');

    $page = mentionRepo()->forUser(userId: 'user-1');

    expect($page)->toBeInstanceOf(CursorPaginator::class)
        ->and($page->pluck('id')->all())->toBe([$mine->getKey()]);
});

// ---------------------------------------------------------------------------
// order newest-first by created_at
// ---------------------------------------------------------------------------

it('orders the mentions newest first by created_at', function (): void {
    $channel = mentionRepoChannel();

    $older = mentionRepoRow(mentionRepoMessage($channel), 'user-1', now()->subMinutes(10));
    $newer = mentionRepoRow(mentionRepoMessage($channel), 'user-1', now());

    $page = mentionRepo()->forUser(userId: 'user-1');

    expect($page->pluck('id')->all())->toBe([$newer->getKey(), $older->getKey()]);
});

// ---------------------------------------------------------------------------
// eager-load the message relation
// ---------------------------------------------------------------------------

it('eager-loads the mentioning message', function (): void {
    $channel = mentionRepoChannel();
    $message = mentionRepoMessage($channel, 'eager body');
    mentionRepoRow($message, 'user-1');

    $page = mentionRepo()->forUser(userId: 'user-1');

    /** @var Mention $first */
    $first = $page->first();

    expect($first->relationLoaded('message'))->toBeTrue()
        ->and($first->message)->toBeInstanceOf(Message::class)
        ->and($first->message->getKey())->toBe($message->getKey());
});

// ---------------------------------------------------------------------------
// cursor pagination — per-page size and a usable next cursor
// ---------------------------------------------------------------------------

it('cursor-paginates the mentions with the requested limit', function (): void {
    $channel = mentionRepoChannel();

    foreach (range(1, 5) as $i) {
        mentionRepoRow(mentionRepoMessage($channel), 'user-1', now()->subSeconds(60 - $i));
    }

    $page = mentionRepo()->forUser(userId: 'user-1', limit: 2);

    expect($page->perPage())->toBe(2)
        ->and($page->count())->toBe(2)
        ->and($page->hasMorePages())->toBeTrue()
        ->and($page->nextCursor())->not->toBeNull();
});

it('walks to the next page via the encoded cursor without overlap', function (): void {
    $channel = mentionRepoChannel();

    foreach (range(1, 4) as $i) {
        mentionRepoRow(mentionRepoMessage($channel), 'user-1', now()->subSeconds(60 - $i));
    }

    $first = mentionRepo()->forUser(userId: 'user-1', limit: 2);
    $second = mentionRepo()->forUser(
        userId: 'user-1',
        cursor: $first->nextCursor()?->encode(),
        limit: 2,
    );

    $firstIds = $first->pluck('id')->all();
    $secondIds = $second->pluck('id')->all();

    expect($firstIds)->toHaveCount(2)
        ->and($secondIds)->toHaveCount(2)
        ->and(array_intersect($firstIds, $secondIds))->toBe([]);
});

// ---------------------------------------------------------------------------
// limit clamp to the configured maximum
// ---------------------------------------------------------------------------

it('clamps the per-page limit to the configured maximum', function (): void {
    config()->set('chatom.pagination.max_limit', 3);

    $channel = mentionRepoChannel();

    foreach (range(1, 6) as $i) {
        mentionRepoRow(mentionRepoMessage($channel), 'user-1', now()->subSeconds(60 - $i));
    }

    // Ask for more than the configured maximum; the repository clamps to 3.
    $page = mentionRepo()->forUser(userId: 'user-1', limit: 50);

    expect($page->perPage())->toBe(3)
        ->and($page->count())->toBe(3);
});
