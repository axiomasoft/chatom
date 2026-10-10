<?php

declare(strict_types=1);

use Chatom\Schema\Internal\Services\SchemaNames;
use Chatom\Tests\Fixtures\Schema\Populated\PopulatedBaseline;
use Chatom\Tests\Support\Schema\InstalledInventory;
use Illuminate\Support\Facades\DB;

/**
 * O1.3 / D13: the installed components and steps of every space are read back from the migration journal by the
 * frozen wrapper grammar. The component ids come from the frozen identities, not from the component code.
 */
beforeEach(function (): void {
    $this->baseline = new PopulatedBaseline($this->app);
    $this->compiled = $this->baseline->install();
    $this->identities = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/Identities/resources.json'), true, flags: JSON_THROW_ON_ERROR)['vocabularies']['schema_components']['frozen'];
});

afterEach(function (): void {
    $this->baseline->tearDown();
});

it('reads the installed components and steps of every space from the journal', function (): void {
    $slugs = array_map(SchemaNames::spaceSlug(...), array_keys($this->compiled->spaces));
    $inventory = new InstalledInventory($slugs, array_keys($this->identities));

    $expected = [];
    foreach ($this->compiled->plan() as $step) {
        $expected[SchemaNames::spaceSlug($step->space)][$step->component][] = $step->step;
    }
    foreach (PopulatedBaseline::RETIRED_JOURNAL as $migration) {
        ['space' => $space, 'component' => $component, 'step' => $step] = $inventory->parse($migration);
        $expected[$space][$component][] = $step;
    }
    ksort($expected);
    foreach ($expected as &$components) {
        ksort($components);
        foreach ($components as &$steps) {
            sort($steps);
        }
    }
    unset($components, $steps);

    expect($inventory->read(DB::table('migrations')->pluck('migration')->all()))->toBe($expected)
        ->and(array_keys($expected))->toEqualCanonicalizing(['crm', 'default', 'forum']);
});

it('recognises each retired step of the journal as retired by its component', function (): void {
    $inventory = new InstalledInventory(['default'], array_keys($this->identities));
    $retired = [];

    foreach (PopulatedBaseline::RETIRED_JOURNAL as $migration) {
        ['component' => $component, 'step' => $step] = $inventory->parse($migration);
        $retired[$component] = in_array($step, $this->identities[$component]['retired'], true);
    }

    expect($retired)->toBe(['core' => true, 'poll' => true, 'webhooks' => true]);
});

it('refuses a journal row that has more than one reading', function (): void {
    $inventory = new InstalledInventory(['default'], ['web', 'web_hooks']);

    expect(fn () => $inventory->parse('2026_10_01_000201_chatom_default_web_hooks_create_endpoints'))
        ->toThrow(InvalidArgumentException::class, '2 readings')
        ->and(fn () => $inventory->parse('2026_10_01_000201_chatom_crm_web_create_endpoints'))
        ->toThrow(InvalidArgumentException::class, '0 readings');
});
