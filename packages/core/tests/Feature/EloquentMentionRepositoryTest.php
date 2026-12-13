<?php

declare(strict_types=1);

use Carbon\CarbonInterface;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Mentions\Internal\Contracts\MentionRepository;
use Chatom\Mentions\Models\Mention;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Models\Message;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Drives the space-aware EloquentMentionRepository::forUser directly against the
 * default-space SQLite schema (mirrors MessageRepositoriesTest): it must scope to
 * the given actor_id, order newest-first by created_at, eager-load the message, and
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
        'created_by_type' => 'user', 'created_by_id' => 'ee243325-9b0f-e399-b40e-81d2c98a38b6',
    ]);
}

function mentionRepoMessage(Channel $channel, string $body = 'mentioning body'): Message
{
    return Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user', 'sender_id' => '40e4f843-43db-52b4-6146-28f98abcc391',
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => $body,
    ]);
}

function mentionRepoRow(Message $message, string|int $userId, ?CarbonInterface $at = null): Mention
{
    // The inbox lists mentions in channels where the actor holds an active seat only.
    ChannelMember::query()->firstOrCreate(
        ['channel_id' => $message->getAttribute('channel_id'), 'actor_type' => 'user', 'actor_id' => (string) $userId],
        ['channel_role' => MemberRole::Member, 'joined_at' => now()],
    );

    return Mention::query()->create([
        'message_id' => $message->getKey(),
        'actor_type' => 'user', 'actor_id' => $userId,
        'created_at' => $at ?? now(),
    ]);
}

// ---------------------------------------------------------------------------
// scope by actor_id
// ---------------------------------------------------------------------------

it('returns only the given user mentions', function (): void {
    $channel = mentionRepoChannel();

    $mine = mentionRepoRow(mentionRepoMessage($channel), 'd6d77053-92bc-7af6-3332-8bea8c4c6904');
    mentionRepoRow(mentionRepoMessage($channel), '3d58ce20-fe80-2793-e0b2-21905baa60b3');

    $page = mentionRepo()->forUser(userId: ActorRef::of('user', 'd6d77053-92bc-7af6-3332-8bea8c4c6904'));

    expect($page)->toBeInstanceOf(CursorPaginator::class)
        ->and($page->pluck('id')->all())->toBe([$mine->getKey()]);
});

// ---------------------------------------------------------------------------
// order newest-first by created_at
// ---------------------------------------------------------------------------

it('orders the mentions newest first by created_at', function (): void {
    $channel = mentionRepoChannel();

    $older = mentionRepoRow(mentionRepoMessage($channel), 'd6d77053-92bc-7af6-3332-8bea8c4c6904', now()->subMinutes(10));
    $newer = mentionRepoRow(mentionRepoMessage($channel), 'd6d77053-92bc-7af6-3332-8bea8c4c6904', now());

    $page = mentionRepo()->forUser(userId: ActorRef::of('user', 'd6d77053-92bc-7af6-3332-8bea8c4c6904'));

    expect($page->pluck('id')->all())->toBe([$newer->getKey(), $older->getKey()]);
});

// ---------------------------------------------------------------------------
// eager-load the message relation
// ---------------------------------------------------------------------------

it('eager-loads the mentioning message', function (): void {
    $channel = mentionRepoChannel();
    $message = mentionRepoMessage($channel, 'eager body');
    mentionRepoRow($message, 'd6d77053-92bc-7af6-3332-8bea8c4c6904');

    $page = mentionRepo()->forUser(userId: ActorRef::of('user', 'd6d77053-92bc-7af6-3332-8bea8c4c6904'));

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
        mentionRepoRow(mentionRepoMessage($channel), 'd6d77053-92bc-7af6-3332-8bea8c4c6904', now()->subSeconds(60 - $i));
    }

    $page = mentionRepo()->forUser(userId: ActorRef::of('user', 'd6d77053-92bc-7af6-3332-8bea8c4c6904'), limit: 2);

    expect($page->perPage())->toBe(2)
        ->and($page->count())->toBe(2)
        ->and($page->hasMorePages())->toBeTrue()
        ->and($page->nextCursor())->not->toBeNull();
});

it('walks to the next page via the encoded cursor without overlap', function (): void {
    $channel = mentionRepoChannel();

    foreach (range(1, 4) as $i) {
        mentionRepoRow(mentionRepoMessage($channel), 'd6d77053-92bc-7af6-3332-8bea8c4c6904', now()->subSeconds(60 - $i));
    }

    $first = mentionRepo()->forUser(userId: ActorRef::of('user', 'd6d77053-92bc-7af6-3332-8bea8c4c6904'), limit: 2);
    $second = mentionRepo()->forUser(
        userId: ActorRef::of('user', 'd6d77053-92bc-7af6-3332-8bea8c4c6904'),
        cursor: $first->nextCursor()?->encode(),
        limit: 2,
    );

    $firstIds = $first->pluck('id')->all();
    $secondIds = $second->pluck('id')->all();

    request()->merge(['cursor' => $first->nextCursor()->encode()]);
    $again = mentionRepo()->forUser(userId: ActorRef::of('user', 'd6d77053-92bc-7af6-3332-8bea8c4c6904'), limit: 2);

    expect($firstIds)->toHaveCount(2)
        ->and($again->pluck('id')->all())->toBe($firstIds)
        ->and($secondIds)->toHaveCount(2)
        ->and(array_intersect($firstIds, $secondIds))->toBe([]);
});

// ---------------------------------------------------------------------------
// limit clamp to the configured maximum
// ---------------------------------------------------------------------------

it('clamps the per-page limit to the configured maximum', function (): void {
    ChatomConfig::override(['chatom.pagination.default_limit' => 3, 'chatom.pagination.max_limit' => 3]);

    $channel = mentionRepoChannel();

    foreach (range(1, 6) as $i) {
        mentionRepoRow(mentionRepoMessage($channel), 'd6d77053-92bc-7af6-3332-8bea8c4c6904', now()->subSeconds(60 - $i));
    }

    // Ask for more than the configured maximum; the repository clamps to 3.
    $page = mentionRepo()->forUser(userId: ActorRef::of('user', 'd6d77053-92bc-7af6-3332-8bea8c4c6904'), limit: 50);

    expect($page->perPage())->toBe(3)
        ->and($page->count())->toBe(3);
});
