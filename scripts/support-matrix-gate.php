<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';
require_once __DIR__.'/release/package-metadata.php';

use Symfony\Component\Yaml\Yaml;

function loadMatrix(string $path): array
{
    $matrix = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

    if (($matrix['schema'] ?? '') !== 'chatom-support-matrix/v1') {
        throw new RuntimeException('Invalid support matrix schema');
    }

    return $matrix;
}

function checkManifests(string $root, array $matrix): array
{
    $errors = [];
    $lastPhp = (string) end($matrix['php']);
    [$phpMajor, $phpMinor] = array_map('intval', explode('.', $lastPhp));
    $php = '>='.$matrix['php'][0].' <'.$phpMajor.'.'.($phpMinor + 1);
    $laravel = implode('|', array_map(fn ($version) => '^'.$version.'.0', $matrix['laravel']));
    foreach ([$root.'/composer.json', ...glob($root.'/packages/*/composer.json')] as $path) {
        $manifest = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        if (($manifest['require']['php'] ?? null) !== $php) {
            $errors[] = "{$path}: PHP constraint must be {$php}";
        }
        foreach ($manifest['require'] ?? [] as $package => $constraint) {
            if ((str_starts_with($package, 'illuminate/') || $package === 'laravel/framework') && $constraint !== $laravel) {
                $errors[] = "{$path}: {$package} constraint must be {$laravel}";
            }
        }

        if (isset($manifest['require-dev']['orchestra/testbench'])
            && $manifest['require-dev']['orchestra/testbench'] !== implode('|', $matrix['testbench'])) {
            $errors[] = "{$path}: Testbench constraint differs from support matrix";
        }
    }

    return $errors;
}

function matrixSetEqual(array $actual, array $expected): bool
{
    $actual = array_map('strval', $actual);
    $expected = array_map('strval', $expected);
    sort($actual);
    sort($expected);

    return $actual === $expected;
}

/** @return list<string> */
function checkPackageMatrix(string $root, array $matrix): array
{
    $errors = [];
    $packages = array_map(static fn (string $path): string => basename(dirname($path)), glob($root.'/packages/*/composer.json') ?: []);
    $rows = $matrix['packages'] ?? [];
    $manifest = releaseJson($root.'/composer.json');

    if (! matrixSetEqual(array_keys($manifest['extra']['chatom']['packages'] ?? []), $packages)) {
        $errors[] = 'packages: release versions must cover exactly the published packages';
    }
    foreach ($packages as $slug) {
        try {
            releaseVersion($manifest, $slug);
        } catch (RuntimeException $error) {
            $errors[] = $error->getMessage();
        }
    }

    if (! matrixSetEqual(array_keys($rows), $packages)) {
        $errors[] = 'packages: support rows must cover exactly the published packages';
    }
    $databases = array_keys(array_filter($matrix['databases'], static fn (array $database): bool => $database['tier'] !== 'unsupported'));

    foreach ($rows as $slug => $row) {
        foreach (['php', 'laravel', 'databases'] as $axis) {
            $expected = $axis === 'databases' ? $databases : $matrix[$axis];

            if (! matrixSetEqual($row[$axis] ?? [], $expected)) {
                $errors[] = "packages: {$slug}.{$axis} differs from support matrix";
            }
        }
    }

    return $errors;
}

/**
 * Service images, matrix rows and tool versions of the jobs of one workflow against the support matrix.
 *
 * @param  array<string, array<string, mixed>>  $jobs
 * @return list<string>
 */
function checkJobVersions(array $jobs, string $label, array $matrix): array
{
    $errors = [];
    foreach ($jobs as $id => $job) {
        foreach ($job['services'] ?? [] as $service) {
            if (preg_match('/^(postgres|mysql):(.+)$/', $service['image'] ?? '', $match)
                && ! str_contains($match[2], '${{')
                && ! in_array($match[2], $matrix['databases'][$match[1] === 'postgres' ? 'pgsql' : 'mysql']['versions'], true)) {
                $errors[] = "{$label}: {$id} unsupported service image";
            }
        }
        foreach ($job['strategy']['matrix']['include'] ?? [] as $row) {
            foreach (['php', 'laravel'] as $axis) {
                if (isset($row[$axis]) && ! in_array(str_replace('.*', '', (string) $row[$axis]), $matrix[$axis], true)) {
                    $errors[] = "{$label}: {$id} unsupported {$axis} row";
                }
            }
        }
        foreach ($job['steps'] ?? [] as $step) {
            foreach (['php-version' => 'php', 'node-version' => 'node'] as $key => $axis) {
                $value = (string) ($step['with'][$key] ?? '');

                if ($value !== '' && ! str_contains($value, '${{') && ! in_array($value, $matrix[$axis], true)) {
                    $errors[] = "{$label}: {$id} unsupported {$key} {$value}";
                }
            }
        }
    }

    return $errors;
}

function checkWorkflow(array $workflow, array $matrix): array
{
    $errors = [];
    $jobs = $workflow['jobs'] ?? [];
    foreach ([['test', 'php', $matrix['php']], ['test', 'laravel', array_map(fn ($v) => $v.'.*', $matrix['laravel'])],
        ['test-postgres', 'postgres', $matrix['databases']['pgsql']['versions']],
        ['test-mysql', 'mysql', $matrix['databases']['mysql']['versions']], ['js', 'node', $matrix['node']]] as [$job, $axis, $expected]) {
        if (! matrixSetEqual($jobs[$job]['strategy']['matrix'][$axis] ?? [], $expected)) {
            $errors[] = "workflow: {$job}.{$axis} differs from support matrix";
        }
    }
    foreach (['test-postgres' => 'postgres', 'test-mysql' => 'mysql'] as $job => $service) {
        $expected = $service.':${{ matrix.'.$service.' }}';

        if (($jobs[$job]['services'][$service]['image'] ?? '') !== $expected) {
            $errors[] = "workflow: {$job} service must use {$expected}";
        }
    }
    $testbench = [];
    foreach ($jobs['test']['strategy']['matrix']['include'] ?? [] as $row) {
        $testbench[str_replace('.*', '', $row['laravel'])] = $row['testbench'];
    }

    if ($testbench !== $matrix['testbench']) {
        $errors[] = 'workflow: Testbench rows differ from support matrix';
    }

    return [...$errors, ...checkJobVersions($jobs, 'workflow', $matrix)];
}

/**
 * @param  array<string, array<string, mixed>>  $workflows  parsed workflow by name
 * @return list<string>
 */
function checkAuxiliaryWorkflows(array $workflows, array $matrix): array
{
    $errors = [];

    foreach ($workflows as $name => $workflow) {
        array_push($errors, ...checkJobVersions($workflow['jobs'] ?? [], "workflow {$name}", $matrix));
    }

    return $errors;
}

function checkConsumerMatrix(string $path, array $matrix): array
{
    $errors = [];
    $consumer = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    foreach ($consumer['rows'] as $row) {
        foreach (['php', 'laravel'] as $axis) {
            if (! in_array(str_replace('.*', '', $row[$axis]), $matrix[$axis], true)) {
                $errors[] = "consumer: {$row['id']} unsupported {$axis}";
            }
        }
    }

    return $errors;
}

function checkDocs(string $directory, array $matrix): array
{
    $errors = [];
    $files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        fn ($file) => ! in_array($file->getFilename(), ['node_modules', '.vitepress'], true),
    ));
    foreach ($files as $file) {
        if ($file->getExtension() !== 'md') {
            continue;
        }
        // Frozen October 2026 1.0.0 qualification snapshot records the environment at qualification time.
        if ($file->getPathname() === rtrim($directory, '/').'/reference/generated/qualification-1.0.0.md') {
            continue;
        }
        $historicalCapture = false;
        foreach (file($file->getPathname()) as $lineNumber => $line) {
            // Saved benchmark rows name the server that was measured. That block is regenerated from
            // bench/baselines and is not a support claim; a version written outside it still fails.
            if ($file->getPathname() === rtrim($directory, '/').'/reference/performance.md'
                && trim($line) === '<!-- generated:performance-metadata -->') {
                $historicalCapture = true;
            }

            if ($historicalCapture) {
                if (str_contains($line, '<!-- /generated:performance-metadata -->')) {
                    // Frozen October 2026 1.0.0 qualification snapshot records the environment at qualification time.
                    if ($file->getPathname() === rtrim($directory, '/').'/reference/generated/qualification-1.0.0.md') {
                        continue;
                    }
                    $historicalCapture = false;
                }

                continue;
            }
            foreach (['PHP' => $matrix['php'], 'Laravel' => $matrix['laravel'],
                'PostgreSQL' => $matrix['databases']['pgsql']['versions'], 'MySQL' => $matrix['databases']['mysql']['versions']] as $name => $versions) {
                preg_match_all('/\b'.$name.'\s+(\d+(?:\.\d+)?)(?:\+)?\b/i', $line, $matches);
                foreach ($matches[1] as $version) {
                    if (in_array($name, ['Laravel', 'PostgreSQL'], true)) {
                        $version = explode('.', $version)[0];
                    }

                    if (! in_array($version, $versions, true)) {
                        $errors[] = $file->getPathname().':'.($lineNumber + 1).": unsupported {$name} {$version}";
                    }
                }
            }

            // Declaration vocabulary includes driver names independently of platform support.
            $driverDeclaration = preg_match('/^\s*- `const DATABASES = \[[^\r\n]+\]`\s*$/', $line)
                || preg_match('/^\s*databases: \[\],\s*\/\/ \'pgsql\', \'mysql\', \'mariadb\', \'sqlite\'; empty = all\s*$/', $line);

            if (! $driverDeclaration && preg_match('/MariaDB/i', $line) && ! preg_match('/not supported|unsupported|не поддерживается/i', $line)) {
                $errors[] = $file->getPathname().':'.($lineNumber + 1).': MariaDB must be explicitly unsupported';
            }

            if (preg_match('/SQLite.*(?:fully supported|production|identically)|supports PostgreSQL, MySQL and SQLite identically/i', $line)
                && ! preg_match('/dev-only|development.only|not supported/i', $line)) {
                $errors[] = $file->getPathname().':'.($lineNumber + 1).': SQLite must be dev-only';
            }
        }
    }

    return $errors;
}

function negative(string $root, array $matrix, array $workflow, array $auxiliary): array
{
    $errors = [];
    $bad = $matrix;
    unset($bad['packages']['core']);

    if (checkPackageMatrix($root, $bad) === []) {
        $errors[] = 'negative: missing package support row accepted';
    }
    $bad = $matrix;
    $bad['packages']['unknown'] = $matrix['packages']['core'];

    if (checkPackageMatrix($root, $bad) === []) {
        $errors[] = 'negative: unknown package support row accepted';
    }

    foreach (['php' => ['8.3'], 'laravel' => ['12'], 'databases' => ['pgsql', 'mysql', 'mariadb']] as $axis => $values) {
        $bad = $matrix;
        $bad['packages']['core'][$axis] = $values;

        if (checkPackageMatrix($root, $bad) === []) {
            $errors[] = "negative: unsupported package {$axis} accepted";
        }
    }
    $bad = $matrix;
    $bad['php'] = ['8.3', '8.4'];

    if (checkManifests($root, $bad) === []) {
        $errors[] = 'negative: PHP 8.3 matrix accepted';
    }
    $badWorkflow = $workflow;
    $badWorkflow['jobs']['test-mysql']['strategy']['matrix']['mysql'] = ['8.4'];

    if (checkWorkflow($badWorkflow, $matrix) === []) {
        $errors[] = 'negative: missing mysql:9.7 accepted';
    }
    $badBench = $auxiliary;
    $badBench['bench']['jobs']['perf-smoke']['steps'][] = ['uses' => 'shivammathur/setup-php@v2', 'with' => ['php-version' => '8.3']];

    if (checkAuxiliaryWorkflows($badBench, $matrix) === []) {
        $errors[] = 'negative: PHP 8.3 in the bench workflow accepted';
    }
    $badDocs = $auxiliary;
    $badDocs['docs']['jobs']['build']['steps'][] = ['uses' => 'actions/setup-node@v6', 'with' => ['node-version' => '20']];

    if (checkAuxiliaryWorkflows($badDocs, $matrix) === []) {
        $errors[] = 'negative: Node 20 in the docs workflow accepted';
    }
    $badService = $auxiliary;
    $badService['bench']['jobs']['perf-smoke']['services']['postgres']['image'] = 'postgres:16';

    if (checkAuxiliaryWorkflows($badService, $matrix) === []) {
        $errors[] = 'negative: unsupported PostgreSQL service in the bench workflow accepted';
    }
    $directory = sys_get_temp_dir().'/chatom-support-'.bin2hex(random_bytes(8));
    mkdir($directory);

    try {
        file_put_contents($directory.'/negative.md', 'Chatom supports MariaDB');

        if (checkDocs($directory, $matrix) === []) {
            $errors[] = 'negative: MariaDB support accepted';
        }
        file_put_contents($directory.'/negative.md', 'Laravel 14.1.0; PostgreSQL 16.2; PHP 8.3.26; MySQL 8.0.40');

        if (count(checkDocs($directory, $matrix)) !== 4) {
            $errors[] = 'negative: unsupported version family accepted';
        }
        file_put_contents($directory.'/negative.md', <<<'MD'
PHP 8.5.12; Laravel 13.34.0; PostgreSQL 18.1; MySQL 9.7.4.
- `const DATABASES = ['pgsql', 'mysql', 'mariadb', 'sqlite']`
databases: [], // 'pgsql', 'mysql', 'mariadb', 'sqlite'; empty = all
MD);

        if (checkDocs($directory, $matrix) !== []) {
            $errors[] = 'positive: supported patch versions or driver declarations rejected';
        }
        file_put_contents($directory.'/negative.md', <<<'MD'
<!-- generated:performance-metadata -->
PHP 8.5.12; Laravel 13.34.0; PostgreSQL 17.11 (Debian 17.11-1.pgdg13+2).
<!-- /generated:performance-metadata -->
MD);

        if (count(checkDocs($directory, $matrix)) !== 1) {
            $errors[] = 'negative: a forged historical marker hid a support claim in another page';
        }
        mkdir($directory.'/reference');
        rename($directory.'/negative.md', $directory.'/reference/performance.md');

        if (checkDocs($directory, $matrix) !== []) {
            $errors[] = 'positive: historical performance capture rejected';
        }
        unlink($directory.'/reference/performance.md');
        file_put_contents($directory.'/negative.md', 'PHP 8.5.12; Laravel 13.34.0; PostgreSQL 17.11; MySQL 8.4.2.');

        if (count(checkDocs($directory, $matrix)) !== 2) {
            $errors[] = 'negative: retired database versions accepted outside a capture';
        }
        file_put_contents($directory.'/negative.md', "- `const DATABASES = ['mariadb']` supports MariaDB");

        if (checkDocs($directory, $matrix) === []) {
            $errors[] = 'negative: declaration used to conceal MariaDB support';
        }
    } finally {
        unlink($directory.'/negative.md');
        rmdir($directory.'/reference');
        rmdir($directory);
    }

    return $errors;
}

try {
    $root = dirname(__DIR__);
    $matrix = loadMatrix($root.'/docs/support-matrix.json');
    $workflow = Yaml::parseFile($root.'/.github/workflows/ci.yml');
    // The release profile runs quality, bench and docs on the same tags: their tool and service versions are the matrix too.
    $auxiliary = [];
    foreach (['quality', 'bench', 'docs'] as $name) {
        $auxiliary[$name] = Yaml::parseFile($root.'/.github/workflows/'.$name.'.yml');
    }
    $errors = ($argv[1] ?? '') === 'negative' ? negative($root, $matrix, $workflow, $auxiliary) : [
        ...checkManifests($root, $matrix), ...checkPackageMatrix($root, $matrix), ...checkWorkflow($workflow, $matrix), ...checkAuxiliaryWorkflows($auxiliary, $matrix),
        ...checkConsumerMatrix($root.'/tests/Consumer/matrix.json', $matrix), ...checkDocs($root.'/docs', $matrix),
    ];
    echo json_encode(['ok' => $errors === [], 'errors' => $errors], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
    exit($errors === [] ? 0 : 1);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
}
