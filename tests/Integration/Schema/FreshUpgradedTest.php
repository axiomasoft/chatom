<?php

declare(strict_types=1);

use Chatom\Attachments\Internal\Schema\AttachmentsSchemaComponent;
use Chatom\Forum\Internal\Schema\ForumSchemaComponent;
use Chatom\Poll\Internal\Schema\PollSchemaComponent;
use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Schema\Internal\Components\AuditSchemaComponent;
use Chatom\Schema\Internal\Components\CoreSchemaComponent;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Services\ConnectionIdentity;
use Chatom\Schema\Internal\Services\SchemaCompiler;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Support\Schema\SchemaDump;
use Chatom\Webhooks\Internal\Schema\WebhooksSchemaComponent;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    SchemaDump::dropPrefixed(DB::connection('testing'), 'fu');
});

afterEach(function (): void {
    SchemaDump::dropPrefixed(DB::connection('testing'), 'fu');
});

/** @param  list<SchemaComponent>  $components */
function freshUpgradedCompile(array $components): CompiledSchema
{
    $config = config('database.connections.testing');

    return (new SchemaCompiler)->compile($components, [
        new SchemaSpace('fu', false, 'testing', '', IdStrategy::Uuid7, 'fu'),
        new SchemaSpace('forum', false, 'testing', '', IdStrategy::Uuid7, 'fu_forum'),
    ], ['testing' => ConnectionIdentity::of('testing', $config)]);
}

/** @param  list<string>  $applied  migration names already run; filled with the ones this call runs */
function freshUpgradedMigrate(CompiledSchema $schema, array &$applied): void
{
    $runner = new SchemaStepRunner($schema, app('db'));

    foreach ($schema->plan() as $step) {
        if (in_array($step->migration, $applied, true)) {
            continue;
        }

        $runner->up($step->space, $step->component, $step->step);
        $applied[] = $step->migration;
    }
}

it('gives the same schema when everything is installed at once and when components are added later', function (): void {
    $connection = DB::connection('testing');
    $all = [new CoreSchemaComponent, new AuditSchemaComponent, new AttachmentsSchemaComponent, new WebhooksSchemaComponent, new PollSchemaComponent, new ForumSchemaComponent('forum')];

    $applied = [];
    freshUpgradedMigrate(freshUpgradedCompile($all), $applied);
    $fresh = SchemaDump::normalize($connection, 'fu');
    $freshCount = count($applied);
    SchemaDump::dropPrefixed($connection, 'fu');

    // core → migrate → add the components → sync (recompile) → migrate
    $applied = [];
    freshUpgradedMigrate(freshUpgradedCompile([new CoreSchemaComponent, new AuditSchemaComponent]), $applied);
    $coreOnly = count($applied);
    freshUpgradedMigrate(freshUpgradedCompile($all), $applied);
    $upgraded = SchemaDump::normalize($connection, 'fu');

    expect($coreOnly)->toBeLessThan($freshCount)
        ->and(count($applied))->toBe($freshCount)
        ->and($fresh)->toContain('== fu_messages')->and($fresh)->toContain('== fu_forum_topics')
        ->and($upgraded)->toBe($fresh);
    preg_match_all('/^== (\S+)/m', $fresh, $freshTables);
    preg_match_all('/^== (\S+)/m', $upgraded, $upgradedTables);
    ConformanceProofControl::verify('tests/Integration/Schema/FreshUpgradedTest.php::gives the same schema when everything is installed at once and when components are added later', 'schema-fresh-upgraded/v1', [
        'fresh_steps' => $freshCount, 'core_only_steps' => $coreOnly, 'upgraded_steps' => count($applied),
        'fresh_tables' => $freshTables[1], 'upgraded_tables' => $upgradedTables[1], 'dumps_identical' => $upgraded === $fresh,
        'outcome' => 'accepted', 'diagnostic' => '',
    ], $this->dataName() === '' ? null : $this->dataName());
});
