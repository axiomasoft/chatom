<?php

declare(strict_types=1);

use ChatomTooling\Quality\MutationCoverage;
use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 3).'/scripts/quality/MutationPlan.php';
require_once dirname(__DIR__, 3).'/scripts/quality/MutationCoverage.php';

it('merges real parallel PCOV workers without losing executed or uncovered source and rejects invalid reports', function (): void {
    $root = dirname(__DIR__, 3);
    $fixture = sys_get_temp_dir().'/chatom-parallel-coverage-'.bin2hex(random_bytes(8));
    $files = new Filesystem;
    $files->ensureDirectoryExists($fixture, 0700);

    try {
        foreach (['scripts/quality', 'tests', 'pids', 'packages/sample/src'] as $directory) {
            $files->ensureDirectoryExists($fixture.'/'.$directory);
        }
        symlink($root.'/vendor', $fixture.'/vendor');
        copy($root.'/composer.json', $fixture.'/composer.json');
        foreach (['pest-infection.php', 'mutation-autoload.php', 'mutation-bootstrap.php'] as $script) {
            copy($root.'/scripts/quality/'.$script, $fixture.'/scripts/quality/'.$script);
        }
        file_put_contents($fixture.'/packages/sample/composer.json', '{"name":"proof/sample","autoload-dev":{}}');
        file_put_contents($fixture.'/tests/Pest.php', '<?php');
        $source = $fixture.'/packages/sample/src';
        foreach (['Left' => 41, 'Right' => 82, 'Untouched' => 123] as $class => $value) {
            file_put_contents($source.'/'.$class.'.php', "<?php\nnamespace ParallelCoverageFixture;\nfinal class {$class}\n{\n    public static function value(): int\n    {\n        \$value = {$value};\n        return \$value + 1;\n    }\n}\n");
        }
        file_put_contents($fixture.'/bootstrap.php', <<<'PHP'
<?php
file_put_contents(__DIR__.'/pids/bootstrap.jsonl', json_encode([
    'pid' => getmypid(), 'entry' => basename($_SERVER['argv'][0]), 'memory' => ini_get('memory_limit'),
])."\n", FILE_APPEND | LOCK_EX);
require __DIR__.'/scripts/quality/mutation-bootstrap.php';
foreach (glob(__DIR__.'/packages/sample/src/*.php') as $file) { require_once $file; }
PHP);
        file_put_contents($fixture.'/phpunit.xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<phpunit bootstrap="bootstrap.php" executionOrder="random" failOnWarning="true" failOnRisky="true" failOnEmptyTestSuite="true">
  <testsuites><testsuite name="Fixture"><directory>tests</directory></testsuite></testsuites>
  <source><include><directory>packages/sample/src</directory></include></source>
  <php><ini name="memory_limit" value="2G"/><env name="APP_ENV" value="testing" force="true"/></php>
</phpunit>
XML);
        $test = <<<'PHP'
<?php
it('covers #CLASS# in a distinct worker', function (): void {
    expect(\ParallelCoverageFixture\#CLASS#::value())->toBe(#EXPECTED#);
    $root = dirname(__DIR__);
    file_put_contents($root.'/pids/#CLASS#.json', json_encode([
        'pid' => getmypid(), 'token' => getenv('TEST_TOKEN'),
        'pcov' => ini_get('pcov.enabled'), 'source' => ini_get('pcov.directory'),
        'memory' => ini_get('memory_limit'), 'prepend' => ini_get('auto_prepend_file'),
        'loader' => in_array($root.'/scripts/quality/mutation-autoload.php', get_included_files(), true),
    ]));
    $deadline = microtime(true) + 8;
    while (! is_file($root.'/pids/#OTHER#.json') && microtime(true) < $deadline) {
        usleep(1000);
    }
    expect(is_file($root.'/pids/#OTHER#.json'))->toBeTrue();
});
PHP;
        foreach (['Left' => ['Right', 42], 'Right' => ['Left', 83]] as $class => [$other, $expected]) {
            file_put_contents($fixture.'/tests/'.$class.'Test.php', str_replace(['#CLASS#', '#OTHER#', '#EXPECTED#'], [$class, $other, (string) $expected], $test));
        }
        $coverage = new MutationCoverage($fixture);
        $part = $fixture.'/out/positive';
        $config = $coverage->rootConfig($fixture.'/phpunit.xml', $part);
        $coverage->runSuite($config, $fixture.'/tests', $part, $source, workers: 2);
        $observations = array_map(
            static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            file($fixture.'/pids/bootstrap.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES),
        );
        $coordinators = array_values(array_filter($observations, static fn (array $entry): bool => $entry['entry'] === 'pest'));
        $bootWorkers = array_values(array_filter($observations, static fn (array $entry): bool => $entry['entry'] === 'worker.php'));
        expect($coordinators)->toHaveCount(1)
            ->and($coordinators[0]['memory'])->toBe('6G')
            ->and($bootWorkers)->toHaveCount(2)
            ->and(array_column($bootWorkers, 'memory'))->toBe(['2G', '2G']);
        $workers = [];
        foreach (['Left', 'Right'] as $class) {
            $workers[$class] = json_decode(file_get_contents($fixture.'/pids/'.$class.'.json'), true, flags: JSON_THROW_ON_ERROR);
            expect($workers[$class])->toMatchArray([
                'pcov' => '1', 'source' => $source, 'memory' => '2G',
                'prepend' => $fixture.'/scripts/quality/mutation-autoload.php', 'loader' => true,
            ]);
        }
        expect($workers['Left']['pid'])->not->toBe($workers['Right']['pid']);
        $serialized = require $part.'/coverage.php';
        $counts = [];
        foreach ($serialized['codeCoverage']->lineCoverage() as $path => $lines) {
            $counts[basename($path)] = [
                'executable' => count(array_filter($lines, static fn ($hits): bool => $hits !== null)),
                'covered' => count(array_filter($lines, static fn ($hits): bool => is_array($hits) && $hits !== [])),
            ];
        }
        ksort($counts);
        expect($counts)->toBe([
            'Left.php' => ['executable' => 2, 'covered' => 2],
            'Right.php' => ['executable' => 2, 'covered' => 2],
            'Untouched.php' => ['executable' => 2, 'covered' => 0],
        ]);
        $previousTestDirectory = getenv('CHATOM_MUTATION_TEST_DIRECTORY');
        putenv('CHATOM_MUTATION_TEST_DIRECTORY='.$fixture.'/tests');

        try {
            $coverage->merge([$part], $fixture.'/out/merged', [$source], 'parallel-proof');
        } finally {
            putenv($previousTestDirectory === false
                ? 'CHATOM_MUTATION_TEST_DIRECTORY'
                : 'CHATOM_MUTATION_TEST_DIRECTORY='.$previousTestDirectory);
        }
        expect(getenv('CHATOM_MUTATION_TEST_DIRECTORY'))->toBe($previousTestDirectory);
        $coverage->verify($fixture.'/out/merged', 'parallel-proof');
        $document = new DOMDocument;
        expect($document->load($fixture.'/out/merged/clover.xml', LIBXML_NONET))->toBeTrue();
        $metrics = new DOMXPath($document)->query('/coverage/project/metrics')->item(0);
        expect($metrics)->toBeInstanceOf(DOMElement::class)
            ->and((int) $metrics->getAttribute('statements'))->toBe(6)
            ->and((int) $metrics->getAttribute('coveredstatements'))->toBe(4);

        $missing = $fixture.'/out/missing';
        $coverage->directory($missing);
        copy($part.'/junit.xml', $missing.'/junit.xml');
        expect(fn () => $coverage->merge([$missing], $fixture.'/out/missing-merge', [$source], 'missing'))
            ->toThrow(RuntimeException::class, 'Missing serialized coverage/JUnit');

        $partial = $fixture.'/out/partial';
        $coverage->directory($partial);
        copy($part.'/junit.xml', $partial.'/junit.xml');
        copy($part.'/test-root.txt', $partial.'/test-root.txt');
        $corrupted = require $part.'/coverage.php';
        $lines = $corrupted['codeCoverage']->lineCoverage();
        foreach (array_keys($lines) as $path) {
            if (basename($path) === 'Untouched.php') {
                unset($lines[$path]);
            }
        }
        $corrupted['codeCoverage']->setLineCoverage($lines);
        $header = strtok(file_get_contents($part.'/coverage.php'), "\n");
        file_put_contents($partial.'/coverage.php', $header."\nreturn unserialize(".var_export(serialize($corrupted), true).');');
        expect(fn () => $coverage->merge([$partial], $fixture.'/out/partial-merge', [$source], 'partial'))
            ->toThrow(RuntimeException::class, 'Missing executable source coverage: '.$source.'/Untouched.php');

        foreach (glob($fixture.'/pids/*.json') as $path) {
            unlink($path);
        }
        file_put_contents($fixture.'/tests/FailureTest.php', '<?php it("fails the original suite", function (): void { expect(1)->toBe(2); });');
        $negative = $fixture.'/out/negative';
        $negativeConfig = $coverage->config($negative, [$fixture.'/tests'], [$source], $fixture.'/bootstrap.php');
        expect(fn () => $coverage->runSuite($negativeConfig, $fixture.'/tests', $negative, $source, workers: 2))
            ->toThrow(RuntimeException::class, 'Original suite failed');
        expect(fn () => $coverage->merge([$negative], $fixture.'/out/negative-merge', [$source], 'negative'))
            ->toThrow(RuntimeException::class, 'Failed/unmapped original JUnit testcase');
        expect(new ReflectionMethod(MutationCoverage::class, 'runSuite')->getParameters()[4]->getDefaultValue())->toBe(1);
    } finally {
        $files->deleteDirectory($fixture);
    }
})->skip(! extension_loaded('pcov'), 'PCOV is unavailable')->group('database-free');

it('bounds ordinary bridge runs and opts coverage into the coordinator limit', function (): void {
    $root = dirname(__DIR__, 3);
    $fixture = sys_get_temp_dir().'/chatom-bridge-memory-'.bin2hex(random_bytes(8));
    $files = new Filesystem;
    $files->ensureDirectoryExists($fixture.'/scripts/quality', 0700);
    $files->ensureDirectoryExists($fixture.'/vendor/bin');

    try {
        copy($root.'/scripts/quality/pest-infection.php', $fixture.'/scripts/quality/pest-infection.php');
        file_put_contents($fixture.'/vendor/autoload.php', '<?php require '.var_export($root.'/vendor/autoload.php', true).';');
        file_put_contents($fixture.'/scripts/quality/mutation-autoload.php', '<?php');
        file_put_contents($fixture.'/vendor/bin/pest', '<?php echo "PEST_MEMORY=".ini_get("memory_limit")." ARGS=".json_encode($argv)."\\n";');
        foreach ([['-1', false, '2G'], ['128M', false, '2G'], ['6G', true, '6G']] as [$parentLimit, $parallel, $expected]) {
            $command = [PHP_BINARY, '-d', 'memory_limit='.$parentLimit, $fixture.'/scripts/quality/pest-infection.php'];

            if ($parallel) {
                $command[] = '--chatom-parallel-coverage';
            }
            $process = new Process($command, $fixture);
            $process->mustRun();
            expect($process->getOutput())->toContain('PEST_MEMORY='.$expected)
                ->not->toContain('--chatom-parallel-coverage');
        }
    } finally {
        $files->deleteDirectory($fixture);
    }
})->group('database-free');
