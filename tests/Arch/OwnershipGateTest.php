<?php

declare(strict_types=1);

use Chatom\Events\EventFamilyRegistry;
use Chatom\Tests\Arch\Support\OwnershipRegistry;
use Chatom\Tests\Arch\Support\OwnershipTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

uses(OwnershipTestCase::class);

function ownershipEmptyBaseline(): array
{
    return ['schema' => 'chatom-ownership-baseline/v1', 'unresolved_count' => 0, 'violations' => []];
}

function ownershipBaseline(string $path): array
{
    return json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
}

test('ownership gate: live surfaces match the shrink-only baseline', function (): void {
    $root = dirname(__DIR__, 2);
    $registry = OwnershipRegistry::fromRoot($root);
    expect(config('database.default'))->toBe('testing')
        ->and(config('database.connections.testing.driver'))->toBe('sqlite')
        ->and(config('database.connections.testing.database'))->toBe(':memory:')
        ->and(config('chatom-forum.connection'))->toBe('testing');
    $before = Schema::getTableListing();
    $runtime = [];

    foreach (['core', 'attachments', 'webhooks', 'broadcasting', 'poll', 'forum', 'voice', 'presence', 'search', 'push'] as $package) {
        $path = $root.'/packages/'.$package.'/database/migrations';

        if (! is_dir($path)) {
            continue;
        }
        expect(Artisan::call('migrate', ['--path' => $path, '--realpath' => true, '--force' => true]))->toBe(0);
        $now = Schema::getTableListing();
        foreach (array_diff($now, $before) as $table) {
            $table = preg_replace('/^main\./', '', $table);

            if ($table !== 'migrations') {
                $runtime[] = ['kind' => 'tables', 'object' => $table, 'found_in' => $package];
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

        if (! is_string($file) || ! preg_match('#^packages/([^/]+)/#', substr($file, strlen($root) + 1), $match)) {
            continue;
        }
        expect($name)->toBeString('Package routes must be named: '.$controller);
        $runtime[] = ['kind' => 'routes', 'object' => $name, 'found_in' => $match[1]];
    }
    foreach (EventFamilyRegistry::all() as $event) {
        $runtime[] = ['kind' => 'event-types', 'object' => $event->wireKey, 'found_in' => 'core'];
    }
    $registry->addRuntimeFacts($runtime);
    $factsPath = getenv('CHATOM_OWNERSHIP_FACTS_PATH');

    if (is_string($factsPath) && $factsPath !== '') {
        file_put_contents($factsPath, json_encode($registry->facts(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
    }
    $path = getenv('CHATOM_OWNERSHIP_BASELINE_PATH') ?: __DIR__.'/ownership-baseline.json';

    if (getenv('CHATOM_OWNERSHIP_BASELINE_WRITE') === '1') {
        expect(OwnershipRegistry::baselineWriteAllowed(getenv('CI') ?: ''))->toBeTrue('Baseline writing is forbidden in CI');
        expect(is_file($path))->toBeFalse('Baseline seed is one-time; remove stale entries explicitly');
        file_put_contents($path, json_encode($registry->baseline(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
    }
    $report = $registry->compare(ownershipBaseline($path));
    expect($report->isGreen())->toBeTrue($report->diagnostics());
});

test('negative control: npm names are owned by their actual package directory', function (): void {
    $registry = OwnershipRegistry::fromRoot(__DIR__.'/fixtures/ownership/foreign-npm');

    expect($registry->violations())->toBe([
        ['kind' => 'npm', 'object' => '@axiomasoft/chatom', 'found_in' => 'poll', 'declared_by' => 'core'],
    ]);
    expect($registry->facts())->toContain(['kind' => 'npm', 'object' => 'playground', 'found_in' => '-']);
});

test('negative control: foreign-namespace', function (): void {
    $report = OwnershipRegistry::fromRoot(__DIR__.'/fixtures/ownership/foreign-namespace')->compare(ownershipEmptyBaseline());
    expect($report->isGreen())->toBeFalse()->and($report->new)->toBe([
        ['kind' => 'namespace', 'object' => 'Chatom\\Services\\X', 'found_in' => 'poll', 'declared_by' => 'core'],
    ]);
});

test('negative control: double-table', function (): void {
    $report = OwnershipRegistry::fromRoot(__DIR__.'/fixtures/ownership/double-table')->compare(ownershipEmptyBaseline());
    expect($report->isGreen())->toBeFalse()->and($report->overlaps)->toHaveCount(1);
});

test('negative control: stale-baseline', function (): void {
    $root = __DIR__.'/fixtures/ownership/stale-baseline';
    $report = OwnershipRegistry::fromRoot($root)->compare(ownershipBaseline($root.'/ownership-baseline.json'));
    expect($report->isGreen())->toBeFalse()->and($report->stale)->toHaveCount(1)->and($report->new)->toBe([]);
});

test('negative control: undeclared-command', function (): void {
    $report = OwnershipRegistry::fromRoot(__DIR__.'/fixtures/ownership/undeclared-command')->compare(ownershipEmptyBaseline());
    expect($report->isGreen())->toBeFalse()->and($report->new)->toBe([
        ['kind' => 'commands', 'object' => 'chatom:orphan', 'found_in' => 'poll', 'declared_by' => '-'],
    ]);
});

test('baseline writing is forbidden for CI truthy values', function (): void {
    foreach (['true', 'TRUE', '1', 'yes'] as $ci) {
        expect(OwnershipRegistry::baselineWriteAllowed($ci))->toBeFalse();
    }
    expect(OwnershipRegistry::baselineWriteAllowed(''))->toBeTrue();
});

/** @param array<string, array<string, list<string>>> $declarations */
function ownershipMiniTree(array $declarations, string $source = ''): OwnershipRegistry
{
    $root = sys_get_temp_dir().'/chatom-ownership-'.bin2hex(random_bytes(8));

    try {
        foreach ($declarations as $package => $owns) {
            $directory = $root.'/packages/'.$package;
            mkdir($directory.'/src', 0777, true);
            file_put_contents($directory.'/composer.json', json_encode(['extra' => ['chatom' => ['owns' => $owns]]], JSON_THROW_ON_ERROR));

            if ($package === 'poll' && $source !== '') {
                file_put_contents($directory.'/src/Probe.php', "<?php\n".$source);
            }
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
    expect($registry->compare(ownershipEmptyBaseline())->isGreen())->toBeFalse()
        ->and($registry->overlaps())->toHaveCount(1);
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
        ->and($registry->compare(ownershipEmptyBaseline())->isGreen())->toBeTrue();
});

test('dynamic declarations are reported and unresolved growth fails', function (): void {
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
    $report = $registry->compare(ownershipEmptyBaseline());
    expect($report->new)->toBe([])->and($report->unresolvedDelta)->toBe(3)
        ->and($report->isGreen())->toBeFalse()->and($report->diagnostics())->toContain('unresolved: config packages/poll/src/Probe.php:');
    $baseline = ownershipEmptyBaseline();
    $baseline['unresolved_count'] = 3;
    expect($registry->compare($baseline)->isGreen())->toBeTrue();
});

test('baseline deletion exposes a live violation and fixed facts make baseline stale', function (): void {
    $registry = OwnershipRegistry::fromRoot(__DIR__.'/fixtures/ownership/foreign-namespace');
    $baseline = $registry->baseline();
    expect($registry->compare($baseline)->isGreen())->toBeTrue();
    $baseline['violations'] = [];
    expect($registry->compare($baseline)->new)->toHaveCount(1);
    $fixed = OwnershipRegistry::fromRoot(__DIR__.'/fixtures/ownership/stale-baseline');
    expect($fixed->compare($registry->baseline())->stale)->toHaveCount(1);
});

test('missing ownership declarations fail closed', function (): void {
    $root = sys_get_temp_dir().'/chatom-ownership-'.bin2hex(random_bytes(8));
    mkdir($root.'/packages/poll', 0777, true);
    file_put_contents($root.'/packages/poll/composer.json', '{}');

    try {
        expect(fn () => OwnershipRegistry::fromRoot($root))->toThrow(InvalidArgumentException::class, 'Missing extra.chatom.owns');
    } finally {
        unlink($root.'/packages/poll/composer.json');
        rmdir($root.'/packages/poll');
        rmdir($root.'/packages');
        rmdir($root);
    }
});
