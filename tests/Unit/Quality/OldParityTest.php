<?php

declare(strict_types=1);

use ChatomTooling\Quality\OldParity;
use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 3).'/scripts/quality/old-parity.php';

/**
 * The synthetic fixture holds a reference tree (`old/demo`, `baseline/...`); every test builds the current tree as an
 * unchanged move of it in a scratch directory, applies one loss and expects the checker to report it as MISSING.
 */
beforeEach(function (): void {
    $this->root = sys_get_temp_dir().'/chatom-old-parity-'.bin2hex(random_bytes(6));
    $fixture = dirname(__DIR__, 2).'/Fixtures/Quality/old-parity/synthetic';
    $files = new Filesystem;
    $files->copyDirectory($fixture, $this->root);
    $files->copyDirectory($fixture.'/old/demo', $this->root.'/packages/demo');
    $files->copyDirectory($fixture.'/baseline/packages/core', $this->root.'/packages/core');
    $files->copyDirectory($fixture.'/baseline/tests', $this->root.'/tests');
    $files->copyDirectory($fixture.'/baseline/docs', $this->root.'/docs');
});

afterEach(function (): void {
    new Filesystem()->deleteDirectory($this->root);
});

/** @return array<string, mixed> */
function oldParityRun(string $root): array
{
    return new OldParity($root, [
        'baseline' => $root.'/baseline',
        'ledger' => $root.'/ledger.json',
        'target_map' => $root.'/target-map.json',
        'transition_map' => $root.'/transition-map.json',
        'signatures' => $root.'/signatures.json',
    ])->run();
}

/** @return list<string> "kind old_ref" of every MISSING row */
function oldParityMissing(string $root): array
{
    $rows = array_filter(oldParityRun($root)['rows'], static fn (array $row): bool => $row['status'] === 'MISSING');

    return array_values(array_map(static fn (array $row): string => $row['kind'].' '.$row['old_ref'], $rows));
}

function oldParityEdit(string $file, string $search, string $replace): void
{
    $source = (string) file_get_contents($file);
    expect($source)->toContain($search);
    file_put_contents($file, str_replace($search, $replace, $source));
}

/** @param callable(array<string, mixed>): array<string, mixed> $change */
function oldParityLedger(string $root, callable $change): void
{
    $path = $root.'/ledger.json';
    file_put_contents($path, json_encode($change(json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR)), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
}

it('accounts for every reference item of an unchanged move and covers every criterion', function (): void {
    $report = oldParityRun($this->root);
    $kinds = array_values(array_unique(array_column($report['rows'], 'kind')));
    sort($kinds);

    expect($report['summary']['status']['MISSING'])->toBe(0)
        ->and($kinds)->toBe(['command', 'config', 'config-schema', 'contract', 'doc-heading', 'doc-page', 'event', 'feature', 'function', 'js-export', 'member', 'migration', 'plugin-id', 'publish-tag', 'route', 'table', 'test', 'type'])
        ->and(array_column($report['rows'], 'old_ref'))->toContain(
            'Acme\\Demo\\Widget::methods.make make(string $kind = \'basic\', ?int $size = null): self',
            'Acme\\Demo\\Testing\\BaseCheck::methods.fixture protected fixture(string $name): string',
            'acmeHelper(string $name = \'demo\'): string',
            'tests/Feature/WidgetCheck.php::makes a widget of the requested kind',
            '@acme/demo label',
            'GET widgets => widgets.index',
            'column:widgets.name => string',
        )
        ->and($report['references']['old']['files'])->toBeGreaterThan(10)
        ->and(OldParity::markdown($report))->toContain('| old/demo |');
});

it('reports a lost type and does not compare its members against anything', function (): void {
    unlink($this->root.'/packages/demo/src/Widget.php');

    expect(oldParityMissing($this->root))->toContain('type Acme\\Demo\\Widget')
        ->and(array_filter(oldParityMissing($this->root), static fn (string $row): bool => str_starts_with($row, 'member Acme\\Demo\\Widget::')))->toBe([]);
});

it('reports a removed method, a changed default and a changed property type', function (string $search, string $replace, string $member): void {
    oldParityEdit($this->root.'/packages/demo/src/Widget.php', $search, $replace);

    expect(implode("\n", oldParityMissing($this->root)))->toContain('member Acme\\Demo\\Widget::'.$member);
})->with([
    'removed method' => ['public static function defaults(): array', 'private static function defaults(): array', 'methods.defaults'],
    'changed default' => ["string \$kind = 'basic'", "string \$kind = 'plain'", 'methods.make'],
    'changed property type' => ['public readonly string $name', 'public readonly int|string $name', 'properties.name'],
    'changed constant' => ['VERSION = 1', 'VERSION = 2', 'constants.VERSION'],
    'promoted property made private' => ['public readonly string $name', 'private readonly string $name', 'properties.name'],
]);

it('treats an added member as an extension but reports a removed case and a lost protected member', function (): void {
    oldParityEdit($this->root.'/packages/demo/src/Widget.php', 'public const int VERSION = 1;', 'public const int VERSION = 1; public const int ADDED = 2;');
    expect(oldParityMissing($this->root))->toBe([]);

    oldParityEdit($this->root.'/packages/demo/src/Enums/DemoEvent.php', "case Made = 'widget.made';", "case Built = 'widget.made';");
    oldParityEdit($this->root.'/packages/demo/src/Testing/BaseCheck.php', 'protected function fixture(string $name): string', 'protected function fixture(string $name, int $count): string');

    expect(implode("\n", oldParityMissing($this->root)))->toContain('member Acme\\Demo\\Enums\\DemoEvent::cases.Made')
        ->toContain('member Acme\\Demo\\Testing\\BaseCheck::methods.fixture');
});

it('reports a changed global helper signature and a removed helper', function (): void {
    oldParityEdit($this->root.'/tests/Support/Helpers.php', "string \$name = 'demo'", 'string $name');
    expect(oldParityMissing($this->root))->toBe(["function acmeHelper(string \$name = 'demo'): string"]);

    file_put_contents($this->root.'/tests/Support/Helpers.php', "<?php\n");
    expect(oldParityMissing($this->root))->toBe(["function acmeHelper(string \$name = 'demo'): string"]);
});

it('reports a test whose name is gone from the current tree', function (): void {
    oldParityEdit($this->root.'/packages/demo/tests/Feature/WidgetCheck.php', 'runs the demo command', 'runs a demo command');

    expect(oldParityMissing($this->root))->toContain('test tests/Feature/WidgetCheck.php::runs the demo command');
});

it('accepts a reviewed test equivalent only when it names an existing current test and a concrete basis', function (): void {
    oldParityEdit($this->root.'/packages/core/tests/Unit/KernelCheck.php', 'boots the kernel once', 'boots the kernel a single time');
    $equivalent = static fn (string $name, string $basis): Closure => static fn (array $ledger): array => [...$ledger, 'tests' => [[
        'source' => 'baseline', 'package' => 'core', 'name' => 'boots the kernel once', 'status' => 'renamed',
        'evidence' => [['file' => 'packages/core/tests/Unit/KernelCheck.php', 'name' => $name]], 'basis' => $basis,
    ]], 'features' => [[...$ledger['features'][0]], [...$ledger['features'][1]], [...$ledger['features'][2], 'tests' => [['file' => 'packages/core/tests/Unit/KernelCheck.php', 'name' => 'boots the kernel a single time']]]]];

    oldParityLedger($this->root, $equivalent('boots the kernel a single time', 'D1: the kernel test was renamed with the same assertion'));
    expect(oldParityMissing($this->root))->toBe([]);

    oldParityLedger($this->root, $equivalent('boots the kernel a single time', 'obsolete, no longer needed'));
    expect(oldParityMissing($this->root))->toContain('test tests/Unit/KernelCheck.php::boots the kernel once');

    oldParityLedger($this->root, $equivalent('a test that does not exist', 'D1: the kernel test was renamed with the same assertion'));
    expect(oldParityMissing($this->root))->toContain('test tests/Unit/KernelCheck.php::boots the kernel once');
});

it('reports a lost command, route name, config key, plugin id, publish tag, event, table column and migration', function (string $file, string $search, string $replace, string $row): void {
    oldParityEdit($this->root.'/packages/demo/'.$file, $search, $replace);

    expect(implode("\n", oldParityMissing($this->root)))->toContain($row);
})->with([
    'command' => ['src/Console/RunCommand.php', 'acme:demo:run', 'acme:demo:go', 'command acme:demo:run'],
    'route name' => ['routes/api.php', "->name('widgets.index')", "->name('widgets.list')", 'route GET widgets => widgets.index'],
    'config key' => ['config/acme-demo.php', "'max' => 5,", "'maximum' => 5,", 'config acme-demo.limits.max'],
    'plugin id' => ['src/DemoPlugin.php', "'acme.demo'", "'acme.widgets'", 'plugin-id acme.demo'],
    'publish tag' => ['src/DemoServiceProvider.php', "'acme-demo-config'", "'acme-config'", 'publish-tag acme-demo-config'],
    'event' => ['src/Enums/DemoEvent.php', "'widget.made'", "'widget.created'", 'event widget.made'],
    'column' => ['src/Schema/CreateWidgets.php', "\$table->string('name', 64);", "\$table->string('title', 64);", 'table column:widgets.name'],
]);

it('reports a removed migration, contract property, enum value and JS export', function (): void {
    unlink($this->root.'/packages/demo/database/migrations/2026_01_01_000001_acme_demo_create_widgets.php');
    oldParityEdit($this->root.'/packages/demo/resources/contracts/openapi.json', '"enum": ["on", "off"]', '"enum": ["on"]');
    oldParityEdit($this->root.'/packages/demo/resources/contracts/config-schema.json', '"default": 5', '"default": 6');
    oldParityEdit($this->root.'/packages/demo/js/index.ts', "export { widgetLabel as label } from './label';", '');
    oldParityEdit($this->root.'/packages/demo/resources/contracts/openapi.json', '"version": "0.9.0"', '"version": "1.0.0"');
    $missing = implode("\n", oldParityMissing($this->root));

    expect($missing)->toContain('migration 2026_01_01_000001_acme_demo_create_widgets.php')
        ->toContain('contract openapi.json /paths/~1widgets/get/responses/200/content/application~1json/schema/properties/state/enum="off"')
        ->toContain('contract config-schema.json /keys[acme-demo.limits.max]/default=5')
        ->toContain('js-export @acme/demo label')
        ->not->toContain('contract openapi.json /info/version');
});

it('reports a lost documentation page and README section', function (): void {
    unlink($this->root.'/docs/guide.md');
    oldParityEdit($this->root.'/packages/demo/README.md', '## Installation', '## Setup');
    $missing = oldParityMissing($this->root);

    expect($missing)->toContain('doc-page docs/guide.md')
        ->toContain('doc-heading docs/guide.md # Booting the kernel')
        ->toContain('doc-heading README.md # Installation');
});

it('requires every capability to link an existing current test with the recorded assertion', function (): void {
    oldParityLedger($this->root, static fn (array $ledger): array => [...$ledger, 'features' => array_slice($ledger['features'], 1)]);
    expect(oldParityMissing($this->root))->toBe(['feature old:demo:docs/index.md:7 heading Widgets']);

    oldParityLedger($this->root, static fn (array $ledger): array => [...$ledger, 'features' => [
        ['ids' => ['old:demo:docs/index.md:7'], 'text' => 'heading Widgets', 'tests' => [['file' => 'packages/demo/tests/Feature/WidgetCheck.php', 'name' => 'a vanished test']], 'assertion' => 'makes a widget of the given kind'],
        ...$ledger['features'],
    ]]);
    expect(oldParityMissing($this->root))->toContain('feature old:demo:docs/index.md:7 heading Widgets');

    oldParityEdit($this->root.'/old/demo/docs/index.md', '## Widgets', '## Gadgets');
    $missing = oldParityMissing($this->root);
    expect($missing)->toContain('feature old:demo:docs/index.md:7 heading Gadgets');
});

it('retires an internal type only on a concrete basis and a public type only with a transition retire row', function (): void {
    unlink($this->root.'/packages/demo/src/Internal/Counter.php');
    $retire = static fn (array $bases): Closure => static fn (array $ledger): array => [...$ledger, 'types' => array_map(
        static fn (string $type, string $basis): array => ['old' => $type, 'status' => 'retired', 'basis' => $basis], array_keys($bases), $bases,
    )];

    oldParityLedger($this->root, $retire(['Acme\\Demo\\Internal\\Counter' => 'obsolete']));
    expect(oldParityMissing($this->root))->toContain('type Acme\\Demo\\Internal\\Counter');

    oldParityLedger($this->root, $retire(['Acme\\Demo\\Internal\\Counter' => 'D7: the counter folds into the widget service']));
    expect(oldParityMissing($this->root))->toBe([]);

    unlink($this->root.'/packages/demo/src/Widget.php');
    oldParityLedger($this->root, $retire(['Acme\\Demo\\Internal\\Counter' => 'D7: the counter folds into the widget service', 'Acme\\Demo\\Widget' => 'D7: the widget folds into the counter service']));
    expect(oldParityMissing($this->root))->toBe(['type Acme\\Demo\\Widget']);

    $transition = json_decode((string) file_get_contents($this->root.'/transition-map.json'), true);
    $transition['types'][] = ['action' => 'retire', 'baseline' => 'Acme\\Demo\\Widget', 'basis' => 'D7'];
    file_put_contents($this->root.'/transition-map.json', json_encode($transition));
    expect(oldParityMissing($this->root))->toBe([]);
});

it('accepts a changed internal signature only through an exact reviewed mapping', function (): void {
    oldParityEdit($this->root.'/packages/demo/src/Internal/Counter.php', 'public function next(int $step): int', 'public function next(int $step, int $times = 1): int');
    $map = static fn (string $new): Closure => static fn (array $ledger): array => [...$ledger, 'members' => [[
        'type' => 'Acme\\Demo\\Internal\\Counter', 'member' => 'methods.next', 'old' => 'next(int $step): int', 'new' => $new, 'basis' => 'D7: repeat count for batched increments',
    ]]];

    expect(oldParityMissing($this->root))->toBe(['member Acme\\Demo\\Internal\\Counter::methods.next next(int $step): int']);

    oldParityLedger($this->root, $map('next(int $step, int $times = 1): int'));
    expect(oldParityMissing($this->root))->toBe([]);

    oldParityLedger($this->root, $map('next(int $step, int $times = 2): int'));
    expect(oldParityMissing($this->root))->toContain('member Acme\\Demo\\Internal\\Counter::methods.next next(int $step): int');
});

it('refuses a public member change that no transition row approves', function (): void {
    oldParityEdit($this->root.'/packages/demo/src/Widget.php', '?int $size = null', '?int $size = 1');
    oldParityLedger($this->root, static fn (array $ledger): array => [...$ledger, 'members' => [[
        'type' => 'Acme\\Demo\\Widget', 'member' => 'methods.make', 'old' => "make(string \$kind = 'basic', ?int \$size = null): self",
        'new' => "make(string \$kind = 'basic', ?int \$size = 1): self", 'basis' => 'D7: a default size',
    ]]]);

    expect(oldParityMissing($this->root))->toContain("member Acme\\Demo\\Widget::methods.make make(string \$kind = 'basic', ?int \$size = null): self");
});

it('reports a stale ledger entry that matches no reference item', function (): void {
    oldParityLedger($this->root, static fn (array $ledger): array => [...$ledger, 'types' => [['old' => 'Acme\\Demo\\Never', 'status' => 'retired', 'basis' => 'D7: a type that never existed']]]);

    expect(implode("\n", oldParityMissing($this->root)))->toContain('ledger types#0');
});

it('fails the command line check on a MISSING row and writes both reports', function (): void {
    $script = dirname(__DIR__, 3).'/scripts/quality/old-parity.php';
    $arguments = [PHP_BINARY, $script, '--check', '--root', $this->root, '--baseline', $this->root.'/baseline', '--ledger', $this->root.'/ledger.json', '--target-map', $this->root.'/target-map.json', '--transition-map', $this->root.'/transition-map.json', '--signatures', $this->root.'/signatures.json', '--out', $this->root.'/out/old-parity.json'];
    $clean = new Process($arguments);
    $clean->run();

    expect($clean->getExitCode())->toBe(0)
        ->and(json_decode((string) file_get_contents($this->root.'/out/old-parity.json'), true)['summary']['status']['MISSING'])->toBe(0)
        ->and((string) file_get_contents($this->root.'/out/old-parity-report.md'))->toContain('| old/demo |');

    unlink($this->root.'/packages/demo/src/Console/RunCommand.php');
    $broken = new Process($arguments);
    $broken->run();

    expect($broken->getExitCode())->toBe(1)
        ->and($broken->getErrorOutput())->toContain('MISSING old/demo command acme:demo:run');
});

it('reads no plan storage at runtime', function (): void {
    $source = (string) file_get_contents(dirname(__DIR__, 3).'/scripts/quality/old-parity.php');

    expect($source)->not->toContain('plan'.'s/')->not->toContain('knowledge/');
});
