<?php

declare(strict_types=1);

use Chatom\Documents\Enums\NodeStorage;
use Chatom\Documents\NodeDefinition;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Plugins\Internal\Compilation\ContentCompiler;
use Chatom\Plugins\Internal\Compilation\ContributionChecks;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Plugins\PluginManifest;
use Chatom\Poll\PollPlugin;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Schema\Exceptions\InvalidSchemaException;
use Chatom\Schema\Exceptions\SchemaStateException;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Services\ConnectionIdentity;
use Chatom\Schema\Internal\Services\SchemaCompiler;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Chatom\Tests\Arch\Support\ApiSurface;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Arch\Support\FeatureDependencyOwnership;
use Chatom\Tests\Arch\Support\OwnersCatalogue;
use Chatom\Tests\Arch\Support\OwnershipGuards;
use Chatom\Tests\Arch\Support\PackageGraph;
use Chatom\Tests\Arch\Support\ReadBoundary;
use Chatom\Tests\Arch\Support\WriteOwnership;
use Chatom\Tests\Fixtures\Schema\FixtureComponent;
use Chatom\Tests\Unit\Plugins\Support\ChatomNamedPlugin;
use ChatomTooling\Quality\MutationPlan;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\Filesystem;
use Nette\Neon\Neon;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 2).'/scripts/quality/MutationPlan.php';

/**
 * O3.4 (p3-relocation#negative-controls): a guard that never failed is not proven. Each case N1–N12 overlays one
 * injected violation (tests/Arch/fixtures/ownership-violations/N<k>, files at repository-relative paths) onto the real
 * declared tree and expects the owning guard to name exactly that file; the live tree passes every guard. A control
 * that stops failing is a hole in its guard: fix the guard, never the fixture.
 *
 * The second half proves nothing is skipped silently: phpunit `<source>`, phpstan paths, the mutation inventory,
 * the test zones and the catalogue generators cover exactly the source roots the ownership catalogue declares.
 */
const OWNERSHIP_VIOLATIONS = __DIR__.'/fixtures/ownership-violations';

test('a Chatom namespace or a known owner ID alone cannot impersonate a first-party manifest owner', function (): void {
    $proofObservations = [];
    require_once dirname(__DIR__).'/Unit/Plugins/Support/plugins.php';
    $class = ChatomNamedPlugin::define(new PluginManifest('chatom.poll'));
    expect(ConformanceProofControl::observeException(fn () => (new PluginGraphCompiler)->compile([$class]), $proofObservations, 'attempt-1'))
        ->toThrow(InvalidPluginGraphException::class, 'PLUGIN_RESERVED_ID chatom.poll');
    ConformanceProofControl::verifyExceptions('tests/Arch/OwnershipNegativeControlsTest.php::a Chatom namespace or a known owner ID alone cannot impersonate a first-party manifest owner', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

test('refuses removed component migration calls before opening a connection', function (): void {
    $proofObservations = [];
    $space = new SchemaSpace('disabled', false, 'unopened', '', IdStrategy::Uuid7, 'kept');
    $schema = new CompiledSchema([], ['disabled' => $space], ['disabled' => []]);
    $connections = new class implements ConnectionResolverInterface
    {
        public int $opened = 0;

        public function connection($name = null)
        {
            $this->opened++;

            throw new LogicException('Removed components must fail before connection resolution.');
        }

        public function getDefaultConnection()
        {
            return 'unopened';
        }

        public function setDefaultConnection($name): void {}
    };
    $runner = new SchemaStepRunner($schema, $connections);
    foreach (['up', 'down'] as $direction) {
        expect(ConformanceProofControl::observeException(fn () => $runner->{$direction}('disabled', 'poll', '2026_10_01_000201_create_polls'), $proofObservations, 'attempt-1'))
            ->toThrow(SchemaStateException::class, 'Register the package');
    }
    expect($connections->opened)->toBe(0);
    ConformanceProofControl::verifyExceptions('tests/Arch/OwnershipNegativeControlsTest.php::refuses removed component migration calls before opening a connection', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

test('detects foreign DDL injected into the real Poll schema writer', function (): void {
    $proofObservations = [];
    $catalogue = OwnersCatalogue::repository();
    $file = 'packages/poll/src/Internal/Schema/Steps/V1/CreatePolls.php';
    $source = (string) file_get_contents($catalogue->root.'/'.$file);
    $original = "\$schema->create('polls',";
    expect(substr_count($source, $original))->toBe(1);
    $legal = array_values(array_filter(OwnershipGuards::scan($catalogue), static fn ($hit) => $hit['file'] === $file));
    expect(ConformanceProofControl::observeFindings($legal, $proofObservations, 'legal'))->toBe([]);
    $hits = OwnershipGuards::scan($catalogue, [$file => str_replace($original, "\$schema->create('messages',", $source)]);
    $mine = array_values(array_filter($hits, static fn ($hit) => $hit['file'] === $file && $hit['guard'] === 'table'));
    expect(ConformanceProofControl::observeFindings($mine, $proofObservations, 'injected'))->not->toBeEmpty()->and($mine[0]['detail'])->toContain('schema step changes table messages');
    ConformanceProofControl::verifyFindings('tests/Arch/OwnershipNegativeControlsTest.php::detects foreign DDL injected into the real Poll schema writer', 'ownership-guards/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

test('rejects different space owners claiming the same physical table on one connection', function (): void {
    $proofObservations = [];
    $component = new FixtureComponent;
    $spaces = array_map(static fn ($id) => new SchemaSpace($id, false, 'test', '', IdStrategy::Uuid7, 'same'), ['first', 'second']);
    $identity = ConnectionIdentity::of('test', ['driver' => 'sqlite', 'database' => ':memory:']);
    expect(ConformanceProofControl::observeException(fn () => (new SchemaCompiler)->compile([$component], $spaces, ['test' => $identity]), $proofObservations, 'attempt-1'))
        ->toThrow(InvalidSchemaException::class, 'same_fixture');
    ConformanceProofControl::verifyExceptions('tests/Arch/OwnershipNegativeControlsTest.php::rejects different space owners claiming the same physical table on one connection', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

/** @return array<string, string> */
function ownershipOverlay(string $case): array
{
    $overlay = [];
    foreach (OwnershipGuards::overlay(OWNERSHIP_VIOLATIONS.'/'.$case) as $path => $source) {
        if (preg_match('#^packages/(?:core/modules/)?([^/]+)/(.*)$#', $path, $matches) === 1) {
            $path = ownershipPath($matches[1], $matches[2]);
        }
        $overlay[$path] = $source;
    }

    return $overlay;
}

function ownershipPath(string $unit, string $suffix): string
{
    $catalogue = OwnersCatalogue::repository();
    [$directory, $relative] = explode('/', $suffix, 2);

    return substr($catalogue->directories($directory)[$unit], strlen($catalogue->root) + 1).'/'.$relative;
}

function ownershipRoot(): string
{
    return dirname(__DIR__, 2);
}

/** @return list<string> repository-relative src roots of the catalogue */
function ownershipSourceRoots(): array
{
    $roots = array_map(static fn (string $path): string => substr($path, strlen(ownershipRoot()) + 1), array_values(OwnersCatalogue::repository()->sourceRoots()));
    sort($roots);

    return $roots;
}

/** @return array{0: int|null, 1: string} exit code and output of `node scripts/js-ownership.mjs [args]` */
function ownershipJs(string ...$arguments): array
{
    $process = new Process(['node', 'scripts/js-ownership.mjs', ...$arguments], ownershipRoot());
    $process->run();

    return [$process->getExitCode(), $process->getOutput().$process->getErrorOutput()];
}

test('the declared tree passes every ownership guard', function (): void {
    expect(OwnershipGuards::scan(OwnersCatalogue::repository()))->toBe([])
        ->and(OwnershipGuards::planReferences(ownershipRoot()))->toBe([])
        ->and(ApiSurface::fromRoot(ownershipRoot())->violations())->toBe([]);

    [$exit, $output] = ownershipJs();
    expect($exit)->toBe(0, $output);
});

test('every negative control of the catalogue has its fixture', function (): void {
    $cases = array_map('basename', glob(OWNERSHIP_VIOLATIONS.'/N*', GLOB_ONLYDIR) ?: []);
    natsort($cases);

    expect(array_values($cases))->toBe(array_map(static fn (int $n): string => "N{$n}", range(1, 12)));
});

test('negative control: the owning PHP guard names the injected file', function (string $case, array $expected): void {
    $proofObservations = [];
    $overlay = ownershipOverlay($case);
    $hits = ConformanceProofControl::observeFindings(OwnershipGuards::scan(OwnersCatalogue::repository(), $overlay), $proofObservations, 'hits');

    foreach ($expected as [$guard, $file, $detail]) {
        $found = array_filter($hits, static fn (array $hit): bool => $hit['guard'] === $guard && $hit['file'] === $file && str_contains($hit['detail'], $detail));
        expect($found)->not->toBe([], "{$case}: {$guard} did not report {$file} ({$detail}); hits: ".json_encode($hits));
    }

    // The overlay adds violations only: nothing of the real tree turns red with it.
    expect(array_values(array_diff(array_unique(array_column($hits, 'file')), array_keys($overlay))))->toBe([]);
    ConformanceProofControl::verifyFindings('tests/Arch/OwnershipNegativeControlsTest.php::negative control: the owning PHP guard names the injected file', 'ownership-guards/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
})->with([
    'N1 module ↔ module import' => ['N1', [['import', ownershipPath('poll', 'src/Internal/InjectedSiblingImport.php'), 'module poll imports sibling forum']]],
    'N2 core → module import' => ['N2', [['import', ownershipPath('core', 'src/Messages/Internal/InjectedModuleImport.php'), 'core imports module attachments']]],
    'N3 core names a module class' => ['N3', [['string-fqcn', ownershipPath('core', 'src/Plugins/Internal/InjectedModuleString.php'), 'names forum class Chatom\\Forum\\ForumPlugin']]],
    'N4 plugin id of another owner' => ['N4', [
        ['plugin-id', ownershipPath('poll', 'src/Internal/InjectedPluginId.php'), 'chatom.forum of forum'],
        ['plugin-id', ownershipPath('core', 'src/Plugins/Internal/InjectedCorePluginId.php'), 'chatom.webhooks of webhooks'],
    ]],
    'N5 foreign config root' => ['N5', [['config-root', ownershipPath('forum', 'src/Internal/InjectedForeignConfig.php'), 'chatom-webhooks.delivery.timeout_seconds of webhooks']]],
    'N6 foreign table' => ['N6', [
        ['table', ownershipPath('forum', 'src/Internal/InjectedForeignTable.php'), 'uses table polls of poll'],
        ['table', ownershipPath('poll', 'src/Internal/Schema/Steps/V1/InjectedAlterCore.php'), 'schema step changes table messages of core'],
    ]],
    'N7 foreign route name' => ['N7', [['route', ownershipPath('attachments', 'routes/injected.php'), 'chatom.forum.topics.injected outside the routes of attachments']]],
    'N9 second copy of a FQCN' => ['N9', [
        ['classmap', ownershipPath('core', 'src/Poll/PollPlugin.php'), 'Chatom\\Poll\\PollPlugin is declared twice'],
        ['classmap', ownershipPath('core', 'src/Poll/PollPlugin.php'), 'of owner poll in a file of core'],
    ]],
    'N11 provider with $bindings' => ['N11', [['provider', ownershipPath('poll', 'src/InjectedServiceProvider.php'), 'declares $bindings']]],
]);

test('negative control N8: the JS guard reports a sibling source import and a headless leak', function (): void {
    [$exit, $output] = ownershipJs('--overlay', OWNERSHIP_VIOLATIONS.'/N8');
    $file = ownershipPath('poll', 'js/vue/injectedSibling.ts');
    $import = Path::makeRelative(ownershipPath('forum', 'js/core/index'), dirname($file));

    expect($exit)->toBe(1, $output)
        ->and($output)->toContain($file.': relative import "'.$import.'" leaves poll (into forum)')
        ->and($output)->toContain(ownershipPath('core', 'js/core/injectedLeak.ts').': core imports module poll through "@axiomasoft/chatom/poll/vue"')
        ->and($output)->toContain(ownershipPath('core', 'js/core/injectedLeak.ts').': headless entry of core imports "vue"');
    expect($output)->toContain('headless entry of core imports "react-dom/client"');
    ConformanceProofControl::verify('tests/Arch/OwnershipNegativeControlsTest.php::negative control N8: the JS guard reports a sibling source import and a headless leak', 'js-ownership-negative/v1', ['exit' => $exit, 'output' => $output, 'outcome' => $exit === 1 ? 'rejected' : 'accepted', 'diagnostic' => trim($output)]);
});

test('negative control N10: publication follows location', function (): void {
    $fixture = ownershipOverlay('N10');
    $src = sys_get_temp_dir().'/chatom-publication-'.bin2hex(random_bytes(8));
    (new Filesystem)->ensureDirectoryExists($src.'/Internal');
    (new Filesystem)->ensureDirectoryExists($src.'/Data');
    foreach ($fixture as $path => $source) {
        file_put_contents($src.'/'.substr($path, strlen(ownershipPath('poll', 'src/'))), $source);
    }
    $classes = ['Chatom\\Poll\\Internal\\InjectedPublished' => $src.'/Internal/InjectedPublished.php', 'Chatom\\Poll\\Data\\InjectedUnclassified' => $src.'/Data/InjectedUnclassified.php'];
    $loader = static function (string $class) use ($classes): void {
        if (isset($classes[$class])) {
            require_once $classes[$class];
        }
    };
    spl_autoload_register($loader);

    try {
        expect((new ApiSurface(ownershipRoot(), ['poll' => $src]))->violations())->toBe([
            'R1 Chatom\\Poll\\Internal\\InjectedPublished internal type carries #[Api]',
            'R2 Chatom\\Poll\\Data\\InjectedUnclassified unclassified',
        ]);
    } finally {
        spl_autoload_unregister($loader);
        (new Filesystem)->deleteDirectory($src);
    }
});

test('negative control N12: tests, scripts and CI neither read the plan nor regenerate from it', function (): void {
    $hits = OwnershipGuards::planReferences(ownershipRoot(), ownershipOverlay('N12'));
    $files = array_map(static fn (array $hit): string => explode(':', $hit['file'])[0], $hits);

    expect(array_values(array_unique($files)))->toEqualCanonicalizing(['.github/workflows/injected.yml', 'scripts/injected-plan-reader.php', 'tests/Fixtures/Injected/provenance.json']);
});

test('phpunit <source> covers exactly the declared source roots', function (): void {
    $directories = static function (string $file): array {
        $xml = simplexml_load_file($file);
        $found = [];

        foreach ($xml === false ? [] : ($xml->xpath('/phpunit/source/include/directory') ?: []) as $directory) {
            $found[] = trim((string) $directory);
        }
        sort($found);

        return $found;
    };
    expect($directories(ownershipRoot().'/phpunit.xml'))->toBe(ownershipSourceRoots());

    $catalogue = OwnersCatalogue::repository();
    foreach ($catalogue->composerManifests() as $manifest) {
        $package = dirname($manifest);
        $expected = array_values(array_map(
            static fn (string $source): string => substr($source, strlen($package) + 1),
            array_filter($catalogue->sourceRoots(), static fn (string $source): bool => str_starts_with($source, $package.'/')),
        ));
        sort($expected);

        if (is_file($package.'/phpunit.xml')) {
            expect($directories($package.'/phpunit.xml'))->toBe($expected);
        } else {
            expect(basename($package))->toBe('testkit');
        }
    }
});

test('phpstan analyses every declared source root', function (): void {
    $config = Neon::decode((string) file_get_contents(ownershipRoot().'/phpstan.strict.neon'));
    $paths = array_map(static fn (string $path): string => rtrim($path, '/'), $config['parameters']['paths'] ?? []);

    expect(array_values(array_diff(ownershipSourceRoots(), $paths)))->toBe([]);
});

test('the mutation inventory lists every declared source file exactly once', function (): void {
    $expected = [];

    foreach (ownershipSourceRoots() as $root) {
        foreach (OwnersCatalogue::phpFiles(ownershipRoot().'/'.$root) as $file) {
            $expected[] = substr($file, strlen(ownershipRoot()) + 1);
        }
    }
    sort($expected);
    $inventory = array_keys((new MutationPlan(ownershipRoot()))->inventory());
    sort($inventory);

    expect($inventory)->toBe($expected);
});

test('every declared unit and its tests belong to a test zone and a suite', function (): void {
    $zones = json_decode((string) file_get_contents(ownershipRoot().'/tests/zones.json'), true, flags: JSON_THROW_ON_ERROR)['zones'];
    $within = static fn (string $path, string $key): bool => array_filter($zones, static fn (array $zone): bool => array_filter(
        $zone[$key] ?? [],
        static fn (string $owned): bool => $path === $owned || str_starts_with($path, rtrim($owned, '/').'/'),
    ) !== []) !== [];
    $catalogue = OwnersCatalogue::repository();

    foreach (ownershipSourceRoots() as $root) {
        $unit = dirname($root);
        expect($within($unit, 'src'))->toBeTrue("{$unit} has no zone owning its source");

        if (is_dir(ownershipRoot().'/'.$unit.'/tests')) {
            expect($within($unit.'/tests', 'tests'))->toBeTrue("{$unit}/tests belongs to no zone");

            $manifest = $catalogue->composerManifestOf(basename($unit));
            $package = dirname($manifest);

            if (basename($unit) !== 'testkit') {
                $configurations = [$package.'/phpunit.xml'];

                if ($package !== ownershipRoot().'/'.$unit) {
                    // Bundled units can use the root composition suite for optional package dependencies.
                    $configurations[] = ownershipRoot().'/phpunit.xml';
                }

                $covered = false;
                foreach ($configurations as $configuration) {
                    $xml = simplexml_load_file($configuration);
                    foreach ($xml === false ? [] : ($xml->xpath('/phpunit/testsuites/testsuite/directory') ?: []) as $directory) {
                        $testRoot = rtrim(dirname($configuration).'/'.trim((string) $directory), '/');

                        if ($testRoot === ownershipRoot().'/'.$unit.'/tests' || str_starts_with($testRoot, ownershipRoot().'/'.$unit.'/tests/')) {
                            $covered = true;
                        }
                    }
                }
                expect($covered)->toBeTrue($unit.'/tests belongs to no allowed test suite');
            }
        }
    }
});

test('catalogue generators walk declared roots only and fail on an empty one', function (): void {
    foreach (['generate-api-manifest.php', 'build-contracts.php', 'generate-config-schema.php', 'generate-error-codes.php', 'generate-node-manifest.php', 'generate-data-model-doc.php', 'generate-schema-migrations.php', 'docs/sync-package-docs.php', 'quality-policy.php'] as $script) {
        $source = (string) file_get_contents(ownershipRoot().'/scripts/'.$script);
        expect($source)->toContain('OwnersCatalogue')
            ->and($source)->not->toMatch('#packages/\*/src|modules/\*/src#');
    }

    $empty = sys_get_temp_dir().'/chatom-empty-root-'.bin2hex(random_bytes(4));
    mkdir($empty);

    try {
        expect(fn () => OwnersCatalogue::phpFiles($empty))->toThrow(InvalidArgumentException::class, 'holds no PHP file');
    } finally {
        rmdir($empty);
    }
});

test('N13: the audited feature to core UPDATE passes the import, table and classmap guards and is caught by the write gate', function (): void {
    $catalogue = OwnersCatalogue::repository();
    $overlay = WriteOwnership::overlay($catalogue, __DIR__.'/fixtures/write-ownership/foreign-core');
    $file = array_key_first($overlay);

    // A core table written by a feature leaves the older guards silent (a core table is no module table)…
    $guards = array_values(array_filter(OwnershipGuards::scan($catalogue, $overlay), static fn (array $hit): bool => $hit['file'] === $file));
    // …the write gate names the owner, the file and the line, and keeps the frozen starting debt apart.
    $report = WriteOwnership::report($catalogue, $overlay);
    $mine = array_values(array_filter($report['violations'], static fn (string $violation): bool => str_contains($violation, $file)));

    expect($guards)->toBe([])
        ->and($mine)->toHaveCount(1)
        ->and($mine[0])->toMatch('~'.preg_quote($file, '~').':\d+ .* writes physical:chatom_messages owned by core, not by forum~')
        ->and($report['pending'])->toHaveCount(count(WriteOwnership::registries()['seams']));
    ConformanceProofControl::verify('tests/Arch/OwnershipNegativeControlsTest.php::N13: the audited feature to core UPDATE passes the import, table and classmap guards and is caught by the write gate', 'write-ownership/v1', ['older_guards' => $guards, 'findings' => $mine, 'pending' => $report['pending'], 'outcome' => $mine === [] ? 'accepted' : 'rejected', 'diagnostic' => implode("\n", $mine)]);

});

test('N14: the read gate catches a foreign table read with no foreign model in sight, and an unlisted growth of the inventory', function (): void {
    $catalogue = OwnersCatalogue::repository();
    $overlay = WriteOwnership::overlay($catalogue, __DIR__.'/fixtures/read-boundary/foreign-core-table-select');
    $file = array_key_first($overlay);

    $report = ReadBoundary::report($catalogue, $overlay);
    $mine = array_values(array_filter($report['violations'], static fn (string $violation): bool => str_contains($violation, $file)));

    expect($mine)->toHaveCount(1)
        ->and($mine[0])->toContain('table → physical:chatom_messages (owner core)')
        ->and($report['pending'])->toHaveCount(count(ReadBoundary::registries()['seams']))
        ->and(array_values(array_filter(ReadBoundary::registries()['seams'], static fn (array $row): bool => $row['package'] === 'forum')))->toBe([]);
});

test('N15: firstparty owner mutations legacy SPI and own-model lazy foreign relations fail while snapshot reads pass', function (): void {
    $catalogue = OwnersCatalogue::repository();
    $path = 'packages/poll/src/Internal/InjectedOwnerBoundary.php';
    $positive = <<<'PHP'
<?php
namespace Chatom\Poll\Internal;
use Chatom\Documents\Contracts\NodeStateStore;
use Chatom\Documents\Data\NodeStateReadBatch;
final class InjectedOwnerBoundary {
    public function read(NodeStateStore $store, NodeStateReadBatch $batch): array { return $store->readMany($batch); }
}
PHP;
    $legalFindings = ReadBoundary::report($catalogue, [$path => $positive])['violations'];
    expect($legalFindings)->toBe([]);
    $invalidFindings = [];
    foreach ([
        'mutation' => 'public function mutate(\Chatom\Documents\Contracts\NodeStateStore $store, \Chatom\Documents\Data\NodeStateWrite $write): void { $store->persist($write); }',
        'legacy alias' => 'public function legacy(): string { return \Chatom\Documents\Contracts\ExtensionHandler::class; }',
        'legacy string' => 'public function legacy(): string { return "Chatom\\\\Messages\\\\Contracts\\\\MessagePurgeMember"; }',
        'legacy descriptor' => 'public function legacy(): mixed { return \Chatom\Documents\NodeDefinition::make("probe.counter")->storage(\Chatom\Documents\Enums\NodeStorage::ChildState, \Acme\Outside\State::class, "poll"); }',
        'named legacy descriptor' => 'public function legacy(): mixed { return new \Chatom\Documents\NodeDefinition("probe.counter", stateModel: \Illuminate\Database\Eloquent\Model::class); }',
        'action mutation' => 'public function mutate(\Chatom\Documents\Contracts\ExtensionHandlerV2 $handler, \Chatom\Documents\Data\NodeActionContext $context): mixed { return $handler->handle($context); }',
        'host upload call' => 'public function upload(\Chatom\Attachments\Internal\Services\AttachmentService $service, mixed $channel, \Illuminate\Http\UploadedFile $file): mixed { return $service->upload($channel, $file); }',
        'lazy attribute' => 'public function lazy(\Chatom\Poll\Models\Internal\PollExtension $row): mixed { return $row->getAttribute("message"); }',
        'lazy property' => 'public function lazy(\Chatom\Poll\Models\Internal\PollExtension $row): mixed { return $row->message; }',
    ] as $name => $body) {
        $source = "<?php\nnamespace Chatom\\Poll\\Internal;\nfinal class InjectedOwnerBoundary { {$body} }";
        $report = ReadBoundary::report($catalogue, [$path => $source]);
        $invalidFindings[$name] = array_values(array_filter($report['violations'], static fn (string $violation): bool => str_contains($violation, 'InjectedOwnerBoundary')));
        expect($invalidFindings[$name])->not->toBe([], $name);
    }
    ConformanceProofControl::verify('tests/Arch/OwnershipNegativeControlsTest.php::N15: firstparty owner mutations legacy SPI and own-model lazy foreign relations fail while snapshot reads pass', 'read-ownership/v1', ['legal' => $legalFindings, 'invalid' => $invalidFindings, 'outcome' => ! in_array([], $invalidFindings, true) ? 'rejected' : 'accepted', 'diagnostic' => implode("\n", array_merge(...array_values($invalidFindings)))]);

});

test('N16: firstparty compilation refuses an external-looking legacy model descriptor by owner identity', function (string $id): void {
    $problems = [];
    $checks = new ContributionChecks($problems);
    $definition = NodeDefinition::make('probe.counter')->storage(NodeStorage::ChildState, Model::class, 'poll');
    (new ContentCompiler($checks))->compile([$id => [
        'class' => PollPlugin::class,
        'manifest' => new PluginManifest($id),
        'declarations' => ['nodes' => [$definition]],
    ]]);
    expect(implode("\n", $problems))->toContain('NODE_LEGACY_FIRST_PARTY');
})->with(['chatom.poll', 'acme.forged']);

test('N17: package graph rejects foreign internals while immutable ports stay legal', function (): void {
    $path = 'packages/poll/src/Internal/InjectedDependency.php';
    $legal = '<?php namespace Chatom\\Poll\\Internal; final class InjectedDependency { public function read(\\Chatom\\Messages\\Data\\MessageSnapshot $message): string { return $message->id->value; } }';
    expect((new PackageGraph(OwnersCatalogue::repository(), [$path => $legal]))->violations())->toBe([]);
    $foreign = str_replace('Chatom\\Messages\\Data\\MessageSnapshot', 'Chatom\\Messages\\Internal\\MessageExtensionResolver', $legal);
    $violations = (new PackageGraph(OwnersCatalogue::repository(), [$path => $foreign]))->violations();
    expect(implode("\n", $violations))->toContain('PKG-GRAPH-2')->toContain('InjectedDependency.php')->toContain('foreign Internal');
    ConformanceProofControl::verify('tests/Arch/OwnershipNegativeControlsTest.php::N17: package graph rejects foreign internals while immutable ports stay legal', 'package-graph/v1', ['legal' => (new PackageGraph(OwnersCatalogue::repository(), [$path => $legal]))->violations(), 'foreign' => $violations, 'outcome' => $violations === [] ? 'accepted' : 'rejected', 'diagnostic' => implode("\n", $violations)]);

});

test('rejects an unused forum predis dependency through the shared detector', function (): void {
    $root = dirname(__DIR__, 2);
    $forum = json_decode((string) file_get_contents($root.'/packages/forum/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $forum['require']['predis/predis'] = '^2.0';
    $forum['repositories'][] = ['type' => 'path', 'url' => '../../packages/core'];
    $problems = FeatureDependencyOwnership::problems($root, [
        'forum' => ['manifest' => $forum],
    ]);

    expect($problems)->toContain('forum requires unused predis/predis')
        ->and($problems)->toContain('forum path-imports the monorepo');
    ConformanceProofControl::verify('tests/Arch/OwnershipNegativeControlsTest.php::rejects an unused forum predis dependency through the shared detector', 'dependency-ownership/v1', ['findings' => $problems, 'outcome' => $problems === [] ? 'accepted' : 'rejected', 'diagnostic' => implode("\n", $problems)]);

});

test('rejects a core manifest that requires a module-only dependency', function (): void {
    $root = dirname(__DIR__, 2);
    $manifest = json_decode((string) file_get_contents($root.'/packages/core/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $manifest['require']['ext-redis'] = '*';
    $manifest['require']['predis/predis'] = '^2.0';
    $manifest['require']['symfony/process'] = '^7.0';
    $problems = FeatureDependencyOwnership::problems($root, [
        'core' => ['manifest' => $manifest],
    ]);

    expect($problems)->toContain('core requires unused ext-redis')
        ->and($problems)->toContain('core requires unused predis/predis')
        ->and($problems)->toContain('core requires unused symfony/process');
    ConformanceProofControl::verify('tests/Arch/OwnershipNegativeControlsTest.php::rejects a core manifest that requires a module-only dependency', 'dependency-ownership/v1', ['findings' => $problems, 'outcome' => $problems === [] ? 'accepted' : 'rejected', 'diagnostic' => implode("\n", $problems)]);
});

test('N18: readonly owner replay cannot write even its own table', function (): void {
    $path = 'packages/poll/src/Internal/Handlers/PollHandler.php';
    $source = (string) file_get_contents(ownershipRoot().'/'.$path);
    $changed = preg_replace('/(public function projectAction\([^\n]+\): NodeActionProjection\s*\{)/', '$1'."\n        \\Illuminate\\Support\\Facades\\DB::table('chatom_polls')->update(['version' => 1]);", $source, 1);
    expect($changed)->not->toBe($source);
    $report = WriteOwnership::report(OwnersCatalogue::repository(), [$path => $changed]);
    expect(implode("\n", $report['violations']))->toContain('readonly projectAction cannot write owned state');
});

test('npm publication checks every live package export and CSS side effect', function (): void {
    $process = new Process(['node', 'scripts/check-js-pack.mjs'], ownershipRoot());
    $process->mustRun();
    preg_match_all('/^([^\s]+): npm pack/m', $process->getOutput(), $matches);
    $reported = $matches[1];
    sort($reported);
    $expected = [];
    foreach (glob(ownershipRoot().'/packages/*/package.json') as $path) {
        $manifest = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        if (! ($manifest['private'] ?? false)) {
            $expected[] = $manifest['name'];
        }
    }
    sort($expected);
    expect($reported)->toBe($expected)->not->toBe([]);
    ConformanceProofControl::verify('tests/Arch/OwnershipNegativeControlsTest.php::npm publication checks every live package export and CSS side effect', 'npm-pack-exports/v1', ['exit' => $process->getExitCode(), 'packages' => $reported, 'outcome' => 'accepted', 'diagnostic' => '']);
});

test('npm publication rejects an unprotected CSS export and accepts its valid twin', function (): void {
    $root = sys_get_temp_dir().'/chatom-pack-control-'.bin2hex(random_bytes(6));
    $files = new Filesystem;
    $files->ensureDirectoryExists($root.'/packages/probe/dist');
    $files->put($root.'/packages/probe/dist/index.js', 'export const value = true;');
    $files->put($root.'/packages/probe/dist/style.css', '.proof { display: block; }');
    $manifest = ['name' => '@proof/exports', 'version' => '1.0.0', 'files' => ['dist'], 'exports' => ['.' => './dist/index.js', './style.css' => './dist/style.css'], 'sideEffects' => false];

    try {
        $files->put($root.'/packages/probe/package.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $invalid = new Process(['node', ownershipRoot().'/scripts/check-js-pack.mjs'], $root);
        $invalid->run();
        preg_match('/Error: ([^\r\n]+)/', $invalid->getErrorOutput(), $match);
        $diagnostic = $match[1] ?? '';
        expect($invalid->getExitCode())->toBe(1)
            ->and($diagnostic)->toBe('@proof/exports: exports not covered by sideEffects: dist/style.css');
        $manifest['sideEffects'] = ['**/*.css'];
        $files->put($root.'/packages/probe/package.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $valid = new Process(['node', ownershipRoot().'/scripts/check-js-pack.mjs'], $root);
        $valid->mustRun();
        ConformanceProofControl::verify('tests/Arch/OwnershipNegativeControlsTest.php::npm publication rejects an unprotected CSS export and accepts its valid twin', 'npm-pack-exports/v1', ['invalid_exit' => $invalid->getExitCode(), 'valid_exit' => $valid->getExitCode(), 'outcome' => 'rejected', 'diagnostic' => $diagnostic]);
    } finally {
        $files->deleteDirectory($root);
    }
});
