<?php

declare(strict_types=1);

use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Chatom\Tests\Support\Schema\SchemaDdl;
use Illuminate\Support\Facades\DB;

it('matches the accepted baseline dump including overrides and connection prefixes', function (): void {
    foreach (['baseline_dump' => '', 'baseline_second' => 'x_'] as $name => $prefix) {
        config()->set('database.connections.'.$name, ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => $prefix, 'foreign_key_constraints' => true]);
    }
    $compiled = SchemaDdl::compile([
        new SchemaSpace('default', true, 'baseline_dump', '', IdStrategy::Uuid7, 'chatom'),
        new SchemaSpace('crm', false, 'baseline_dump', '', IdStrategy::Bigint, 'crm_chat', ['attachments' => 'crm_files']),
        new SchemaSpace('forum', false, 'baseline_dump', '', IdStrategy::Uuid7, 'chatom_forum'),
        new SchemaSpace('eu', false, 'baseline_second', 'x_', IdStrategy::Ulid, 'chatom'),
    ]);
    $runner = new SchemaStepRunner($compiled, app('db'));
    foreach ($compiled->plan() as $step) {
        if (! str_contains($step->class, '\\V1\\')) {
            continue;
        }

        $runner->up($step->space, $step->component, $step->step);
    }
    $dump = [];
    foreach (['baseline_dump' => 'testing', 'baseline_second' => 'second'] as $connection => $label) {
        foreach (SchemaDdl::dump(DB::connection($connection)) as $table => $lines) {
            $dump[] = "== {$label}:{$table}";
            array_push($dump, ...$lines);
        }
    }
    $golden = dirname(__DIR__, 2).'/Golden/schema/baseline-sqlite.txt';

    if (getenv('CHATOM_GOLDEN_UPDATE') === '1') {
        file_put_contents($golden, implode("\n", $dump)."\n");
    }
    expect(implode("\n", $dump)."\n")->toBe(file_get_contents($golden));
});
