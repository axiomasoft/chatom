<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\ArchitectureGateScanner;
use Chatom\Tests\Arch\Support\OwnersCatalogue;

function p09ArchitectureRepo(): string
{
    return dirname(__DIR__, 2);
}

function p09ArchitectureCoreSrc(): string
{
    return p09ArchitectureRepo().'/packages/core/src';
}

function p09ArchitectureFixtures(): string
{
    return __DIR__.'/fixtures/gates';
}

/**
 * The src roots of every module owner of the catalogue (P3.16): the gates once listed `packages/<name>/src`, which
 * silently scanned nothing after the modules moved under packages/core/modules.
 *
 * @return array<string, string> unit => absolute src directory
 */
function p09ArchitectureModuleSources(): array
{
    $catalogue = OwnersCatalogue::repository();
    $sources = array_filter($catalogue->sourceRoots(), static fn (string $unit): bool => ! in_array($catalogue->ownerOfUnit($unit), ['core', 'testkit'], true), ARRAY_FILTER_USE_KEY);
    $moduleOwners = array_values(array_diff($catalogue->owners(), ['core', 'testkit']));
    expect(array_map($catalogue->ownerOfUnit(...), array_keys($sources)))->toEqualCanonicalizing($moduleOwners);

    return $sources;
}

test('L2: engine composer.json does not require a companion', function (): void {
    /** @var array{require?: array<string, string>} $json */
    $json = json_decode((string) file_get_contents(p09ArchitectureRepo().'/packages/core/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $require = array_keys($json['require'] ?? []);
    $companions = array_filter(
        $require,
        static fn (string $name): bool => str_starts_with($name, 'axiomasoft/chatom-')
            || str_starts_with($name, 'chatom/'),
    );

    expect($companions)->toBe([]);
});

test('the shipped manifests match the catalogue, and testkit requires only the engine', function (): void {
    $manifests = array_map(static fn (string $file): string => substr($file, strlen(p09ArchitectureRepo()) + 1), array_values(OwnersCatalogue::repository()->composerManifests()));
    sort($manifests);
    /** @var array{require?: array<string, string>} $testkit */
    $testkit = json_decode((string) file_get_contents(p09ArchitectureRepo().'/packages/testkit/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $internal = array_values(array_filter(array_keys($testkit['require'] ?? []), static fn (string $name): bool => str_starts_with($name, 'axiomasoft/chatom')));

    expect($manifests)->toBe(array_map(static fn (string $file): string => substr($file, strlen(p09ArchitectureRepo()) + 1), glob(p09ArchitectureRepo().'/packages/*/composer.json') ?: []))
        ->and($internal)->toBe(['axiomasoft/chatom']);
    expect(OwnersCatalogue::repository()->category('testkit', 'tables'))->toBe([])
        ->and(OwnersCatalogue::repository()->category('testkit', 'schema-components'))->toBe([]);
});

test('L1 mutation: injected core→companion import is detected, then the live tree stays clean', function (): void {
    expect(ArchitectureGateScanner::companionImports(p09ArchitectureFixtures().'/core-companion'))->not->toBe([])
        ->and(ArchitectureGateScanner::companionImports(p09ArchitectureCoreSrc()))->toBe([]);
});

test('L3: companions do not import internal core prefixes', function (): void {
    $coreSrc = p09ArchitectureCoreSrc();
    $hits = [];

    foreach (p09ArchitectureModuleSources() as $source) {
        $hits = array_merge($hits, ArchitectureGateScanner::internalCoreImports($source, $coreSrc));
    }

    expect($hits)->toBe([]);
});

test('L3 mutation: injected internal-core import is detected, then companions stay clean', function (): void {
    $coreSrc = p09ArchitectureCoreSrc();

    expect(ArchitectureGateScanner::internalCoreImports(p09ArchitectureFixtures().'/internal-core', $coreSrc))->not->toBe([])
        ->and(ArchitectureGateScanner::internalCoreImports(OwnersCatalogue::repository()->sourceRoots()['forum'], $coreSrc))->toBe([]);
});

test('L4: core does not write companion-owned tables', function (): void {
    $foreign = array_merge(
        ArchitectureGateScanner::OWNED_TABLES['forum'],
        ArchitectureGateScanner::OWNED_TABLES['poll'],
        ArchitectureGateScanner::OWNED_TABLES['attachments'],
        ArchitectureGateScanner::OWNED_TABLES['webhooks'],
    );

    expect(ArchitectureGateScanner::foreignTableWrites(p09ArchitectureCoreSrc(), $foreign))->toBe([]);
});

test('L4 mutation: injected foreign-table write is detected, then core stays clean', function (): void {
    $coreSrc = p09ArchitectureCoreSrc();

    expect(ArchitectureGateScanner::foreignTableWrites(p09ArchitectureFixtures().'/foreign-table', ['chatom_forum_topics']))->not->toBe([])
        ->and(ArchitectureGateScanner::foreignTableWrites($coreSrc, ['chatom_forum_topics']))->toBe([]);
});

test('pipeline stages leave locks and model queries to repositories', function (): void {
    // No allowlist: a stage that needs a lock or a query asks its repository (C13).
    expect(ArchitectureGateScanner::stagePersistence(p09ArchitectureRepo().'/packages'))->toBe([]);
});

test('stage-persistence mutation: an injected lock in a stage is detected', function (): void {
    expect(ArchitectureGateScanner::stagePersistence(p09ArchitectureFixtures().'/stage-persistence'))->not->toBe([]);
});

test('stage-persistence mutation: each way a stage can lock a row or reach a table is detected', function (string $statement): void {
    $directory = sys_get_temp_dir().'/chatom-stage-persistence-'.bin2hex(random_bytes(4));
    mkdir($directory.'/Internal/Pipeline', recursive: true);
    file_put_contents($directory.'/Internal/Pipeline/Stage.php', "<?php\nfinal class Stage\n{\n    public function handle(string \$class, object \$db): void\n    {\n        {$statement}\n    }\n}\n");

    try {
        expect(ArchitectureGateScanner::stagePersistence($directory))->toHaveCount(1);
    } finally {
        unlink($directory.'/Internal/Pipeline/Stage.php');
        rmdir($directory.'/Internal/Pipeline');
        rmdir($directory.'/Internal');
        rmdir($directory);
    }
})->with([
    'lockForUpdate' => '$db->table(\'t\')->lockForUpdate()->first();',
    'sharedLock' => '$db->table(\'t\')->sharedLock()->first();',
    'lock(true)' => '$db->table(\'t\')->lock(true)->first();',
    "lock('for update')" => '$db->table(\'t\')->lock(\'for update\')->first();',
    'raw for update' => '$db->select(\'select * from t where id = 1 for update\');',
    'Model::query' => 'Message::query()->first();',
    'class-string query' => '$class::query()->first();',
    'static where' => 'Message::where(\'id\', 1)->first();',
    'self find' => 'self::find(1);',
    'newQuery' => '$db->newQuery()->first();',
    'instance query' => '$db->query()->first();',
    'DB facade' => 'DB::table(\'t\')->first();',
]);

test('resources do not query or persist', function (): void {
    expect(ArchitectureGateScanner::resourceIo(p09ArchitectureCoreSrc()))->toBe([]);
});

test('resource-query mutation is detected, then live resources stay clean', function (): void {
    $coreSrc = p09ArchitectureCoreSrc();

    expect(ArchitectureGateScanner::resourceIo(p09ArchitectureFixtures().'/resource-query'))->not->toBe([])
        ->and(ArchitectureGateScanner::resourceIo($coreSrc))->toBe([]);
});

test('providers keep I/O out of register()', function (): void {
    $hits = ArchitectureGateScanner::invalidRegister(p09ArchitectureCoreSrc());

    foreach (p09ArchitectureModuleSources() as $source) {
        $hits = array_merge($hits, ArchitectureGateScanner::invalidRegister($source));
    }

    expect($hits)->toBe([]);
});

test('invalid-provider mutation is detected, then live providers stay clean', function (): void {
    expect(ArchitectureGateScanner::invalidRegister(p09ArchitectureFixtures().'/invalid-provider'))->not->toBe([])
        ->and(ArchitectureGateScanner::invalidRegister(p09ArchitectureRepo().'/packages/core/src'))->toBe([]);
});

test('the provider facade guard permits binding a port whose name ends in Gate', function (): void {
    $directory = sys_get_temp_dir().'/chatom-register-'.bin2hex(random_bytes(8));
    mkdir($directory);
    $path = $directory.'/PipelineServiceProvider.php';
    file_put_contents($path, '<?php class PipelineServiceProvider { public function register(): void { $this->app->bound(ReceiptGate::class); } }');

    try {
        expect(ArchitectureGateScanner::invalidRegister($directory))->toBe([]);
    } finally {
        unlink($path);
        rmdir($directory);
    }
});

test('every core file lives in a declared module and no type is declared twice', function (): void {
    expect(ArchitectureGateScanner::moduleLayout(p09ArchitectureCoreSrc(), ArchitectureGateScanner::CORE_MODULES, ArchitectureGateScanner::CORE_ROOT_FILES))->toBe([]);
});

test('mutation: a stray top-level namespace and a duplicate short name are detected', function (): void {
    expect(ArchitectureGateScanner::moduleLayout(p09ArchitectureFixtures().'/module-layout', ['Messages', 'Reactions'], []))
        ->toBe([
            'Stray/Thing.php is outside the declared modules',
            'Reaction is declared twice: Messages/Reaction.php, Reactions/Reaction.php',
        ]);
});
