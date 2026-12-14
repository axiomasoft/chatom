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

function oldParityCheck(string $root): Process
{
    $process = new Process([PHP_BINARY, dirname(__DIR__, 3).'/scripts/quality/old-parity.php', '--check', '--root', $root, '--baseline', $root.'/baseline', '--ledger', $root.'/ledger.json', '--target-map', $root.'/target-map.json', '--transition-map', $root.'/transition-map.json', '--signatures', $root.'/signatures.json', '--out', $root.'/out/old-parity.json']);
    $process->run();

    return $process;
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

it('records the content hash of each reference by the formula of its acceptance check', function (): void {
    $report = oldParityRun($this->root);

    if ($report['references']['old']['collation'] !== 'en_US.UTF-8') {
        $this->markTestSkipped('The en_US.UTF-8 locale the acceptance formula sorts by is not installed.');
    }
    $root = $this->root;
    $formula = static fn (string $command): string => trim(Process::fromShellCommandline($command.' -type f -print0 | LC_ALL=en_US.UTF-8 sort -z | xargs -0 sha256sum | sha256sum | cut -c1-64', $root)->mustRun()->getOutput());
    $old = $formula('find old');

    expect($report['references']['old']['sha256'])->toBe($old)
        ->and($report['references']['baseline']['sha256'])->toBe($formula('cd baseline && find .'))
        ->and(OldParity::markdown($report))->toContain('content sha256 `'.$old.'` (en_US.UTF-8 order)');

    file_put_contents($this->root.'/old/demo/README.md', "\n", FILE_APPEND);

    expect(oldParityRun($this->root)['references']['old']['sha256'])->not->toBe($old);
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
    ]], 'features' => array_replace($ledger['features'], [2 => [...$ledger['features'][2], 'tests' => [['file' => 'packages/core/tests/Unit/KernelCheck.php', 'name' => 'boots the kernel a single time']]]])];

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

it('extracts list items, bold rules and named commands but no navigation or host command', function (): void {
    $features = array_values(array_map(
        static fn (array $row): string => $row['old_ref'],
        array_filter(oldParityRun($this->root)['rows'], static fn (array $row): bool => $row['kind'] === 'feature' && $row['source'] === 'old'),
    ));

    expect($features)->toBe([
        'old:demo:docs/index.md:11 row command | `acme:demo:run`',
        'old:demo:docs/index.md:13 item A widget keeps the kind it was made with.',
        'old:demo:docs/index.md:16 rule **No widget changes its name after it is made.** The name is read-only.',
        'old:demo:docs/index.md:18#vendor:publish--tag=acme-demo-config command vendor:publish --tag=acme-demo-config — Publish the configuration with `php artisan vendor:publish --tag=acme-demo-config`; run `php artisan queue:work` for queued widgets.',
        'old:demo:docs/index.md:7 heading Widgets',
    ]);
});

it('reports an undocumented capability bullet, rule, wrapped line and named command as MISSING', function (string $file, string $search, string $replace, string $row): void {
    oldParityEdit($this->root.'/old/demo/'.$file, $search, $replace);

    expect(oldParityMissing($this->root))->toContain($row);
})->with([
    'bullet' => ['docs/index.md', "- [Guide](/guide)\n", "- [Guide](/guide)\n- Reject forged cross-tenant accesses.\n", 'feature old:demo:docs/index.md:15 item Reject forged cross-tenant accesses.'],
    'numbered item' => ['docs/index.md', "- [Guide](/guide)\n", "- [Guide](/guide)\n\n1. Widgets are listed newest first.\n", 'feature old:demo:docs/index.md:16 item Widgets are listed newest first.'],
    'nested item' => ['docs/index.md', "- A widget keeps the kind it was made with.\n", "- A widget keeps the kind it was made with.\n  - A round widget stays round.\n", 'feature old:demo:docs/index.md:14 item A round widget stays round.'],
    'wrapped line' => ['docs/index.md', "- A widget keeps the kind it was made with.\n", "- A widget keeps the kind it was made with\n  unless an owner changes it.\n", 'feature old:demo:docs/index.md:13 item A widget keeps the kind it was made with unless an owner changes it.'],
    'bold rule' => ['docs/index.md', "## See also\n", "**Widgets never cross tenants.** A lookup in another tenant finds nothing.\n\n## See also\n", 'feature old:demo:docs/index.md:20 rule **Widgets never cross tenants.** A lookup in another tenant finds nothing.'],
    'inline command' => ['docs/index.md', 'run `php artisan queue:work`', 'audit with `php artisan acme:demo:audited` and run `php artisan queue:work`', 'feature old:demo:docs/index.md:18#acme:demo:audited command acme:demo:audited — Publish the configuration with `php artisan vendor:publish --tag=acme-demo-config`; audit with `php artisan acme:demo:audited` and run `php artisan queue:work` for queued widgets.'],
    'fenced command' => ['README.md', "composer require acme/demo\n", "composer require acme/demo\nphp artisan acme:demo:run\n", 'feature old:demo:README.md:9 command acme:demo:run'],
    'publish tag' => ['docs/index.md', '--tag=acme-demo-config', '--tag=acme-demo-views', 'feature old:demo:docs/index.md:18#vendor:publish--tag=acme-demo-views command vendor:publish --tag=acme-demo-views — Publish the configuration with `php artisan vendor:publish --tag=acme-demo-views`; run `php artisan queue:work` for queued widgets.'],
    'constraint beside a command' => ['docs/index.md', 'for queued widgets.', 'for queued widgets, never more than once a minute.', 'feature old:demo:docs/index.md:18#vendor:publish--tag=acme-demo-config command vendor:publish --tag=acme-demo-config — Publish the configuration with `php artisan vendor:publish --tag=acme-demo-config`; run `php artisan queue:work` for queued widgets, never more than once a minute.'],
]);

it('reads a bold label that introduces a list as no rule of its own', function (): void {
    oldParityEdit($this->root.'/old/demo/docs/index.md', "## See also\n", "**Widgets never cross tenants:**\n\n- Lookups stay in their tenant.\n\n## See also\n");

    expect(oldParityMissing($this->root))->toBe(['feature old:demo:docs/index.md:22 item Lookups stay in their tenant.']);
});

it('reads a wrapped line that starts with bold text as prose, not as a rule', function (): void {
    oldParityEdit($this->root.'/old/demo/docs/index.md', "## See also\n", "Widgets are listed by\n**kind** first and then by name.\n\n## See also\n");

    expect(oldParityMissing($this->root))->toBe([]);
});

it('refuses a capability proof whose assertion admits a gap', function (string $assertion): void {
    oldParityLedger($this->root, static function (array $ledger) use ($assertion): array {
        $ledger['features'][3]['assertion'] = $assertion;

        return $ledger;
    });

    expect(oldParityMissing($this->root))->toBe(['feature old:demo:docs/index.md:13 item A widget keeps the kind it was made with.']);
})->with([
    'partial marker' => ['makes a widget of the given kind; PARTIAL: reloading is not covered'],
    'not asserted' => ['makes a widget of the given kind; the kind after a reload is not asserted'],
]);

it('keeps a reviewed capability gap MISSING with the unproven part', function (): void {
    oldParityLedger($this->root, static function (array $ledger): array {
        $ledger['features'][3] = [...$ledger['features'][3], 'status' => 'gap', 'gap' => 'reloading a widget is asserted by no test'];

        return $ledger;
    });
    $rows = array_values(array_filter(oldParityRun($this->root)['rows'], static fn (array $row): bool => $row['status'] === 'MISSING'));

    expect(array_column($rows, 'basis'))->toBe(['unproven: reloading a widget is asserted by no test']);
});

it('accepts a documentation divergence only with an existing reference implementation line', function (string $reference, string $status): void {
    oldParityLedger($this->root, static function (array $ledger) use ($reference): array {
        $ledger['features'][3]['divergence'] = ['reference' => $reference, 'note' => 'the reference Widget never changed the kind either'];

        return $ledger;
    });
    $row = array_values(array_filter(oldParityRun($this->root)['rows'], static fn (array $row): bool => str_starts_with($row['old_ref'], 'old:demo:docs/index.md:13 ')))[0];

    expect($row['status'])->toBe($status);

    if ($status === 'same') {
        expect($row['basis'])->toContain('DOC-DIVERGENCE: the reference Widget never changed the kind either (reference old/demo/src/Widget.php:1: <?php)');
    }
})->with([
    'existing line' => ['old/demo/src/Widget.php:1', 'same'],
    'line past the end' => ['old/demo/src/Widget.php:9999', 'MISSING'],
    'missing file' => ['old/demo/src/Gadget.php:1', 'MISSING'],
    'outside the references' => ['packages/demo/src/Widget.php:1', 'MISSING'],
    'path escape' => ['old/../scripts/quality/old-parity.php:1', 'MISSING'],
]);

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
    $cleanReport = json_decode((string) file_get_contents($this->root.'/out/old-parity.json'), true, flags: JSON_THROW_ON_ERROR);

    if ($cleanReport['references']['old']['collation'] === 'en_US.UTF-8') {
        expect($clean->getExitCode())->toBe(0);
    }

    expect($cleanReport['summary']['status']['MISSING'])->toBe(0)
        ->and((string) file_get_contents($this->root.'/out/old-parity-report.md'))->toContain('| old/demo |');

    unlink($this->root.'/packages/demo/src/Console/RunCommand.php');
    $broken = new Process($arguments);
    $broken->run();

    expect($broken->getExitCode())->toBe(1)
        ->and($broken->getErrorOutput())->toContain('MISSING old/demo command acme:demo:run');
});

it('refuses a partial or changed reference even when every remaining item matches', function (string $file, bool $remove, string $source): void {
    if ($remove) {
        unlink($this->root.'/'.$file);
    } else {
        file_put_contents($this->root.'/'.$file, "\n// reference content changed\n", FILE_APPEND);
    }
    $process = oldParityCheck($this->root);
    $report = json_decode((string) file_get_contents($this->root.'/out/old-parity.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($report['summary']['status']['MISSING'])->toBe(0)
        ->and($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain('REFERENCE '.$source)
        ->and($report['reference_integrity'][$source]['matches'])->toBeFalse();
})->with([
    'partial old' => ['old/demo/tests/Feature/WidgetCheck.php', true, 'old'],
    'changed old' => ['old/demo/tests/Feature/WidgetCheck.php', false, 'old'],
    'partial baseline' => ['baseline/tests/Support/Helpers.php', true, 'baseline'],
    'changed baseline' => ['baseline/tests/Support/Helpers.php', false, 'baseline'],
]);

it('refuses a check without reviewed reference pins', function (): void {
    oldParityLedger($this->root, static function (array $ledger): array {
        unset($ledger['reference_pins']);

        return $ledger;
    });
    $process = oldParityCheck($this->root);

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain('REFERENCE old')->toContain('REFERENCE baseline');
});

it('labels a claimed locale with bytewise collation as bytes', function (): void {
    $probe = <<<'PHP'
<?php
namespace ChatomTooling\Quality {
    function setlocale(int $category, string ...$locales): string|false { return 'en_US.UTF-8'; }
    function strcoll(string $left, string $right): int { return strcmp($left, $right); }
}
namespace {
    require $argv[1].'/vendor/autoload.php';
    require $argv[1].'/scripts/quality/old-parity.php';
    $root = $argv[2];
    $report = (new \ChatomTooling\Quality\OldParity($root, [
        'baseline' => $root.'/baseline', 'ledger' => $root.'/ledger.json',
        'target_map' => $root.'/target-map.json', 'transition_map' => $root.'/transition-map.json',
        'signatures' => $root.'/signatures.json',
    ]))->run();
    echo json_encode($report['references'], JSON_THROW_ON_ERROR);
}
PHP;
    file_put_contents($this->root.'/collation.php', $probe);
    $process = new Process([PHP_BINARY, $this->root.'/collation.php', dirname(__DIR__, 3), $this->root]);
    $process->mustRun();
    $references = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

    expect($references['old']['collation'])->toBe('bytes')
        ->and($references['baseline']['collation'])->toBe('bytes');
});

it('accepts a global helper mapping only with exact signatures and a concrete basis', function (): void {
    oldParityEdit($this->root.'/tests/Support/Helpers.php', "string \$name = 'demo'", 'string $name');
    $before = "acmeHelper(string \$name = 'demo'): string";
    $after = 'acmeHelper(string $name): string';
    $map = static fn (string $old, string $new, string $basis): Closure => static fn (array $ledger): array => [...$ledger, 'functions' => [[
        'name' => 'acmeHelper', 'old' => $old, 'new' => $new, 'basis' => $basis,
    ]]];

    oldParityLedger($this->root, $map($before, $after, 'D7: the unshipped helper now requires an explicit name'));
    expect(oldParityMissing($this->root))->toBe([]);

    foreach ([[$after, $after, 'D7: wrong old signature'], [$before, $before, 'D7: wrong new signature'], [$before, $after, 'obsolete']] as [$old, $new, $basis]) {
        oldParityLedger($this->root, $map($old, $new, $basis));
        expect(oldParityMissing($this->root))->toContain('function '.$before);
    }
});

it('does not let the helper ledger override a registered testing boundary', function (): void {
    oldParityEdit($this->root.'/tests/Support/Helpers.php', "string \$name = 'demo'", 'string $name');
    $before = "acmeHelper(string \$name = 'demo'): string";
    file_put_contents($this->root.'/signatures.json', json_encode([
        'schema' => 'chatom.testing-boundary-signatures/1', 'basis' => 'D33 synthetic',
        'changes' => [['symbol' => 'acmeHelper', 'before' => $before, 'after' => "acmeHelper(string \$name = 'approved'): string"]],
    ], JSON_THROW_ON_ERROR));
    oldParityLedger($this->root, static fn (array $ledger): array => [...$ledger, 'functions' => [[
        'name' => 'acmeHelper', 'old' => $before, 'new' => 'acmeHelper(string $name): string',
        'basis' => 'D7: a conflicting helper mapping must not override the approved boundary',
    ]]]);

    expect(oldParityMissing($this->root))->toContain('function '.$before);
});

it('covers prose through its section and states the limits of machine extraction', function (string $prose): void {
    file_put_contents($this->root.'/old/demo/docs/index.md', "\n## Durability rules\n\n".$prose."\n", FILE_APPEND);
    file_put_contents($this->root.'/packages/demo/docs/index.md', "\n## Durability rules\n\n".$prose."\n", FILE_APPEND);
    $report = oldParityRun($this->root);
    $missing = array_values(array_filter($report['rows'], static fn (array $row): bool => $row['status'] === 'MISSING'));

    expect($missing)->toHaveCount(1)
        ->and($missing[0]['old_ref'])->toContain('heading Durability rules')
        ->and($report['capability_scope']['section_review'])->toContain('plain prose', 'admonitions', 'blockquotes', 'non-command code examples')
        ->and(OldParity::markdown($report))->toContain('## C8 extraction scope')->toContain('manual content review');
})->with([
    'plain prose' => ['Widgets are never deleted while referenced.'],
    'admonition' => ["::: warning\nWidgets are never deleted while referenced.\n:::"],
    'blockquote' => ['> Widgets are never deleted while referenced.'],
    'environment example' => ["```dotenv\nACME_DEMO_MAX=5\n```"],
]);

it('keeps a prose capability under a navigation heading MISSING', function (): void {
    file_put_contents($this->root.'/old/demo/docs/index.md', "\n- Reject forged cross-tenant accesses.\n", FILE_APPEND);

    expect(oldParityMissing($this->root))->toContain('feature old:demo:docs/index.md:24 item Reject forged cross-tenant accesses.');
});

it('reads no plan storage at runtime', function (): void {
    $source = (string) file_get_contents(dirname(__DIR__, 3).'/scripts/quality/old-parity.php');

    expect($source)->not->toContain('plan'.'s/')->not->toContain('knowledge/');
});
