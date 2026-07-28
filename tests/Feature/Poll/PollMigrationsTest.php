<?php

declare(strict_types=1);

use Chatom\Poll\Models\PollExtension;
use Chatom\Poll\Models\PollVote;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

/**
 * Drives the poll package's two migrations through a real SQLite build (Slice 7c-php,
 * criterion 9). PollServiceProvider::boot() loadMigrationsFrom() them, so
 * RefreshDatabase applies chatom_poll_extensions + chatom_poll_votes alongside core's
 * default-panel schema — every assertion reads the actual built schema.
 *
 * The unique(poll_instance_id, user_id, option_id) constraint is the load-bearing
 * invariant: one ballot row per (poll, voter, option). We prove it by inserting a
 * legitimate ballot then a duplicate, asserting the second insert is rejected at the
 * DB layer (a QueryException). The send helpers from PollVoteRoundTripTest build a
 * real PollExtension row so the poll_instance_id FK is satisfied.
 */
uses(RefreshDatabase::class);

it('applies the chatom_poll_extensions instance table on SQLite', function (): void {
    expect(Schema::hasTable(PollExtension::TABLE))->toBeTrue()
        ->and(Schema::hasColumns(PollExtension::TABLE, [
            'panel',
            'instance_id',
            'message_id',
            'version',
            'data',
            'source_type',
            'source_id',
        ]))->toBeTrue();
});

it('applies the chatom_poll_votes ballots table on SQLite', function (): void {
    expect(Schema::hasTable(PollVote::TABLE))->toBeTrue()
        ->and(Schema::hasColumns(PollVote::TABLE, [
            'poll_instance_id',
            'user_id',
            'option_id',
            'created_at',
        ]))->toBeTrue();
});

it('blocks a duplicate ballot via the unique(poll_instance_id, user_id, option_id) constraint', function (): void {
    // A real PollExtension row, so poll_instance_id satisfies its FK to the instance.
    $sender = pollActor('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = pollChannel(['717982dd-6ff5-72fd-8e4c-2d9ceb205148']);
    sendPollMessage($channel, $sender);

    $instance = PollExtension::query()->where('instance_id', 'poll-1')->firstOrFail();

    // The first ballot is accepted.
    PollVote::query()->create([
        'poll_instance_id' => $instance->getKey(),
        'user_id' => '717982dd-6ff5-72fd-8e4c-2d9ceb205148',
        'option_id' => 'A',
    ]);

    // An IDENTICAL (poll, voter, option) ballot is rejected at the DB layer — the
    // unique constraint is what lets single-select replace and multiselect toggle
    // without ever accumulating duplicate rows.
    expect(fn () => PollVote::query()->create([
        'poll_instance_id' => $instance->getKey(),
        'user_id' => '717982dd-6ff5-72fd-8e4c-2d9ceb205148',
        'option_id' => 'A',
    ]))->toThrow(QueryException::class);

    // A different option by the same voter is a distinct, allowed ballot.
    PollVote::query()->create([
        'poll_instance_id' => $instance->getKey(),
        'user_id' => '717982dd-6ff5-72fd-8e4c-2d9ceb205148',
        'option_id' => 'B',
    ]);

    expect(PollVote::query()->where('poll_instance_id', $instance->getKey())->count())->toBe(2);
});
