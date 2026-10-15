<?php

declare(strict_types=1);

namespace ChatomTooling\Quality;

use JsonSchema\Validator;
use RuntimeException;
use Symfony\Component\Process\Process;

final class MutationRunner
{
    public function __construct(private readonly string $root, private readonly string $output) {}

    public static function defaultThreads(): int
    {
        $cpus = (int) trim((string) @shell_exec('nproc 2>/dev/null'));

        return max(2, min(8, $cpus));
    }

    /** The unit's own infection.json5, or the one of the package that ships a module (a module has no composer.json of its own). */
    private function infectionConfig(string $package): string
    {
        $directory = $this->root.'/'.(new MutationPlan($this->root))->unitDirectory($package);

        while (! is_file($directory.'/infection.json5') && $directory !== $this->root && dirname($directory) !== $directory) {
            $directory = dirname($directory);
        }

        return $directory.'/infection.json5';
    }

    public function configCheck(): array
    {
        $plan = new MutationPlan($this->root);
        $inventory = $plan->inventory();
        MutationReport::ledger($this->root);
        $schema = json_decode(file_get_contents($this->root.'/vendor/infection/infection/resources/schema.json'));
        $packages = [];
        foreach ($plan->packages() as $package => $manifest) {
            if (MutationPlan::phpFiles($this->root.'/'.$plan->unitDirectory($package).'/src') === []) {
                if ($package !== 'full' || $manifest['type'] !== 'metapackage') {
                    throw new RuntimeException('Unexpected empty package: '.$package);
                }
                $packages[$package] = 'N/A: metapackage has no PHP source';

                continue;
            }
            $path = $this->infectionConfig($package);
            $config = MutationPlan::json($path);
            $validator = new Validator;
            $object = json_decode(file_get_contents($path));
            $validator->validate($object, $schema);

            if (! $validator->isValid()) {
                throw new RuntimeException('Infection schema rejected '.$path);
            }

            if ($config['source'] !== ['directories' => ['src']] || $config['testFramework'] !== 'phpunit' || $config['phpUnit']['customPath'] !== '../../scripts/quality/pest-infection.php' || $config['mutators'] !== ['@default' => true] || $config['timeout'] !== 10 || $config['threads'] !== 2 || [$config['minMsi'], $config['minCoveredMsi']] !== MutationPlan::THRESHOLDS['general']) {
                throw new RuntimeException('Owning config policy mismatch: '.$package);
            }
            $packages[$package] = count(array_filter($inventory, static fn (array $row): bool => $row['package'] === $package));
        }

        return ['files' => count($inventory), 'packages' => $packages];
    }

    public function coverage(string $package): string
    {
        $plan = new MutationPlan($this->root);
        $identity = $plan->fingerprint($package);
        $directory = $this->output.'/'.$package.'/coverage/'.$identity;
        $coverage = new MutationCoverage($this->root, $this->output.'/_shared');

        if (is_file($directory.'/identity.json')) {
            $coverage->verify($directory, $identity);
        } else {
            $coverage->collect($package, $directory, $identity);
        }

        return $directory;
    }

    /** @param array<string, mixed> $scope */
    public function run(array $scope, int $threads = 2): array
    {
        if ($threads < 1) {
            throw new RuntimeException('Threads must be positive');
        }
        $plan = new MutationPlan($this->root);
        $package = $scope['package'];
        $directory = $this->reportDirectory($scope);
        $coverage = new MutationCoverage($this->root);
        $coverage->directory($directory);

        if ($scope['declarative']) {
            $receipt = ['fingerprint' => $scope['fingerprint'], 'reason' => 'N/A: exact checked declarations only', 'files' => $scope['files']];
            file_put_contents($directory.'/na.json', json_encode($receipt, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return $receipt;
        }
        $coverageDirectory = $this->coverage($package);
        $coverage->verify($coverageDirectory, $plan->fingerprint($package));
        $suites = $coverage->suites($package);
        $tests = array_merge(...array_column($suites, 'tests'));
        $config = $coverage->config($directory, $tests, [$this->root.'/'.$plan->unitDirectory($package).'/src']);
        $env = ['CHATOM_MUTATION_TEST_DIRECTORY' => $this->root.'/tests', 'CHATOM_MUTATION_PEST_ROOTS' => json_encode(array_column($suites, 'testDirectory'), JSON_THROW_ON_ERROR), 'XDEBUG_MODE' => 'off'];
        $exit = $this->infect($package, $directory, dirname($config), $coverageDirectory, $scope['files'], $scope['thresholds'], $threads, $env);
        $identity = ['fingerprint' => $scope['fingerprint'], 'coverageFingerprint' => $plan->fingerprint($package), 'initialSuiteExit' => 0, 'infectionExit' => $exit, 'reportSha256' => is_file($directory.'/infection.json') ? hash_file('sha256', $directory.'/infection.json') : null, 'files' => $scope['files']];
        file_put_contents($directory.'/identity.json', json_encode($identity, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        return MutationReport::check($directory.'/infection.json', $scope['fingerprint'], $scope['thresholds']);
    }

    /** @param list<string> $files
     * @param  array{0: int, 1: int}  $thresholds
     * @param  array<string, string>  $env
     */
    public function infect(string $package, string $directory, string $configDirectory, string $coverageDirectory, array $files, array $thresholds, int $threads, array $env, ?string $sourceDirectory = null): int
    {
        $ownConfig = MutationPlan::json($this->infectionConfig($package));
        $ownConfig['source'] = ['directories' => [$sourceDirectory ?? $this->root.'/'.(new MutationPlan($this->root))->unitDirectory($package).'/src']];
        $ownConfig['phpUnit'] = ['customPath' => $this->root.'/scripts/quality/pest-infection.php', 'configDir' => $configDirectory];
        $ownConfig['logs'] = ['json' => $directory.'/infection.json', 'summary' => $directory.'/summary.log', 'text' => $directory.'/mutations.log'];
        $ownConfig['tmpDir'] = $directory.'/tmp';
        $ownConfig['minMsi'] = $thresholds[0];
        $ownConfig['minCoveredMsi'] = $thresholds[1];
        file_put_contents($directory.'/infection.json5', json_encode($ownConfig, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        $absolute = array_map(fn (string $path): string => str_starts_with($path, '/') ? $path : $this->root.'/'.$path, $files);

        if ($files === [] || array_any($absolute, static fn (string $path): bool => str_contains($path, ','))) {
            throw new RuntimeException('Empty/ambiguous Infection file filter');
        }
        $args = [PHP_BINARY, '-d', 'memory_limit=2G', $this->root.'/vendor/bin/infection', '--configuration='.$directory.'/infection.json5', '--coverage='.$coverageDirectory, '--filter='.implode(',', $absolute), '--threads='.$threads, '--min-msi='.$thresholds[0], '--min-covered-msi='.$thresholds[1], '--with-uncovered', '--no-progress', '--no-interaction'];
        $process = new Process($args, $this->root, $env, timeout: null);
        $process->run();
        file_put_contents($directory.'/infection.log', $process->getOutput().$process->getErrorOutput());

        return $process->getExitCode() ?? 2;
    }

    /** @param array<string, mixed> $scope */
    public function reportDirectory(array $scope): string
    {
        return $this->output.'/'.$scope['package'].'/'.$scope['zone'].'/'.$scope['fingerprint'];
    }

    /** @param array<string, mixed> $scope */
    public function check(array $scope): array
    {
        $directory = $this->reportDirectory($scope);

        if ($scope['declarative']) {
            $na = MutationPlan::json($directory.'/na.json');

            if (($na['fingerprint'] ?? '') !== $scope['fingerprint'] || ($na['files'] ?? []) !== $scope['files']) {
                throw new RuntimeException('Missing/stale declaration N/A');
            }

            return $na;
        }

        $fingerprint = new MutationPlan($this->root)->fingerprint($scope['package']);
        new MutationCoverage($this->root)->verify($this->output.'/'.$scope['package'].'/coverage/'.$fingerprint, $fingerprint);
        $identity = MutationPlan::json($directory.'/identity.json');

        if (($identity['coverageFingerprint'] ?? '') !== $fingerprint) {
            throw new RuntimeException('Missing/stale report coverage fingerprint');
        }

        return MutationReport::check($directory.'/infection.json', $scope['fingerprint'], $scope['thresholds']);
    }
}
