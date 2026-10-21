<?php

declare(strict_types=1);

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    $this->packageCheckRoot = sys_get_temp_dir().'/chatom-package-checks-'.bin2hex(random_bytes(8));
    $files = new Filesystem;
    $files->mkdir([$this->packageCheckRoot.'/scripts', $this->packageCheckRoot.'/bin', $this->packageCheckRoot.'/tests/Arch']);
    $versions = array_fill_keys(['core', 'poll', 'voice-message', 'attachments', 'webhooks', 'testkit', 'forum'], '1.0.0');
    $versions['poll'] = '1.2.3';
    $files->dumpFile($this->packageCheckRoot.'/composer.json', json_encode(['extra' => ['chatom' => ['packages' => $versions]]], JSON_THROW_ON_ERROR));

    foreach (['core', 'poll', 'voice-message', 'attachments', 'webhooks', 'testkit', 'forum'] as $package) {
        $files->mkdir([$this->packageCheckRoot.'/packages/'.$package.'/src', $this->packageCheckRoot.'/packages/'.$package.'/tests']);
        $name = $package === 'core' ? 'axiomasoft/chatom' : 'axiomasoft/chatom-'.$package;
        $files->dumpFile($this->packageCheckRoot.'/packages/'.$package.'/composer.json', json_encode(['name' => $name], JSON_THROW_ON_ERROR));
    }

    foreach (['test-packages.sh', 'test-quality-packages.sh', 'deferred-checks.sh'] as $script) {
        $files->copy(dirname(__DIR__, 3).'/scripts/'.$script, $this->packageCheckRoot.'/scripts/'.$script);
    }
    $files->copy(dirname(__DIR__, 3).'/tests/Arch/deferred-checks.json', $this->packageCheckRoot.'/tests/Arch/deferred-checks.json');
    $this->staleCoreDeferral = [
        'id' => 'p35-core-composer-deps',
        'package' => 'axiomasoft/chatom',
        'check' => 'isolated-composer-resolution',
        'status' => 'deferred',
        'blocked_by' => 'P3.6',
        'owner' => 'package-migration',
        'required_by' => 'G3',
    ];
    $files->dumpFile($this->packageCheckRoot.'/bin/composer', <<<'BASH'
#!/usr/bin/env bash
package="$(basename "$PWD")"
printf '%s:%s\n' "$package" "$*" >> "$PACKAGE_CHECK_LOG"
if [[ -n "${COMPOSER_ROOT_VERSION:-}" ]]; then printf '%s:%s\n' "$package" "$COMPOSER_ROOT_VERSION" >> "${PACKAGE_CHECK_LOG}.versions"; fi
if [ "${COMPOSER_STUB_FAIL:-}" = "$package:$1" ]; then
    exit 17
fi
BASH);
    $files->chmod($this->packageCheckRoot.'/bin/composer', 0700);
});

afterEach(function (): void {
    (new Filesystem)->remove($this->packageCheckRoot);
});

/**
 * @param  array<string, string>  $environment
 * @param  list<string>  $arguments
 */
function runPackageCheckScript(string $directory, string $script, array $environment = [], array $arguments = []): Process
{
    $process = new Process(['bash', 'scripts/'.$script, ...$arguments], $directory, $environment + [
        'PATH' => $directory.'/bin'.PATH_SEPARATOR.(getenv('PATH') ?: ''),
        'PACKAGE_CHECK_LOG' => $directory.'/commands.log',
        'CHATOM_TEST_PACKAGES' => 'core,poll,voice-message,attachments,webhooks',
        'CHATOM_TEST_SUITE' => '',
    ]);
    $process->run();

    return $process;
}

test('package gate checks dependencies for every selected package including core', function (string $script, array $arguments): void {
    $process = runPackageCheckScript($this->packageCheckRoot, $script, arguments: $arguments);
    $commands = file($this->packageCheckRoot.'/commands.log', FILE_IGNORE_NEW_LINES);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput());

    foreach (['attachments', 'core', 'poll', 'voice-message', 'webhooks'] as $package) {
        expect($commands)->toContain($package.':validate --no-interaction', $package.':test', $package.':deps');
    }

    expect($commands)->toHaveCount(20)
        ->and(implode("\n", $commands))->not->toContain('testkit:')
        ->and($process->getOutput())->toContain('p35-core-composer-deps: running')
        ->and($process->getOutput())->not->toContain('p35-core-composer-deps: deferred');
})->with([
    'package runner' => ['test-packages.sh', []],
    'CI quality wrapper' => ['test-quality-packages.sh', ['--packages=core,poll,voice-message,attachments,webhooks']],
]);

test('package gate preserves Composer and test failures and stops before the next package', function (string $command): void {
    $process = runPackageCheckScript($this->packageCheckRoot, 'test-packages.sh', ['COMPOSER_STUB_FAIL' => 'attachments:'.$command]);

    expect($process->getExitCode())->toBe(17)
        ->and(file_get_contents($this->packageCheckRoot.'/commands.log'))->not->toContain('core:');
})->with(['validate', 'install', 'test', 'deps']);

test('package categories use directory paths when the package suite has another name', function (string $suite): void {
    $files = new Filesystem;
    $manifests = glob($this->packageCheckRoot.'/packages/*/composer.json') ?: [];

    foreach ($manifests as $manifest) {
        $directory = dirname($manifest);
        $files->mkdir($directory.'/tests/'.$suite);
        $files->dumpFile($directory.'/phpunit.xml', '<phpunit failOnEmptyTestSuite="true"><testsuites><testsuite name="Package"><directory>tests</directory></testsuite></testsuites></phpunit>');
    }

    $process = runPackageCheckScript($this->packageCheckRoot, 'test-packages.sh', [
        'CHATOM_TEST_PACKAGES' => 'all',
        'CHATOM_TEST_SUITE' => $suite,
    ]);
    $commands = file($this->packageCheckRoot.'/commands.log', FILE_IGNORE_NEW_LINES);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput());

    foreach ($manifests as $manifest) {
        $package = basename(dirname($manifest));
        expect($commands)->toContain($package.':test -- tests/'.$suite, $package.':deps');
    }

    expect(implode("\n", $commands))->not->toContain('--testsuite=');
})->with(['Feature', 'Unit']);

test('named package categories retain all configured directories even without a matching directory', function (string $suite, bool $matchingDirectory): void {
    $files = new Filesystem;
    $directory = $this->packageCheckRoot.'/packages/core';
    $files->mkdir([$directory.'/tests/Nested/'.$suite, $directory.'/tests/Endpoints']);
    $files->dumpFile($directory.'/phpunit.xml', '<phpunit failOnEmptyTestSuite="true"><testsuites><testsuite name="'.$suite.'"><directory>tests/Nested/'.$suite.'</directory><directory>tests/Endpoints</directory></testsuite></testsuites></phpunit>');

    if ($matchingDirectory) {
        $files->mkdir($directory.'/tests/'.$suite);
    }

    $process = runPackageCheckScript($this->packageCheckRoot, 'test-packages.sh', [
        'CHATOM_TEST_PACKAGES' => 'core',
        'CHATOM_TEST_SUITE' => $suite,
    ]);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and(file($this->packageCheckRoot.'/commands.log', FILE_IGNORE_NEW_LINES))->toContain('core:test -- --testsuite='.$suite, 'core:deps');
})->with(['Feature', 'Unit'])->with([true, false]);

test('a missing package category skips tests while retaining the dependency check', function (): void {
    $files = new Filesystem;
    $files->dumpFile($this->packageCheckRoot.'/packages/testkit/phpunit.xml', '<phpunit><testsuites><testsuite name="Unit"><directory>tests/Unit</directory></testsuite></testsuites></phpunit>');
    $process = runPackageCheckScript($this->packageCheckRoot, 'test-packages.sh', [
        'CHATOM_TEST_PACKAGES' => 'testkit',
        'CHATOM_TEST_SUITE' => 'Feature',
    ]);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and(file($this->packageCheckRoot.'/commands.log', FILE_IGNORE_NEW_LINES))->toBe([
            'testkit:validate --no-interaction',
            'testkit:install --no-interaction --no-progress -q',
            'testkit:deps',
        ]);
});

test('package category failures still stop before the next package', function (bool $namedSuite): void {
    $files = new Filesystem;
    $directory = $this->packageCheckRoot.'/packages/attachments';
    $files->mkdir($directory.'/tests/Feature');
    $name = $namedSuite ? 'Feature' : 'Attachments';
    $files->dumpFile($directory.'/phpunit.xml', '<phpunit><testsuites><testsuite name="'.$name.'"><directory>tests/Feature</directory></testsuite></testsuites></phpunit>');
    $process = runPackageCheckScript($this->packageCheckRoot, 'test-packages.sh', [
        'CHATOM_TEST_SUITE' => 'Feature',
        'COMPOSER_STUB_FAIL' => 'attachments:test',
    ]);

    expect($process->getExitCode())->toBe(17)
        ->and(file_get_contents($this->packageCheckRoot.'/commands.log'))->not->toContain('core:', 'attachments:deps');
})->with([true, false]);

test('dependency failure in any selected package fails the package gate', function (string $package): void {
    $process = runPackageCheckScript($this->packageCheckRoot, 'test-packages.sh', ['COMPOSER_STUB_FAIL' => $package.':deps']);

    expect($process->getExitCode())->toBe(17)
        ->and(file($this->packageCheckRoot.'/commands.log', FILE_IGNORE_NEW_LINES))->toContain($package.':deps');
})->with(['core', 'poll', 'voice-message', 'webhooks']);

test('package gate runs core dependencies even with a stale deferral', function (string $script, array $arguments, int $exit): void {
    file_put_contents($this->packageCheckRoot.'/tests/Arch/deferred-checks.json', json_encode([$this->staleCoreDeferral], JSON_THROW_ON_ERROR));
    $environment = $exit === 0 ? [] : ['COMPOSER_STUB_FAIL' => 'core:deps'];
    $process = runPackageCheckScript($this->packageCheckRoot, $script, $environment, $arguments);

    expect($process->getExitCode())->toBe($exit, $process->getErrorOutput())
        ->and(file($this->packageCheckRoot.'/commands.log', FILE_IGNORE_NEW_LINES))->toContain('core:deps')
        ->and($process->getOutput())->not->toContain('p35-core-composer-deps: deferred');
})->with([
    'final gate fails' => ['test-packages.sh', [], 17],
    'final gate passes' => ['test-packages.sh', [], 0],
    'CI quality wrapper fails' => ['test-quality-packages.sh', ['--packages=core,poll,voice-message,attachments,webhooks'], 17],
    'CI quality wrapper passes' => ['test-quality-packages.sh', ['--packages=core,poll,voice-message,attachments,webhooks'], 0],
]);

test('dependency check runs despite a stale deferral and preserves its result', function (int $exit): void {
    file_put_contents($this->packageCheckRoot.'/tests/Arch/deferred-checks.json', json_encode([$this->staleCoreDeferral], JSON_THROW_ON_ERROR));
    $environment = $exit === 0 ? [] : ['COMPOSER_STUB_FAIL' => 'core:deps'];
    $process = runPackageCheckScript($this->packageCheckRoot, 'deferred-checks.sh', $environment);

    expect($process->getExitCode())->toBe($exit, $process->getErrorOutput())
        ->and($process->getOutput())->toContain('p35-core-composer-deps: running')
        ->and($process->getOutput())->not->toContain('p35-core-composer-deps: deferred')
        ->and(file_get_contents($this->packageCheckRoot.'/commands.log'))->toBe("core:deps\n");
})->with(['Composer failure' => 17, 'Composer success' => 0]);

test('dependency check runs when its entry is no longer deferred and preserves its result', function (string $state, int $exit): void {
    $path = $this->packageCheckRoot.'/tests/Arch/deferred-checks.json';
    $entries = [$this->staleCoreDeferral];

    if ($state === 'removed') {
        $entries = [];
    } elseif ($state === 'unrelated') {
        $entries[0]['id'] = 'another-check';
    } else {
        $entries[0]['status'] = $state;
    }
    file_put_contents($path, json_encode($entries, JSON_THROW_ON_ERROR));
    $environment = $exit === 0 ? [] : ['COMPOSER_STUB_FAIL' => 'core:deps'];
    $process = runPackageCheckScript($this->packageCheckRoot, 'deferred-checks.sh', $environment);

    expect($process->getExitCode())->toBe($exit, $process->getErrorOutput())
        ->and($process->getOutput())->toContain('p35-core-composer-deps: running')
        ->and(file_get_contents($this->packageCheckRoot.'/commands.log'))->toBe("core:deps\n");
})->with([
    'removed entry fails' => ['removed', 17],
    'active entry fails' => ['active', 17],
    'unrelated deferral fails' => ['unrelated', 17],
    'successful check passes' => ['removed', 0],
]);

test('deferral rejects an incorrect or missing subject and mismatched approval metadata', function (string $field, ?string $value): void {
    $path = $this->packageCheckRoot.'/tests/Arch/deferred-checks.json';
    $entries = [$this->staleCoreDeferral];

    if ($value === null) {
        unset($entries[0][$field]);
    } else {
        $entries[0][$field] = $value;
    }
    file_put_contents($path, json_encode($entries, JSON_THROW_ON_ERROR));
    $process = runPackageCheckScript($this->packageCheckRoot, 'deferred-checks.sh');

    expect($process->getExitCode())->not->toBe(0)
        ->and($process->getErrorOutput())->toContain($field)
        ->and(file_exists($this->packageCheckRoot.'/commands.log'))->toBeFalse();
})->with([
    'wrong package' => ['package', 'acme/core'],
    'missing package' => ['package', null],
    'wrong check' => ['check', 'another-check'],
    'wrong blocker' => ['blocked_by', 'P3.7'],
    'missing blocker' => ['blocked_by', null],
    'wrong owner' => ['owner', 'another-owner'],
    'wrong checkpoint' => ['required_by', 'G4'],
]);

test('unreadable or invalid deferred ledger cannot turn a dependency check green', function (string $ledger): void {
    $path = $this->packageCheckRoot.'/tests/Arch/deferred-checks.json';

    if ($ledger === 'missing') {
        unlink($path);
    } else {
        file_put_contents($path, $ledger);
    }
    $process = runPackageCheckScript($this->packageCheckRoot, 'deferred-checks.sh');

    expect($process->getExitCode())->not->toBe(0)
        ->and(file_exists($this->packageCheckRoot.'/commands.log'))->toBeFalse();
})->with(['missing', '{', '{}', '[{"id":"p35-core-composer-deps","status":"deferred"},{"id":"p35-core-composer-deps","status":"deferred"}]']);

test('package runner exports each selected package version independently', function (): void {
    $process = runPackageCheckScript($this->packageCheckRoot, 'test-packages.sh', ['CHATOM_TEST_PACKAGES' => 'core,poll']);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and(file_get_contents($this->packageCheckRoot.'/commands.log.versions'))->toContain('core:1.0.0', 'poll:1.2.3');
});
