<?php

declare(strict_types=1);

use Acme\LegacyHost\HostEnvironment;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Diagnostics\Enums\Severity;
use Chatom\Diagnostics\Internal\Services\DoctorReportBuilder;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Documents\NodeDefinition;
use Chatom\Poll\Diagnostics\Internal\StoredSourcesHealthCheck;
use Chatom\Poll\Internal\Persistence\PollStateStore;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Tests\Support\Composition\PollStateFixture as Poll;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(DatabaseMigrations::class);
require_once __DIR__.'/../../Fixtures/Documents/LegacyHostFixture.php';

it('detects dirty Poll-owned stored sources once per physical table without rewriting any bytes', function (): void {
    $message = Poll::message();
    $clean = app(DoctorReportBuilder::class)->build('default');
    expect($clean->slices['chatom.poll.stored-sources'])->toBe(['legacy_source_types' => 0, 'status' => 'ok']);
    DB::table('chatom_polls')->where('message_id', $message->id->value)->update(['source_type' => 'App\\LegacyPoll', 'source_id' => '007']);
    $before = DB::table('chatom_polls')->get()->all();
    // Several node registrations must not multiply a count over the one Poll table.
    app()->instance(NodeRegistry::class, app(NodeRegistry::class)->with(NodeDefinition::make('test.poll-alias')->stateStore(PollStateStore::class, 'poll')));
    $dirty = app(DoctorReportBuilder::class)->build('default');
    $findings = array_values(array_filter($dirty->findings, static fn ($finding): bool => $finding->slice === 'chatom.poll.stored-sources'));
    expect($dirty->slices['chatom.poll.stored-sources'])->toBe(['legacy_source_types' => 1, 'status' => 'legacy'])
        ->and($dirty->slices['DOC-STORED'])->toBe(['legacy_source_types' => 0, 'status' => 'ok'])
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
    expect($default['legacy_source_types'])->toBe(1)->and($defaultFindings)->toHaveCount(1)
        ->and($otherFindings)->toBe([])->and($other['legacy_source_types'] ?? null)->not->toBe(1);
    $registry = spaceRegistryFixture(app(SpaceRegistry::class), (new Space)->id('p25-alias')->aliasOf('default')->channelType('messaging'));
    app()->instance(SpaceRegistry::class, $registry);
    [$aliasFindings, $alias] = app(StoredSourcesHealthCheck::class)->slice($registry->get('p25-alias'));
    expect($alias)->toBe($default)->and($aliasFindings)->toHaveCount(1);
});

it('keeps external-host and Poll stored source slices together with the same finding code', function (): void {
    $message = Poll::message();
    DB::table('chatom_polls')->where('message_id', $message->id->value)->update(['source_type' => 'App\\DirtyPoll']);
    Schema::create('chatom_host_node_states', function (Blueprint $table): void {
        $table->increments('id');
        $table->string('message_id');
        $table->string('instance_id');
        $table->integer('version');
        $table->json('data');
        $table->string('source_type')->nullable();
        $table->string('source_id')->nullable();
        $table->timestamps();
    });
    [$adapter, $definition, $definitions, $schema] = HostEnvironment::make();
    $space = SpaceId::from('default');
    $adapter->persist($definition, $space, $message->id->value, ['instanceId' => 'host', 'data' => [], 'source' => ['type' => 'host.poll', 'id' => '1']]);
    DB::table('chatom_host_node_states')->update(['source_type' => 'App\\DirtyHost']);
    $before = DB::table('chatom_host_node_states')->get()->all();
    app()->instance(RuntimeDefinitions::class, $definitions);
    app()->instance(CompiledSchema::class, $schema);
    app()->instance(NodeRegistry::class, new NodeRegistry($definitions->plugins->nodes));
    $registry = spaceRegistryFixture(app(SpaceRegistry::class), (new Space)->id('p25-host-alias')->aliasOf('default')->tablePrefix('chatom')->channelType('messaging'));
    app()->instance(SpaceRegistry::class, $registry);
    expect($schema->applies('default', 'hoststate'))->toBeTrue()
        ->and($schema->applies('forum', 'hoststate'))->toBeFalse();
    $report = app(DoctorReportBuilder::class)->build('default');
    $findings = array_values(array_filter($report->findings, static fn ($finding): bool => $finding->code === 'DOC-STORED-001'));
    expect($report->slices['DOC-STORED']['legacy_source_types'])->toBe(1)
        ->and($report->slices['chatom.poll.stored-sources']['legacy_source_types'])->toBe(1)
        ->and(array_column($findings, 'slice'))->toEqualCanonicalizing(['DOC-STORED', 'chatom.poll.stored-sources'])
        ->and(DB::table('chatom_host_node_states')->get()->all())->toEqual($before);

    $alias = app(DoctorReportBuilder::class)->build('p25-host-alias');
    expect($alias->slices['DOC-STORED'])->toBe($report->slices['DOC-STORED'])
        ->and($alias->slices['chatom.poll.stored-sources'])->toBe($report->slices['chatom.poll.stored-sources']);

    $connection = DB::connection($registry->get('forum')->connectionName());
    $connection->enableQueryLog();
    $connection->flushQueryLog();
    $forum = app(DoctorReportBuilder::class)->build('forum');
    $queries = $connection->getQueryLog();
    $connection->disableQueryLog();

    expect($forum->slices)->toHaveKeys(['DOC-SCHEMA', 'DOC-INDEX', 'DOC-DRIFT', 'DOC-STORED', 'DOC-WORKER', 'chatom.poll.stored-sources'])
        ->and($forum->slices['DOC-STORED'])->toBe(['legacy_source_types' => 0, 'status' => 'ok'])
        ->and($forum->slices['DOC-WORKER']['space'])->toBe('forum')
        ->and(array_filter($queries, static fn (array $query): bool => str_contains(json_encode($query, JSON_THROW_ON_ERROR), 'host_node_states')))->toBe([])
        ->and(DB::table('chatom_host_node_states')->get()->all())->toEqual($before);
});
