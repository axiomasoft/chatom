<?php

declare(strict_types=1);

use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Schema\Exceptions\InvalidSchemaException;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Services\ConnectionIdentity;
use Chatom\Schema\Internal\Services\RecordingSchemaWriter;
use Chatom\Schema\Internal\Services\SchemaCompiler;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Chatom\Schema\Internal\Services\SpaceSchemaFactory;
use Chatom\Tests\Fixtures\Schema\FixtureComponent;
use Chatom\Tests\Fixtures\Schema\FixtureStep;
use Chatom\Tests\Fixtures\Schema\Policy\AlterForeignTableStep;
use Chatom\Tests\Fixtures\Schema\Policy\CreateMessageNotesStep;
use Chatom\Tests\Fixtures\Schema\Policy\CreateMessagesStep;
use Chatom\Tests\Fixtures\Schema\Policy\CreateTopicNotesStep;
use Chatom\Tests\Fixtures\Schema\Policy\CreateTopicsStep;
use Chatom\Tests\Fixtures\Schema\Policy\CreateUndeclaredTableStep;
use Chatom\Tests\Fixtures\Schema\StateStep;
use Chatom\Tests\Support\Schema\CompilesTestSpaces;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

const POLICY_STATE_STEP = '2026_10_01_000001_create_space_state';
const POLICY_MESSAGES_STEP = '2026_10_01_000002_create_messages';
const POLICY_ALTER_STEP = '2026_10_01_000451_alter_messages';
const POLICY_STRAY_STEP = '2026_10_01_000461_create_stray';
const POLICY_TOPIC_NOTES_STEP = '2026_10_01_000431_create_topic_notes';
const POLICY_MESSAGE_NOTES_STEP = '2026_10_01_000441_create_message_notes';

afterEach(function (): void {
    foreach (['message_notes', 'topic_notes', 'topics', 'messages', 'space_state'] as $logical) {
        Schema::dropIfExists('sales_'.$logical);
    }

    CompilesTestSpaces::reset();
});

/** The owner of `messages` and `space_state`: the role core plays for a real companion package. */
function policyCore(): FixtureComponent
{
    return new FixtureComponent('core', ['space_state', 'messages'], [
        POLICY_STATE_STEP => StateStep::class,
        POLICY_MESSAGES_STEP => CreateMessagesStep::class,
    ]);
}

/** @param  list<string>  $dependsOn */
function policyForum(array $dependsOn = ['core']): FixtureComponent
{
    return new FixtureComponent('forum', ['topics'], ['2026_10_01_000411_create_topics' => CreateTopicsStep::class], $dependsOn);
}

/** @param  list<SchemaComponent>  $components  everything but core */
function policyBind(array $components): CompiledSchema
{
    return CompilesTestSpaces::bind(app(), ['sales'], [policyCore(), ...$components]);
}

/** Replays every step into an ExpectedSchema: the path of doctor, status and the step runner's own pre-check. */
function policyRecord(CompiledSchema $compiled): void
{
    (new SchemaStepRunner($compiled, app('db')))->record($compiled->space('sales'), $compiled->plan('sales'), DB::connection('testing'));
}

function policyRunner(CompiledSchema $compiled): SchemaStepRunner
{
    $runner = new SchemaStepRunner($compiled, app('db'));
    $runner->up('sales', 'core', POLICY_STATE_STEP);
    $runner->up('sales', 'core', POLICY_MESSAGES_STEP);

    return $runner;
}

function policyEnforceForeignKeys(): void
{
    if (DB::connection('testing')->getDriverName() === 'sqlite') {
        DB::statement('PRAGMA foreign_keys = ON');
    }
}

it('P1: refuses a step that alters a table owned by another component', function (): void {
    $compiled = policyBind([new FixtureComponent('intruder', ['intruder'], [POLICY_ALTER_STEP => AlterForeignTableStep::class], ['core'])]);

    expect(fn () => policyRecord($compiled))
        ->toThrow(LogicException::class, 'SCHEMA_FOREIGN_TABLE [intruder] step '.POLICY_ALTER_STEP.' touches messages owned by core');
});

it('P1: the step runner refuses the same step before any DDL runs', function (): void {
    $compiled = policyBind([new FixtureComponent('intruder', ['intruder'], [POLICY_ALTER_STEP => AlterForeignTableStep::class], ['core'])]);
    $runner = policyRunner($compiled);

    expect(fn () => $runner->up('sales', 'intruder', POLICY_ALTER_STEP))
        ->toThrow(LogicException::class, 'SCHEMA_FOREIGN_TABLE [intruder] step '.POLICY_ALTER_STEP.' touches messages owned by core')
        ->and(Schema::hasTable('sales_messages'))->toBeTrue()
        ->and(Schema::hasColumn('sales_messages', 'x'))->toBeFalse();
});

it('P1: refuses a step that creates a table no component lists in tables()', function (): void {
    $compiled = policyBind([new FixtureComponent('drifter', ['drifter'], [POLICY_STRAY_STEP => CreateUndeclaredTableStep::class], ['core'])]);

    expect(fn () => policyRecord($compiled))
        ->toThrow(LogicException::class, 'SCHEMA_FOREIGN_TABLE [drifter] step '.POLICY_STRAY_STEP.' touches stray owned by no component');
});

it('P1: table() resolves the name of a dependency table and grants no write access to it', function (): void {
    $space = new SchemaSpace('sales', false, 'testing', '', IdStrategy::Ulid, 'sales');
    $schema = SpaceSchemaFactory::make(
        $space,
        'message_notes',
        ['message_notes'],
        ['message_notes', 'messages'],
        new RecordingSchemaWriter(DB::connection('testing')),
        ['message_notes' => 'message_notes', 'messages' => 'core'],
        POLICY_MESSAGE_NOTES_STEP,
    );
    $define = static function (Blueprint $table): void {};
    $message = 'SCHEMA_FOREIGN_TABLE [message_notes] step '.POLICY_MESSAGE_NOTES_STEP.' touches messages owned by core';

    expect($schema->table('messages'))->toBe('sales_messages')
        ->and(fn () => $schema->alter('messages', $define))->toThrow(LogicException::class, $message)
        ->and(fn () => $schema->drop('messages'))->toThrow(LogicException::class, $message)
        ->and(fn () => $schema->object('trigger', 'messages_guard', 'messages', 'SELECT 1', 'SELECT 1'))->toThrow(LogicException::class, $message)
        ->and(fn () => $schema->dropObject('trigger', 'messages_guard', 'messages', 'SELECT 1'))->toThrow(LogicException::class, $message);
});

it('P2: refuses a foreign key to a table whose owner is not in dependsOn()', function (): void {
    $compiled = policyBind([
        policyForum(),
        new FixtureComponent('topic_notes', ['topic_notes'], [POLICY_TOPIC_NOTES_STEP => CreateTopicNotesStep::class], ['core']),
    ]);

    expect(fn () => policyRecord($compiled))
        ->toThrow(LogicException::class, 'SCHEMA_FK_UNDECLARED [topic_notes] topic_notes -> topics: add the owner to dependsOn()');
});

it('P2: the step runner refuses the undeclared foreign key before the table is created', function (): void {
    $compiled = policyBind([
        policyForum(),
        new FixtureComponent('topic_notes', ['topic_notes'], [POLICY_TOPIC_NOTES_STEP => CreateTopicNotesStep::class], ['core']),
    ]);
    $runner = policyRunner($compiled);
    $runner->up('sales', 'forum', '2026_10_01_000411_create_topics');

    expect(fn () => $runner->up('sales', 'topic_notes', POLICY_TOPIC_NOTES_STEP))
        ->toThrow(LogicException::class, 'SCHEMA_FK_UNDECLARED [topic_notes] topic_notes -> topics: add the owner to dependsOn()')
        ->and(Schema::hasTable('sales_topic_notes'))->toBeFalse();
});

it('P2: accepts the same foreign key once the owner is named in dependsOn()', function (): void {
    $compiled = policyBind([
        policyForum(),
        new FixtureComponent('topic_notes', ['topic_notes'], [POLICY_TOPIC_NOTES_STEP => CreateTopicNotesStep::class], ['core', 'forum']),
    ]);

    policyRecord($compiled);

    expect($compiled->referenceable('topic_notes'))->toContain('topics', 'topic_notes');
});

it('P3: two components cannot declare the same logical table', function (): void {
    $config = config('database.connections.testing');
    $steps = ['2026_10_01_000421_create_comment_nodes' => FixtureStep::class];
    $components = [
        policyCore(),
        new FixtureComponent('comments', ['comment_nodes'], $steps, ['core']),
        new FixtureComponent('comments_ext', ['comment_nodes'], ['2026_10_01_000422_create_comment_nodes' => FixtureStep::class], ['core']),
    ];
    $spaces = [new SchemaSpace('sales', false, 'testing', '', IdStrategy::Ulid, 'sales')];

    expect(fn () => (new SchemaCompiler)->compile($components, $spaces, ['testing' => ConnectionIdentity::of('testing', $config)]))
        ->toThrow(InvalidSchemaException::class, 'logical table [comment_nodes] is declared by [comments] and [comments_ext]');
});

it('P3: a dependsOn() naming a component nobody registered is a compile error', function (): void {
    $config = config('database.connections.testing');
    $components = [
        policyCore(),
        new FixtureComponent('comments', ['comment_nodes'], ['2026_10_01_000421_create_comment_nodes' => FixtureStep::class], ['core', 'forum']),
    ];
    $spaces = [new SchemaSpace('sales', false, 'testing', '', IdStrategy::Ulid, 'sales')];

    expect(fn () => (new SchemaCompiler)->compile($components, $spaces, ['testing' => ConnectionIdentity::of('testing', $config)]))
        ->toThrow(InvalidSchemaException::class, 'component [comments] depends on unknown component [forum]');
});

it('P4: a companion keyed by messages.id is created and its foreign key holds', function (): void {
    $compiled = policyBind([new FixtureComponent('message_notes', ['message_notes'], [POLICY_MESSAGE_NOTES_STEP => CreateMessageNotesStep::class], ['core'])]);
    $runner = policyRunner($compiled);
    $runner->up('sales', 'message_notes', POLICY_MESSAGE_NOTES_STEP);
    policyEnforceForeignKeys();

    $foreign = collect(Schema::getForeignKeys('sales_message_notes'))->first();
    $primary = collect(Schema::getIndexes('sales_message_notes'))->firstWhere('primary', true);

    expect($foreign['columns'])->toBe(['message_id'])
        ->and($foreign['foreign_table'])->toBe('sales_messages')
        ->and($foreign['foreign_columns'])->toBe(['id'])
        ->and($foreign['on_delete'])->toBe('cascade')
        ->and($primary['columns'])->toBe(['message_id']);

    $id = (string) Str::ulid();
    DB::table('sales_messages')->insert(['id' => $id, 'body' => 'hello']);
    DB::table('sales_message_notes')->insert(['message_id' => $id, 'note' => 'pinned by a companion']);

    expect(DB::table('sales_message_notes')->where('message_id', $id)->value('note'))->toBe('pinned by a companion');

    DB::table('sales_messages')->where('id', $id)->delete();

    expect(DB::table('sales_message_notes')->count())->toBe(0)
        ->and(fn () => DB::table('sales_message_notes')->insert(['message_id' => (string) Str::ulid(), 'note' => 'orphan']))
        ->toThrow(QueryException::class);
});

it('P4: the companion leaves the columns of the table it extends untouched', function (): void {
    $compiled = policyBind([new FixtureComponent('message_notes', ['message_notes'], [POLICY_MESSAGE_NOTES_STEP => CreateMessageNotesStep::class], ['core'])]);
    $runner = policyRunner($compiled);
    $before = Schema::getColumnListing('sales_messages');

    $runner->up('sales', 'message_notes', POLICY_MESSAGE_NOTES_STEP);

    expect(Schema::getColumnListing('sales_messages'))->toBe($before)
        ->and(Schema::getColumnListing('sales_message_notes'))->toBe(['message_id', 'note']);
});
