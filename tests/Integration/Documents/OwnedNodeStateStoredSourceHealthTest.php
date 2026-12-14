<?php

declare(strict_types=1);

use Chatom\Diagnostics\Enums\Severity;
use Chatom\Diagnostics\Internal\Services\DoctorReportBuilder;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Documents\NodeDefinition;
use Chatom\Poll\Diagnostics\Internal\StoredSourcesHealthCheck;
use Chatom\Poll\Internal\Persistence\PollStateStore;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Tests\Support\Composition\PollStateFixture as Poll;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(DatabaseMigrations::class);

it('detects dirty Poll-owned stored sources once per physical table without rewriting any bytes', function (): void {
    $message = Poll::message();
    $clean = app(DoctorReportBuilder::class)->build('default');
    expect($clean->slices['chatom.poll.stored-sources'])->toBe(['invalid_source_types' => 0, 'status' => 'ok']);
    DB::table('chatom_polls')->where('message_id', $message->id->value)->update(['source_type' => 'App\\InvalidPoll', 'source_id' => '007']);
    $before = DB::table('chatom_polls')->get()->all();
    // Several node registrations must not multiply a count over the one Poll table.
    app()->instance(NodeRegistry::class, app(NodeRegistry::class)->with(NodeDefinition::make('test.poll-alias')->stateStore(PollStateStore::class, 'poll')));
    $dirty = app(DoctorReportBuilder::class)->build('default');
    $findings = array_values(array_filter($dirty->findings, static fn ($finding): bool => $finding->slice === 'chatom.poll.stored-sources'));
    expect($dirty->slices['chatom.poll.stored-sources'])->toBe(['invalid_source_types' => 1, 'status' => 'invalid'])
        ->and($findings)->toHaveCount(1)->and($findings[0]->code)->toBe('DOC-STORED-001')
        ->and($findings[0]->severity)->toBe(Severity::Info)
        ->and(DB::table('chatom_polls')->get()->all())->toEqual($before);
});

it('does not report unavailable Poll schema as a clean count', function (): void {
    Schema::drop('chatom_poll_votes');
    Schema::drop('chatom_polls');
    $space = app(SpaceDefinitions::class)->get(SpaceId::from('default'));
    [$findings, $facts] = app(StoredSourcesHealthCheck::class)->slice($space);
    expect($findings)->toBe([])->and($facts)->toBe(['status' => 'skipped_schema_unavailable']);
});

it('keeps owner stored source counts isolated between schema spaces', function (): void {
    $message = Poll::message();
    DB::table('chatom_polls')->where('message_id', $message->id->value)->update(['source_type' => 'App\\Dirty']);
    $spaces = app(SpaceDefinitions::class);
    [$defaultFindings, $default] = app(StoredSourcesHealthCheck::class)->slice($spaces->get(SpaceId::from('default')));
    [$otherFindings, $other] = app(StoredSourcesHealthCheck::class)->slice($spaces->get(SpaceId::from('forum')));
    expect($default['invalid_source_types'])->toBe(1)->and($defaultFindings)->toHaveCount(1)
        ->and($otherFindings)->toBe([])->and($other['invalid_source_types'] ?? null)->not->toBe(1);
    $registry = spaceRegistryFixture(app(SpaceRegistry::class), (new Space)->id('p25-alias')->aliasOf('default')->channelType('messaging'));
    app()->instance(SpaceRegistry::class, $registry);
    [$aliasFindings, $alias] = app(StoredSourcesHealthCheck::class)->slice($registry->get('p25-alias'));
    expect($alias)->toBe($default)->and($aliasFindings)->toHaveCount(1);
});
