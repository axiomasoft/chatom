<?php

declare(strict_types=1);

namespace ChatomTooling\Quality;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Runner\Version;
use RuntimeException;
use Symfony\Component\Process\Process;

final class MutationSelfTest
{
    public static function run(string $root, string $output): array
    {
        $coverage = new MutationCoverage($root);
        $directory = $output.'/self-test-'.bin2hex(random_bytes(6));

        try {
            foreach (['src/Internal', 'package-tests', 'root-tests', 'coverage/package', 'coverage/root', 'mutation'] as $path) {
                $coverage->directory($directory.'/'.$path);
            }
            $fixtures = [
                'Covered' => 'public static function next(int $value): int { return $value + 1; }',
                'RootOnly' => 'public static function next(int $value): int { return $value + 2; }',
                'Escaped' => 'public static function next(int $value): int { return $value + 3; }',
                'Uncovered' => 'public static function next(int $value): int { return $value + 4; }',
            ];
            foreach ($fixtures as $class => $body) {
                file_put_contents($directory.'/src/'.($class === 'RootOnly' ? 'Internal/' : '').$class.'.php', "<?php\ndeclare(strict_types=1);\nnamespace ChatomMutationFixture;\nfinal class ".$class." {\n".str_replace(['{ ', '; }'], ["{\n", ";\n}"], $body)."\n}\n");
            }
            $bootstrap = $directory.'/bootstrap.php';
            file_put_contents($bootstrap, '<?php require '.var_export($root.'/scripts/quality/mutation-bootstrap.php', true).'; foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__."/src")) as $file) { if ($file->isFile() && $file->getExtension() === "php") { require_once $file->getPathname(); } }');
            foreach (['package', 'root'] as $suite) {
                file_put_contents($directory.'/'.$suite.'-tests/Pest.php', '<?php beforeEach(function (): void { expect(true)->toBeTrue(); });');
            }
            // Class assertions alone deliberately leave arithmetic mutants observable but alive.
            file_put_contents($directory.'/package-tests/PackageTest.php', '<?php it("kills owning arithmetic", function (): void { expect(\ChatomMutationFixture\Covered::next(2))->toBe(3); }); it("leaves an assertion gap", function (): void { expect(\ChatomMutationFixture\Escaped::next(2))->toBeInt(); });');
            file_put_contents($directory.'/root-tests/IntegrationTest.php', '<?php it("covers root-only integration", function (): void { expect(\ChatomMutationFixture\RootOnly::next(2))->toBe(4); });');
            $sourceFiles = MutationPlan::phpFiles($directory.'/src');
            $identity = hash('sha256', implode('', array_map(file_get_contents(...), $sourceFiles)));
            $parts = [];
            foreach (['package', 'root'] as $suite) {
                $part = $directory.'/coverage/'.$suite;
                $sources = $suite === 'root' ? [$directory.'/src/Internal/RootOnly.php'] : [$directory.'/src'];
                $config = $coverage->config($part, [$directory.'/'.$suite.'-tests'], $sources, $bootstrap);
                $coverage->runSuite($config, $directory.'/'.$suite.'-tests', $part, $directory.'/src');
                $parts[] = $part;
            }
            $coverage->merge($parts, $directory.'/coverage', [$directory.'/src'], $identity);
            $coverage->verify($directory.'/coverage', $identity);
            self::rejects(static fn () => $coverage->verify($directory.'/coverage', 'stale'), 'stale coverage');
            $runner = new MutationRunner($root, $output);
            $config = $coverage->config($directory.'/mutation', [$directory.'/package-tests', $directory.'/root-tests'], [$directory.'/src'], $bootstrap);
            $env = ['CHATOM_MUTATION_TEST_DIRECTORY' => $directory.'/package-tests', 'CHATOM_MUTATION_PEST_ROOTS' => json_encode([$directory.'/package-tests', $directory.'/root-tests'], JSON_THROW_ON_ERROR), 'XDEBUG_MODE' => 'off'];
            $exit = $runner->infect('core', $directory.'/mutation', dirname($config), $directory.'/coverage', $sourceFiles, [1, 1], 2, $env, $directory.'/src');

            if ($exit !== 0) {
                throw new RuntimeException('Real Infection self-test failed ('.$exit.'): '.$directory.'/mutation/infection.log');
            }
            $report = MutationPlan::json($directory.'/mutation/infection.json');
            $scores = MutationReport::scores($report);

            if ($scores['killed'] < 1 || $scores['escaped'] < 1 || $scores['uncovered'] < 1 || $scores['errors'] !== 0 || $scores['timeouts'] !== 0 || $scores['msi'] >= $scores['coveredMsi']) {
                throw new RuntimeException('Self-test failed to prove killed/escaped/uncovered mutants: '.json_encode($scores));
            }
            $killedPaths = array_column(array_column($report['killed'], 'mutator'), 'originalFilePath');

            if (! in_array($directory.'/src/Internal/RootOnly.php', $killedPaths, true) || ! in_array($directory.'/src/Covered.php', $killedPaths, true)) {
                throw new RuntimeException('Owning/root merged coverage interception failed');
            }
            $version = new Process([PHP_BINARY, $root.'/scripts/quality/pest-infection.php', '--version'], $root);
            $version->mustRun();

            if (! str_contains($version->getOutput(), 'PHPUnit '.Version::id())) {
                throw new RuntimeException('Version negotiation failed');
            }
            $negative = $directory.'/negative';
            $negativeConfig = $coverage->config($negative, [$directory.'/package-tests'], [$directory.'/src'], $bootstrap);
            file_put_contents($directory.'/package-tests/FailureTest.php', '<?php it("refuses the broken original suite", function (): void { expect(1)->toBe(2); });');
            self::rejects(static fn () => $coverage->runSuite($negativeConfig, $directory.'/package-tests', $negative, $directory.'/src'), 'broken original suite');

            if (! str_contains(file_get_contents($negative.'/original-suite.log'), 'FAILURES! (Pest bridge)')) {
                throw new RuntimeException('Bridge failed to retain failure output');
            }

            return ['directory' => $directory, 'fingerprint' => $identity, 'scores' => $scores, 'mergedParts' => 2, 'controls' => ['root and package mutants killed', 'escaped arithmetic survived', 'uncovered source counted', 'stale coverage refused', 'broken original suite refused', 'PHPUnit version bridge']];
        } finally {
            (new Filesystem)->deleteDirectory($directory);
        }
    }

    private static function rejects(callable $operation, string $name): void
    {
        try {
            $operation();
        } catch (RuntimeException) {
            return;
        }

        throw new RuntimeException('Negative control did not refuse '.$name);
    }
}
