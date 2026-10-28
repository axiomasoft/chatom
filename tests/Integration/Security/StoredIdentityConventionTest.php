<?php

declare(strict_types=1);

use Chatom\Diagnostics\Internal\Services\DoctorReportBuilder;
use Chatom\Documents\Data\NodeStateKey;
use Chatom\Documents\Data\NodeStateWrite;
use Chatom\Documents\Enums\ReferencePolicy;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Poll\Internal\Persistence\PollStateStore;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Tests\Support\Composition\PollStateFixture as Poll;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

it('stores protocol source aliases but refuses new package deployment and class identities through the actual owner writer', function (): void {
    $message = Poll::message();
    $space = SpaceId::from('default');
    $key = new NodeStateKey($space, $message->id, 'chatom.poll', 'same');
    $write = function (string $type) use ($key, $space, $message): void {
        app(SpaceTransactions::class)->run($space, function () use ($key, $space, $message, $type): void {
            $locks = app(MessageReadLocks::class)->forTransaction($space, [$message->channel]);
            app(PollStateStore::class)->persist(new NodeStateWrite($key, $message->channel, 1,
                ['tallies' => ['A' => 0, 'B' => 0], 'totalVotes' => 0], ReferencePolicy::Both, $type, '007', $locks));
        });
    };
    $write('chatom.poll');
    expect(DB::table('chatom_polls')->value('source_type'))->toBe('chatom.poll')
        ->and(DB::table('chatom_polls')->value('source_id'))->toBe('007');
    $before = DB::table('chatom_polls')->get()->all();
    foreach (['App\\NewPoll', 'axiomasoft/chatom-poll', 'release/2026-10-28'] as $type) {
        expect(fn () => $write($type))->toThrow(ValidationException::class);
        expect(DB::table('chatom_polls')->get()->all())->toEqual($before);
    }
});

it('reads existing legacy pointers without rewriting them and diagnoses their owning health slice', function (): void {
    $message = Poll::message();
    DB::table('chatom_polls')->where('message_id', $message->id->value)->update(['source_type' => 'App\\LegacyPoll', 'source_id' => '007']);
    $before = DB::table('chatom_polls')->get()->all();
    $report = app(DoctorReportBuilder::class)->build('default');
    expect($report->slices['chatom.poll.stored-sources'])->toBe(['legacy_source_types' => 1, 'status' => 'legacy'])
        ->and(array_values(array_filter($report->findings, static fn ($finding) => $finding->slice === 'chatom.poll.stored-sources'))[0]->code)->toBe('DOC-STORED-001')
        ->and(DB::table('chatom_polls')->get()->all())->toEqual($before);
    // The real owner action reads the old row; health is diagnostic, not an implicit data migration.
    Poll::act($message, ['A'], 'legacy-source-read');
    $row = DB::table('chatom_polls')->where('message_id', $message->id->value)->first();
    expect($row->source_type)->toBe('App\\LegacyPoll')->and($row->source_id)->toBe('007');
});
