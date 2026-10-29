<?php

declare(strict_types=1);

use Chatom\Events\EventFamilyRegistry;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Arch\Support\OwnershipRegistry;
use Chatom\Tests\Arch\Support\OwnershipTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

uses(OwnershipTestCase::class);

test('compiled contribution and schema identities retain their exact manifest owners', function (): void {
    $graph = app(PluginContributions::class)->graph();
    $catalogue = OwnershipRegistry::fromRoot(dirname(__DIR__, 2))->catalogue();
    $identities = [];
    $schemas = [];
    $foreign = [];
    foreach ($graph->identities as $family => $claims) {
        foreach ($claims as $identity => $claim) {
            $file = (new ReflectionClass($graph->pluginClasses[$claim['owner']]))->getFileName();
            $package = $catalogue->ownerOfPath($file);
            expect($catalogue->category($package, 'plugin-ids'))->toContain($claim['owner']);
            $identities[$family][$identity] = ['owner' => $claim['owner'], 'package' => $package, 'plugin_ids' => $catalogue->category($package, 'plugin-ids')];

            if (! in_array($claim['owner'], $identities[$family][$identity]['plugin_ids'], true)) {
                $foreign[] = $family.' '.$identity;
            }
        }
    }
    foreach ($graph->schemaOwners as $class => $owner) {
        $package = $catalogue->ownerOfPath((new ReflectionClass($class))->getFileName());
        expect($catalogue->category($package, 'plugin-ids'))->toContain($owner);
        $schemas[$class] = ['owner' => $owner, 'package' => $package, 'plugin_ids' => $catalogue->category($package, 'plugin-ids')];

        if (! in_array($owner, $schemas[$class]['plugin_ids'], true)) {
            $foreign[] = 'schema '.$class;
        }
    }
    ksort($schemas);
    ConformanceProofControl::verify('tests/Arch/OwnershipGateTest.php::compiled contribution and schema identities retain their exact manifest owners', 'ownership-gate/v1',
        ['identities' => $identities, 'schemas' => $schemas, 'outcome' => $foreign === [] ? 'accepted' : 'rejected', 'diagnostic' => implode("\n", $foreign)], $this->dataName() === '' ? null : $this->dataName());
});

test('ownership gate: live surfaces have strict ownership', function (): void {
    $root = dirname(__DIR__, 2);
    $registry = OwnershipRegistry::fromRoot($root);
    expect(config('database.default'))->toBe('testing')
        ->and(config('database.connections.testing.driver'))->toBe('sqlite')
        ->and(config('database.connections.testing.database'))->toBe(':memory:')
        ->and(config('chatom-forum.connection'))->toBe('testing');
    $before = Schema::getTableListing();
    $runtime = [];

    $catalogue = $registry->catalogue();

    // Core first: module steps reference the core tables of the space.
    $databases = $catalogue->directories('database');
    uksort($databases, static fn (string $a, string $b): int => [$a !== 'core', $a] <=> [$b !== 'core', $b]);

    foreach ($databases as $unit => $directory) {
        $path = $directory.'/migrations';

        if (! is_dir($path)) {
            continue;
        }
        expect(Artisan::call('migrate', ['--path' => $path, '--realpath' => true, '--force' => true]))->toBe(0);
        $now = Schema::getTableListing();
        foreach (array_diff($now, $before) as $table) {
            $table = preg_replace('/^main\./', '', $table);

            if ($table !== 'migrations') {
                $runtime[] = ['kind' => 'tables', 'object' => $table, 'found_in' => $catalogue->ownerOfUnit($unit)];
            }
        }
        $before = $now;
    }

    foreach (Route::getRoutes() as $route) {
        $name = $route->getName();
        $controller = $route->getAction('controller');

        if (! is_string($controller)) {
            continue;
        }
        $class = explode('@', $controller)[0];
        $file = (new ReflectionClass($class))->getFileName();
        $owner = is_string($file) ? $catalogue->ownerOfPath($file) : null;

        if ($owner === null) {
            continue;
        }
        expect($name)->toBeString('Package routes must be named: '.$controller);
        $runtime[] = ['kind' => 'routes', 'object' => $name, 'found_in' => $owner];
    }
    $pluginOwners = ['core' => 'core'];
    foreach ($catalogue->declarations() as $package => $categories) {
        foreach ($categories['plugin-ids'] as $plugin) {
            $pluginOwners[$plugin] = $package;
        }
    }
    foreach (app(EventFamilyRegistry::class)->all() as $event) {
        expect($pluginOwners)->toHaveKey($event->owner);
        $runtime[] = ['kind' => 'event-types', 'object' => $event->wireKey, 'found_in' => $pluginOwners[$event->owner]];
    }
    $registry->addRuntimeFacts($runtime);
    $factsPath = getenv('CHATOM_OWNERSHIP_FACTS_PATH');

    if (is_string($factsPath) && $factsPath !== '') {
        file_put_contents($factsPath, json_encode($registry->facts(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
    }
    expect($registry->violations())->toBe([])
        ->and($registry->overlaps())->toBe([])
        ->and($registry->unresolved())->toBe([]);
});

test('negative control: npm names are owned by their actual package directory', function (): void {
    $registry = OwnershipRegistry::fromRoot(__DIR__.'/fixtures/ownership/foreign-npm');

    expect($registry->violations())->toBe([
        ['kind' => 'npm', 'object' => '@axiomasoft/chatom', 'found_in' => 'poll', 'declared_by' => 'core'],
    ]);
    expect($registry->facts())->toContain(['kind' => 'npm', 'object' => 'playground', 'found_in' => '-']);
});

test('runtime event ownership cannot relabel a companion family as core', function (): void {
    $registry = OwnershipRegistry::fromRoot(dirname(__DIR__, 2));
    $family = app(EventFamilyRegistry::class)->requireWire('chatom.forum.topic.created');
    expect($family->owner)->toBe('chatom.forum')
        ->and($registry->catalogue()->category('forum', 'plugin-ids'))->toContain($family->owner);
    $registry->addRuntimeFacts([['kind' => 'event-types', 'object' => $family->wireKey, 'found_in' => 'core']]);
    expect($registry->violations())->toContain([
        'kind' => 'event-types', 'object' => $family->wireKey, 'found_in' => 'core', 'declared_by' => 'forum',
    ]);
});

test('negative control: foreign-namespace', function (): void {
    $registry = OwnershipRegistry::fromRoot(__DIR__.'/fixtures/ownership/foreign-namespace');
    expect($registry->violations())->toBe([
        ['kind' => 'namespace', 'object' => 'Chatom\\Services\\X', 'found_in' => 'poll', 'declared_by' => 'core'],
    ]);
});

test('negative control: double-table', function (): void {
    $registry = OwnershipRegistry::fromRoot(__DIR__.'/fixtures/ownership/double-table');
    expect($registry->overlaps())->toHaveCount(1);
});

test('negative control: undeclared-command', function (): void {
    $registry = OwnershipRegistry::fromRoot(__DIR__.'/fixtures/ownership/undeclared-command');
    expect($registry->violations())->toBe([
        ['kind' => 'commands', 'object' => 'chatom:orphan', 'found_in' => 'poll', 'declared_by' => '-'],
    ]);
});

/**
 * A tree whose ownership catalogue declares the given owners; the poll owner gets `$source` as its only source file.
 *
 * @param  array<string, array<string, list<string>>>  $declarations  owner => registry kind => entries
 */
function ownershipMiniTree(array $declarations, string $source = ''): OwnershipRegistry
{
    $root = sys_get_temp_dir().'/chatom-ownership-'.bin2hex(random_bytes(8));

    try {
        $owners = [];
        foreach ($declarations as $owner => $owns) {
            $paths = [];

            if ($owner === 'poll' && $source !== '') {
                mkdir($root.'/packages/poll/src', 0777, true);
                file_put_contents($root.'/packages/poll/src/Probe.php', "<?php\n".$source);
                $paths[] = 'packages/poll/src';
            }
            $owners[$owner] = ['paths' => $paths, ...$owns];
        }

        if (! is_dir($root.'/packages/core')) {
            mkdir($root.'/packages/core', 0777, true);
        }
        foreach ($owners as $owner => $owns) {
            if (! is_dir($root.'/packages/'.$owner)) {
                mkdir($root.'/packages/'.$owner, 0777, true);
            }
            file_put_contents($root.'/packages/'.$owner.'/composer.json', json_encode(['extra' => ['chatom' => ['owns' => $owns]]], JSON_THROW_ON_ERROR));
        }

        return OwnershipRegistry::fromRoot($root);
    } finally {
        if (is_dir($root)) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($root);
        }
    }
}

test('namespace ownership uses the longest prefix and exact class declarations', function (): void {
    $registry = ownershipMiniTree([
        'core' => ['namespaces' => ['Chatom\\']],
        'poll' => ['namespaces' => ['Chatom\\Poll\\', 'Chatom\\Services\\Probe']],
    ], 'namespace Chatom\Services; class Probe {} class ProbeMore {}');
    expect($registry->overlaps())->toBe([])->and($registry->violations())->toBe([
        ['kind' => 'namespace', 'object' => 'Chatom\\Services\\ProbeMore', 'found_in' => 'poll', 'declared_by' => 'core'],
    ]);
});

test('surface globs cannot overlap a foreign exact declaration', function (): void {
    $registry = ownershipMiniTree([
        'core' => ['commands' => ['chatom:poll:*']],
        'poll' => ['commands' => ['chatom:poll:close']],
    ]);
    expect($registry->overlaps())->toHaveCount(1);
});

test('AST scan detects named command attributes, config keys and publish groups', function (): void {
    $registry = ownershipMiniTree(['poll' => [
        'namespaces' => ['Chatom\\Poll\\'], 'commands' => ['chatom:probe'],
        'config' => ['probe'], 'publish-tags' => ['probe-config', 'probe-assets'],
    ]], <<<'SOURCE'
namespace Chatom\Poll;
use Symfony\Component\Console\Attribute\AsCommand;
#[AsCommand(description: 'Probe', name: 'chatom:probe')]
class Probe {
    public function boot() {
        $this->mergeConfigFrom(path: 'config.php', key: 'probe');
        $this->publishes(['x' => 'y'], groups: ['probe-config', 'probe-assets']);
    }
}
SOURCE);
    expect($registry->facts())->toHaveCount(5)->and($registry->unresolved())->toBe([])
        ->and($registry->violations())->toBe([])->and($registry->overlaps())->toBe([]);
});

test('negative control: dynamic declarations remain unresolved', function (): void {
    $registry = ownershipMiniTree(['poll' => ['namespaces' => ['Chatom\\Poll\\']]], <<<'SOURCE'
namespace Chatom\Poll;
class Probe {
    protected $signature = UNKNOWN_COMMAND;
    public function boot() {
        $this->mergeConfigFrom('config.php', $key);
        $this->publishes(['x' => 'y'], $group);
    }
}
SOURCE);
    expect($registry->violations())->toBe([])->and($registry->unresolved())->toHaveCount(3);
});

test('missing ownership declarations fail closed', function (): void {
    $root = sys_get_temp_dir().'/chatom-ownership-'.bin2hex(random_bytes(8));
    mkdir($root.'/packages/core', 0777, true);
    file_put_contents($root.'/packages/core/composer.json', '{}');

    try {
        expect(fn () => OwnershipRegistry::fromRoot($root))->toThrow(InvalidArgumentException::class, 'Missing extra.chatom.owns');
    } finally {
        unlink($root.'/packages/core/composer.json');
        rmdir($root.'/packages/core');
        rmdir($root.'/packages');
        rmdir($root);
    }
});
