<?php

declare(strict_types=1);

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

function writeMutationAutoloadVendor(Filesystem $files, string $vendor, string $origin): void
{
    $files->dumpFile($vendor.'/composer/ClassLoader.php', <<<'PHP'
<?php
namespace Composer\Autoload;

class ClassLoader
{
    private array $prefixes = [];

    public function __construct(public string $origin) {}

    public function addPsr4(string $prefix, string $path): void
    {
        $this->prefixes[$prefix][] = $path;
    }

    public function register(): void
    {
        spl_autoload_register($this->loadClass(...), true, true);
    }

    public function loadClass(string $class): bool
    {
        foreach ($this->prefixes as $prefix => $paths) {
            if (! str_starts_with($class, $prefix)) {
                continue;
            }
            foreach ($paths as $path) {
                $file = $path.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
                if (is_file($file)) {
                    require $file;
                    return true;
                }
            }
        }
        return false;
    }
}
PHP);
    $files->dumpFile($vendor.'/autoload.php', str_replace('__ORIGIN__', var_export($origin, true), <<<'PHP'
<?php
if (isset($GLOBALS['mutationAutoloadLoaders'][__DIR__])) {
    return $GLOBALS['mutationAutoloadLoaders'][__DIR__];
}
if (! class_exists(Composer\Autoload\ClassLoader::class, false)) {
    require __DIR__.'/composer/ClassLoader.php';
}
$GLOBALS['mutationAutoloadVendors'][] = __ORIGIN__;
$GLOBALS['mutationAutoloadEvents'][] = __ORIGIN__;
file_put_contents(__DIR__.'/loaded', __ORIGIN__);
$loader = new Composer\Autoload\ClassLoader(__ORIGIN__);
$loader->addPsr4('MutationAutoloadFixture\\Dependency\\', __DIR__.'/dependency');
$loader->register();
$GLOBALS['mutationAutoloadLoaders'][__DIR__] = $loader;
// Composer assigns the same ID to this dependency's functions in both vendors.
$fileId = 'shared-testbench-functions';
if (empty($GLOBALS['__composer_autoload_files'][$fileId])) {
    $GLOBALS['__composer_autoload_files'][$fileId] = true;
    require __DIR__.'/functions.php';
}
return $loader;
PHP));
    $files->dumpFile($vendor.'/dependency/Origin.php', '<?php namespace MutationAutoloadFixture\Dependency; class Origin { public static function source(): string { return '.var_export($origin, true).'; } }');
    $files->dumpFile($vendor.'/functions.php', '<?php namespace MutationAutoloadFixture\Testbench; function source(): string { return '.var_export($origin, true).'; }'.($origin === 'package' ? ' function in_parallel_testing(): bool { return true; }' : ''));
}

beforeEach(function (): void {
    $this->mutationAutoloadDirectory = sys_get_temp_dir().'/chatom-mutation-autoload-'.bin2hex(random_bytes(12));
    $this->mutationAutoloadRoot = $this->mutationAutoloadDirectory.'/project';
    $root = $this->mutationAutoloadRoot;
    $files = new Filesystem;
    $files->mkdir($this->mutationAutoloadDirectory, 0700);
    $files->mkdir([$root.'/scripts/quality', $root.'/tests/Unit', $root.'/packages/attachments/tests/Feature', $root.'/packages/poll/tests', $root.'/packages/unowned/tests', $root.'-other/packages/attachments/tests']);
    $files->copy(dirname(__DIR__, 3).'/scripts/quality/mutation-autoload.php', $root.'/scripts/quality/mutation-autoload.php');
    $files->dumpFile($root.'/composer.json', '{"name":"fixture/project"}');
    $files->dumpFile($root.'/packages/attachments/composer.json', json_encode([
        'name' => 'fixture/attachments',
        'autoload-dev' => ['psr-4' => ['MutationAutoloadFixture\\Attachments\\Tests\\' => ['tests/', 'test-support/']]],
    ], JSON_THROW_ON_ERROR));
    $files->dumpFile($root.'/packages/poll/composer.json', json_encode([
        'name' => 'fixture/poll',
        'autoload-dev' => ['psr-4' => ['MutationAutoloadFixture\\Poll\\Tests\\' => 'tests/']],
    ], JSON_THROW_ON_ERROR));
    $files->dumpFile($root.'-other/packages/attachments/composer.json', '{"name":"foreign/attachments"}');

    foreach ([
        'attachments/tests/Helper.php' => ['Attachments', 'Helper', 'attachments-tests'],
        'attachments/test-support/ExtraHelper.php' => ['Attachments', 'ExtraHelper', 'attachments-support'],
        'poll/tests/Helper.php' => ['Poll', 'Helper', 'poll-tests'],
    ] as $path => [$namespace, $class, $source]) {
        $files->dumpFile($root.'/packages/'.$path, '<?php namespace MutationAutoloadFixture\\'.$namespace.'\\Tests; class '.$class.' { public static function source(): string { return '.var_export($source, true).'; } }');
    }

    writeMutationAutoloadVendor($files, $root.'/vendor', 'root');
    writeMutationAutoloadVendor($files, $root.'/packages/attachments/vendor', 'package');
    writeMutationAutoloadVendor($files, $root.'-other/packages/attachments/vendor', 'foreign');
    $files->dumpFile($root.'/original.php', <<<'PHP'
<?php
$GLOBALS['mutationAutoloadOriginalRuns'] = ($GLOBALS['mutationAutoloadOriginalRuns'] ?? 0) + 1;
$GLOBALS['mutationAutoloadEvents'][] = 'original';
PHP);
    $files->dumpFile($root.'/probe.php', <<<'PHP'
<?php
$beforePest = $GLOBALS['mutationAutoloadVendors'] ?? [];
// Pest loads its own vendor after PHP's auto_prepend_file has run.
$loader = require $argv[1].'/vendor/autoload.php';
require_once __DIR__.'/scripts/quality/mutation-autoload.php';
$original = getenv('CHATOM_MUTATION_ORIGINAL_PREPEND');
if (is_string($original) && $original !== '') {
    require_once $original;
}
echo json_encode([
    'beforePest' => $beforePest,
    'vendors' => $GLOBALS['mutationAutoloadVendors'],
    'loader' => $loader->origin,
    'class' => MutationAutoloadFixture\Dependency\Origin::source(),
    'function' => MutationAutoloadFixture\Testbench\source(),
    'packageFunction' => function_exists('MutationAutoloadFixture\\Testbench\\in_parallel_testing')
        ? MutationAutoloadFixture\Testbench\in_parallel_testing() : null,
    'helpers' => [
        MutationAutoloadFixture\Attachments\Tests\Helper::source(),
        MutationAutoloadFixture\Attachments\Tests\ExtraHelper::source(),
        MutationAutoloadFixture\Poll\Tests\Helper::source(),
    ],
    'originalRuns' => $GLOBALS['mutationAutoloadOriginalRuns'] ?? 0,
    'events' => $GLOBALS['mutationAutoloadEvents'],
], JSON_THROW_ON_ERROR);
PHP);
});

afterEach(function (): void {
    (new Filesystem)->remove($this->mutationAutoloadDirectory);
});

function runMutationAutoload(string $root, string|false $testDirectory, string|false $original = false, ?string $pestRoot = null): Process
{
    $process = new Process([
        PHP_BINARY, '-d', 'auto_prepend_file='.$root.'/scripts/quality/mutation-autoload.php',
        $root.'/probe.php', $pestRoot ?? $root,
    ], $root, [
        'CHATOM_MUTATION_TEST_DIRECTORY' => $testDirectory,
        'CHATOM_MUTATION_ORIGINAL_PREPEND' => $original,
    ]);
    $process->run();

    return $process;
}

it('loads package classes and Composer functions exclusively from its own vendor', function (bool $rootVendor): void {
    $root = $this->mutationAutoloadRoot;

    if (! $rootVendor) {
        unlink($root.'/vendor/autoload.php');
    }
    $process = runMutationAutoload($root, $root.'/packages/attachments/tests', pestRoot: $root.'/packages/attachments');

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
    $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

    expect($result['beforePest'])->toBe(['package'])
        ->and($result['vendors'])->toBe(['package'])
        ->and($result['loader'])->toBe('package')
        ->and($result['class'])->toBe('package')
        ->and($result['function'])->toBe('package')
        ->and($result['packageFunction'])->toBeTrue()
        ->and($result['helpers'])->toBe(['attachments-tests', 'attachments-support', 'poll-tests'])
        ->and(file_exists($root.'/vendor/loaded'))->toBeFalse();
})->with(['root vendor present' => true, 'root vendor absent' => false]);

it('keeps root classes functions and shared development mappings on the root loader', function (string|false $directory): void {
    $root = $this->mutationAutoloadRoot;
    $process = runMutationAutoload($root, $directory === 'tests' ? $root.'/tests' : $directory);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
    $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

    expect($result['beforePest'])->toBe(['root'])
        ->and($result['vendors'])->toBe(['root'])
        ->and($result['loader'])->toBe('root')
        ->and($result['class'])->toBe('root')
        ->and($result['function'])->toBe('root')
        ->and($result['packageFunction'])->toBeNull()
        ->and($result['helpers'])->toBe(['attachments-tests', 'attachments-support', 'poll-tests'])
        ->and(file_exists($root.'/packages/attachments/vendor/loaded'))->toBeFalse();
})->with(['unset directory' => false, 'empty directory' => '', 'root tests' => 'tests']);

it('refuses a missing owning vendor before loading any fallback', function (): void {
    $root = $this->mutationAutoloadRoot;
    unlink($root.'/packages/attachments/vendor/autoload.php');
    $process = runMutationAutoload($root, $root.'/packages/attachments/tests', pestRoot: $root.'/packages/attachments');

    expect($process->getExitCode())->not->toBe(0)
        ->and($process->getErrorOutput().$process->getOutput())->toContain('Missing owning package autoload: '.$root.'/packages/attachments/vendor/autoload.php')
        ->and(file_exists($root.'/vendor/loaded'))->toBeFalse()
        ->and(file_exists($root.'/packages/attachments/vendor/loaded'))->toBeFalse();
});

it('honors the original prepend once before the selected vendor', function (bool $own): void {
    $root = $this->mutationAutoloadRoot;
    $owner = $own ? $root.'/packages/attachments' : $root;
    $origin = $own ? 'package' : 'root';
    $process = runMutationAutoload($root, $owner.'/tests', $root.'/original.php', $owner);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
    $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

    expect($result['originalRuns'])->toBe(1)
        ->and($result['events'])->toBe(['original', $origin])
        ->and($result['vendors'])->toBe([$origin]);
})->with(['root suite' => false, 'own suite' => true]);

it('ignores itself as the original prepend', function (): void {
    $root = $this->mutationAutoloadRoot;
    $process = runMutationAutoload($root, $root.'/tests', $root.'/scripts/quality/mutation-autoload.php');

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
    $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

    expect($result['originalRuns'])->toBe(0)
        ->and($result['events'])->toBe(['root']);
});

it('refuses test directories that do not identify a canonical package owner', function (string $path): void {
    $root = $this->mutationAutoloadRoot;
    $directory = str_replace(['{root}', '{other}'], [$root, $root.'-other'], $path);
    $process = runMutationAutoload($root, $directory);

    expect($process->getExitCode())->not->toBe(0)
        ->and($process->getErrorOutput().$process->getOutput())->toContain('Invalid mutation test directory: '.$directory)
        ->and(file_exists($root.'/vendor/loaded'))->toBeFalse()
        ->and(file_exists($root.'/packages/attachments/vendor/loaded'))->toBeFalse()
        ->and(file_exists($root.'-other/packages/attachments/vendor/loaded'))->toBeFalse();
})->with([
    'traversal between owners' => '{root}/packages/attachments/../poll/tests',
    'traversal outside project' => '{root}/../project-other/packages/attachments/tests',
    'foreign project with matching prefix' => '{other}/packages/attachments/tests',
    'nested tests' => '{root}/packages/attachments/tests/Feature',
    'missing manifest' => '{root}/packages/unowned/tests',
    'missing directory' => '{root}/packages/missing/tests',
    'root subset' => '{root}/tests/Unit',
    'relative directory' => 'packages/attachments/tests',
]);

it('refuses package ownership through a symlink to another project', function (string $path): void {
    $root = $this->mutationAutoloadRoot;
    (new Filesystem)->remove($root.'/packages/attachments'.$path);
    (new Filesystem)->symlink($root.'-other/packages/attachments'.$path, $root.'/packages/attachments'.$path);
    $process = runMutationAutoload($root, $root.'/packages/attachments/tests');

    expect($process->getExitCode())->not->toBe(0)
        ->and($process->getErrorOutput().$process->getOutput())->toContain('Invalid mutation test directory: ')
        ->and(file_exists($root.'/vendor/loaded'))->toBeFalse()
        ->and(file_exists($root.'/packages/attachments/vendor/loaded'))->toBeFalse()
        ->and(file_exists($root.'-other/packages/attachments/vendor/loaded'))->toBeFalse();
})->with(['package symlink' => '', 'tests symlink' => '/tests']);
