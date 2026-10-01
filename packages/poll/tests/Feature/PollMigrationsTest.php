<?php

declare(strict_types=1);

use Chatom\Channels\Models\Channel;
use Chatom\Messages\Models\Message;
use Chatom\Poll\Internal\Models\PollVote;
use Chatom\Poll\Models\Internal\PollExtension;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

/**
 * Drives the poll package's two migrations through a real SQLite build (Slice 7c-php,
 * criterion 9). PollServiceProvider::boot() loadMigrationsFrom() them, so
 * RefreshDatabase applies chatom_poll_extensions + chatom_poll_votes alongside core's
 * default-space schema — every assertion reads the actual built schema.
 *
 * The unique(poll_instance_id, user_id, option_id) constraint is the load-bearing
 * invariant: one ballot row per (poll, voter, option). We prove it by inserting a
 * legitimate ballot then a duplicate, asserting the second insert is rejected at the
 * DB layer (a QueryException). The send helpers from PollVoteRoundTripTest build a
 * real PollExtension row so the poll_instance_id FK is satisfied.
 */
uses(RefreshDatabase::class);

it('applies the chatom_poll_extensions instance table on SQLite', function (): void {
    expect(Schema::hasTable((new PollExtension)->getTable()))->toBeTrue()
        ->and(Schema::hasColumns((new PollExtension)->getTable(), [
            'space',
            'instance_id',
            'message_id',
            'version',
            'data',
            'source_type',
            'source_id',
        ]))->toBeTrue();
});

it('applies the chatom_poll_votes ballots table on SQLite', function (): void {
    expect(Schema::hasTable((new PollVote)->getTable()))->toBeTrue()
        ->and(Schema::hasColumns((new PollVote)->getTable(), [
            'poll_instance_id',
            'user_id',
            'option_id',
            'created_at',
        ]))->toBeTrue();
});

it('blocks a duplicate ballot via the unique(poll_instance_id, user_id, option_id) constraint', function (): void {
    // Seed the FK parents locally; this schema test does not need the send path.
    $actorId = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => $actorId]);
    $message = Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user', 'sender_id' => $actorId,
        'type' => 'regular',
        'status' => 'sent',
        'body' => 'poll schema fixture',
    ]);
    $instance = PollExtension::query()->create([
        'instance_id' => 'poll-1',
        'message_id' => $message->getKey(),
        'version' => 1,
        'data' => [],
    ]);

    // The first ballot is accepted.
    PollVote::query()->create([
        'poll_instance_id' => $instance->getKey(),
        'user_type' => 'user', 'user_id' => '717982dd-6ff5-72fd-8e4c-2d9ceb205148',
        'option_id' => 'A',
    ]);

    // An IDENTICAL (poll, voter, option) ballot is rejected at the DB layer — the
    // unique constraint is what lets single-select replace and multiselect toggle
    // without ever accumulating duplicate rows.
    expect(fn () => app(SpaceTransactions::class)->run(app(SpaceDefinitions::class)->default()->spaceId(), fn () => PollVote::query()->create([
        'poll_instance_id' => $instance->getKey(),
        'user_type' => 'user', 'user_id' => '717982dd-6ff5-72fd-8e4c-2d9ceb205148',
        'option_id' => 'A',
    ])))->toThrow(QueryException::class);

    // A different option by the same voter is a distinct, allowed ballot.
    PollVote::query()->create([
        'poll_instance_id' => $instance->getKey(),
        'user_type' => 'user', 'user_id' => '717982dd-6ff5-72fd-8e4c-2d9ceb205148',
        'option_id' => 'B',
    ]);

    expect(PollVote::query()->where('poll_instance_id', $instance->getKey())->count())->toBe(2);
});
