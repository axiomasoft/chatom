<?php

declare(strict_types=1);

use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Schema\Internal\Services\LiveSchemaWriter;
use Chatom\Schema\Internal\Services\SpaceSchemaFactory;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** @param list<string> $owned @param list<string> $referenceable */
function ruleSchema(string $prefix = 'chatom', array $owned = ['fixture'], array $referenceable = ['fixture', 'channels'], string $component = 'fixture'): SpaceSchema
{
    return SpaceSchemaFactory::make(
        new SchemaSpace('default', true, 'testing', '', IdStrategy::Uuid7, $prefix),
        $component,
        $owned,
        $referenceable,
        new LiveSchemaWriter(DB::connection('testing')),
    );
}

it('rejects a fluent index', function (): void {
    $schema = ruleSchema();

    expect(fn () => $schema->create('fixture', static function (Blueprint $t): void {
        $t->string('a')->index();
    }))->toThrow(LogicException::class, 'uses fluent ->index()');
});

it('rejects an unnamed index', function (): void {
    $schema = ruleSchema();

    expect(fn () => $schema->create('fixture', static function (Blueprint $t): void {
        $t->string('a');
        $t->index(['a']);
    }))->toThrow(LogicException::class, 'must be declared through SpaceSchema::index()');
});

it('rejects a foreign key whose columns lead no index', function (): void {
    $schema = ruleSchema();

    expect(fn () => $schema->create('fixture', static function (Blueprint $t) use ($schema): void {
        $t->string('channel_id');
        $schema->foreign($t, 'channel_id', 'channels', 'x_fk');
    }))->toThrow(LogicException::class, 'lead no index');
});

it('rejects a table the component does not own', function (): void {
    expect(fn () => ruleSchema()->create('messages', static function (Blueprint $t): void {}))
        ->toThrow(LogicException::class, 'SCHEMA_FOREIGN_TABLE [fixture] touches messages owned by no component');
});

it('rejects a foreign key to a table outside the dependencies', function (): void {
    $schema = ruleSchema(component: 'core');

    expect(fn () => $schema->create('fixture', static function (Blueprint $t) use ($schema): void {
        $t->string('vote_id')->nullable();
        $schema->index($t, ['vote_id'], 'vote_idx');
        $schema->foreign($t, 'vote_id', 'poll_votes', 'vote_fk');
    }))->toThrow(LogicException::class, 'SCHEMA_FK_UNDECLARED [core] fixture -> poll_votes: add the owner to dependsOn()');
});

it('rejects a CHECK literal outside the allowed alphabet', function (): void {
    $schema = ruleSchema();

    expect(fn () => $schema->create('fixture', static function (Blueprint $t) use ($schema): void {
        $t->string('state');
        $schema->checkIn($t, 'state', ['A B']);
    }))->toThrow(LogicException::class, 'CHECK literal');
});

it('truncates a long index name to 63 bytes with an 8-hex suffix', function (): void {
    $prefix = str_repeat('p', 55);
    $schema = ruleSchema($prefix);
    $name = null;

    $schema->create('fixture', static function (Blueprint $t) use ($schema, &$name): void {
        $t->string('a');
        $schema->index($t, ['a'], 'a_long_suffix_idx');
        $name = collect($t->getCommands())->first(static fn ($c): bool => $c->name === 'index')->index;
    });

    expect(strlen($name))->toBe(63)
        ->and($name)->toMatch('/_[0-9a-f]{8}$/')
        ->and(Schema::connection('testing')->hasTable("{$prefix}_fixture"))->toBeTrue();
});
