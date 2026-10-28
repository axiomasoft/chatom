<?php

declare(strict_types=1);

/**
 * Consumer matrix rows and the packed minimum-version catalogue.
 *
 * The catalogue proves the declared initial core minimum. This pre-1.0 tree has no older
 * published release, so the only stable entry is the candidate source archive itself.
 * A matching source hash paired with a different version is a relabel, not history.
 */

function consumerMatrixRowsMain(array $argv): void
{
    $command = $argv[1] ?? '';

    if ($command === '--check-minimum') {
        consumerMinimumCheck($argv[2] ?? '', $argv[3] ?? '', $argv[4] ?? '', $argv[5] ?? '');

        return;
    }

    if ($command === '--assert-no-workspace-fallback') {
        consumerAssertNoWorkspaceFallback($argv[2] ?? '', $argv[3] ?? '');

        return;
    }

    if ($command === '--db-auth') {
        consumerDbAuthProbe();

        return;
    }

    $matrixPath = $command;
    $onlyId = $argv[2] ?? '';

    if ($matrixPath === '') {
        fwrite(STDERR, "usage: consumer-matrix-rows.php <matrix.json> [row-id]\n");
        exit(1);
    }

    $matrix = json_decode((string) file_get_contents($matrixPath), true, 512, JSON_THROW_ON_ERROR);
    $tmpdir = sys_get_temp_dir().'/chatom-consumer-rows';

    if (! is_dir($tmpdir)) {
        mkdir($tmpdir, 0775, true);
    }

    $selected = 0;

    foreach ($matrix['rows'] as $row) {
        if ($onlyId !== '' && $row['id'] !== $onlyId) {
            continue;
        }
        $path = $tmpdir.'/'.$row['id'].'.json';
        file_put_contents($path, json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        echo $path, "\n";
        $selected++;
    }

    // A requested row that does not exist must not turn into a run of nothing that reports success.
    if ($selected === 0) {
        fwrite(STDERR, $onlyId === '' ? "consumer-matrix-rows: {$matrixPath} has no rows\n" : "consumer-matrix-rows: unknown row {$onlyId}\n");
        exit(1);
    }
}

/**
 * @param  array<string, mixed>  $catalogue
 * @param  list<string>  $constraints  composer constraints on axiomasoft/chatom
 * @return array<string, mixed> the selected stable entry
 */
function consumerMinimumSelect(array $catalogue, array $constraints, string $sourceHash, string $declaredVersion): array
{
    if (($catalogue['schema'] ?? '') !== 'chatom-core-minimum-catalogue/v1') {
        throw new RuntimeException('invalid core minimum catalogue');
    }

    if (($catalogue['historical_compatibility'] ?? true) !== false) {
        throw new RuntimeException('initial source baseline must not claim a historical release');
    }

    $satisfying = [];

    foreach ($catalogue['entries'] ?? [] as $entry) {
        if (! is_array($entry)) {
            throw new RuntimeException('invalid core minimum catalogue entry');
        }
        consumerMinimumRejectRelabel($entry, $sourceHash, $declaredVersion);

        if (($entry['stability'] ?? '') !== 'stable') {
            continue;
        }

        if (($entry['package'] ?? '') !== 'axiomasoft/chatom') {
            continue;
        }

        $version = (string) ($entry['version'] ?? '');

        if ($constraints === []) {
            throw new RuntimeException('incompatible core requirement');
        }

        $matches = true;

        foreach ($constraints as $constraint) {
            if (! consumerConstraintMatches($constraint, $version)) {
                $matches = false;
                break;
            }
        }

        if ($matches) {
            $satisfying[] = $entry;
        }
    }

    if ($satisfying === []) {
        throw new RuntimeException('incompatible core requirement');
    }

    usort($satisfying, static fn (array $left, array $right): int => consumerVersionCompare((string) $left['version'], (string) $right['version']));

    return $satisfying[0];
}

/** @param array<string, mixed> $entry */
function consumerMinimumRejectRelabel(array $entry, string $sourceHash, string $declaredVersion): void
{
    $kind = (string) ($entry['kind'] ?? '');
    $version = (string) ($entry['version'] ?? '');
    $hash = (string) ($entry['package_sha256'] ?? '');
    $claimsHistory = ($entry['claims_historical_release'] ?? false) === true;

    if (! in_array($kind, ['initial-source-baseline', 'released-tag'], true)) {
        throw new RuntimeException('invalid core minimum catalogue entry');
    }

    if ($hash === '' || ! preg_match('/^[a-f0-9]{64}$/', $hash)) {
        throw new RuntimeException('catalogue package hash does not match the source archive');
    }

    if ($hash !== $sourceHash) {
        throw new RuntimeException('catalogue package hash does not match the source archive');
    }

    if ($version !== $declaredVersion) {
        throw new RuntimeException('candidate source relabelled as an older version');
    }

    if ($kind === 'initial-source-baseline' && $claimsHistory) {
        throw new RuntimeException('initial source baseline must not claim a historical release');
    }

    if ($kind === 'released-tag' && ! $claimsHistory) {
        throw new RuntimeException('candidate source relabelled as an older version');
    }
}

function consumerConstraintMatches(string $constraint, string $version): bool
{
    $constraint = trim($constraint);

    if (preg_match('/^\d+\.\d+\.\d+$/', $constraint) === 1) {
        return consumerVersionCompare($version, $constraint) === 0;
    }

    if (preg_match('/^\^(\d+)\.(\d+)(?:\.(\d+))?$/', $constraint, $match) === 1) {
        $major = (int) $match[1];
        $minor = (int) $match[2];
        $patch = (int) ($match[3] ?? 0);
        $lower = sprintf('%d.%d.%d', $major, $minor, $patch);
        $upper = $major === 0
            ? sprintf('0.%d.0', $minor + 1)
            : sprintf('%d.0.0', $major + 1);

        return consumerVersionCompare($version, $lower) >= 0 && consumerVersionCompare($version, $upper) < 0;
    }

    throw new RuntimeException('unsupported core requirement ['.$constraint.']');
}

function consumerVersionCompare(string $left, string $right): int
{
    $parse = static function (string $version): array {
        if (preg_match('/^(\d+)\.(\d+)\.(\d+)$/', $version, $match) !== 1) {
            throw new RuntimeException('unsupported version ['.$version.']');
        }

        return [(int) $match[1], (int) $match[2], (int) $match[3]];
    };
    $a = $parse($left);
    $b = $parse($right);

    return $a <=> $b;
}

/**
 * Constraints the packed profile and its feature manifests place on axiomasoft/chatom.
 *
 * @return list<string>
 */
function consumerProfileCoreConstraints(string $root, string $profile): array
{
    $profilePath = rtrim($root, '/').'/tests/Consumer/projects/'.$profile.'/composer.json';
    $metadata = json_decode((string) file_get_contents(rtrim($root, '/').'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
    $versions = [];

    foreach ($metadata['extra']['chatom']['packages'] as $slug => $version) {
        $manifest = json_decode((string) file_get_contents(rtrim($root, '/').'/packages/'.$slug.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $versions[$manifest['name']] = $version;
    }

    $requirements = [];

    if (is_file($profilePath)) {
        $data = json_decode((string) file_get_contents($profilePath), true, 512, JSON_THROW_ON_ERROR);
        $requirements = $data['require'] ?? [];
    }

    $constraints = [];

    foreach ($requirements as $name => $constraint) {
        $resolved = str_replace('@release-version', $versions[$name] ?? '', (string) $constraint);

        if ($name === 'axiomasoft/chatom') {
            $constraints[] = $resolved;
        }

        if (! str_starts_with((string) $name, 'axiomasoft/chatom-')) {
            continue;
        }

        $slug = substr((string) $name, strlen('axiomasoft/chatom-'));
        $manifestPath = rtrim($root, '/').'/packages/'.$slug.'/composer.json';

        if (! is_file($manifestPath)) {
            throw new RuntimeException('unknown feature package ['.$name.']');
        }

        $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        $core = $manifest['require']['axiomasoft/chatom'] ?? null;

        if (! is_string($core) || $core === '') {
            throw new RuntimeException('feature ['.$name.'] does not declare its core requirement');
        }

        $constraints[] = $core;
    }

    return array_values(array_unique($constraints));
}

function consumerMinimumCheck(string $root, string $rowFile, string $artifactsDir, string $writePath): void
{
    if ($root === '' || $rowFile === '') {
        fwrite(STDERR, "usage: consumer-matrix-rows.php --check-minimum <root> <row.json> [artifacts] [minimum.json]\n");
        exit(1);
    }

    require_once dirname(__DIR__).'/scripts/package-source-hash.php';
    $row = json_decode((string) file_get_contents($rowFile), true, 512, JSON_THROW_ON_ERROR);
    $mode = (string) ($row['resolution_mode'] ?? '');

    if (! in_array($mode, ['upper', 'pairwise', 'lowest'], true)) {
        fwrite(STDERR, "unknown resolution mode: {$mode}\n");
        exit(1);
    }

    if ($mode !== 'lowest') {
        return;
    }

    $metadata = json_decode((string) file_get_contents(rtrim($root, '/').'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
    $declared = (string) ($metadata['extra']['chatom']['packages']['core'] ?? '');
    $catalogue = json_decode((string) file_get_contents(rtrim($root, '/').'/tests/Consumer/core-minimum-catalogue.json'), true, 512, JSON_THROW_ON_ERROR);
    $sourceHash = chatomPackageSourceHash(rtrim($root, '/').'/packages/core');

    try {
        $selected = consumerMinimumSelect($catalogue, consumerProfileCoreConstraints($root, (string) $row['profile']), $sourceHash, $declared);
    } catch (RuntimeException $error) {
        fwrite(STDERR, $error->getMessage()."\n");
        exit(1);
    }

    if ($artifactsDir !== '') {
        $archive = rtrim($artifactsDir, '/').'/axiomasoft-chatom-'.$selected['version'].'.zip';

        if (! is_file($archive)) {
            fwrite(STDERR, "catalogue archive identity is missing: {$archive}\n");
            exit(1);
        }

        $zip = new ZipArchive;

        if ($zip->open($archive) !== true) {
            fwrite(STDERR, "catalogue archive identity is unreadable: {$archive}\n");
            exit(1);
        }

        $manifest = $zip->getFromName('composer.json');
        $zip->close();
        $decoded = is_string($manifest) ? json_decode($manifest, true) : null;

        if (! is_array($decoded) || ($decoded['name'] ?? '') !== 'axiomasoft/chatom' || ($decoded['version'] ?? '') !== $selected['version']) {
            fwrite(STDERR, "archive manifest does not match catalogue identity\n");
            exit(1);
        }
    }

    $record = [
        'package' => $selected['package'],
        'version' => $selected['version'],
        'kind' => $selected['kind'],
        'stability' => $selected['stability'],
        'claims_historical_release' => $selected['claims_historical_release'],
        'historical_compatibility' => false,
        'source_ref' => $selected['source_ref'],
        'package_sha256' => $selected['package_sha256'],
    ];

    if ($writePath !== '') {
        $directory = dirname($writePath);

        if (! is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        file_put_contents($writePath, json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
    }

    fwrite(STDOUT, json_encode($record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
}

function consumerAssertNoWorkspaceFallback(string $appDir, string $root): void
{
    $composerPath = rtrim($appDir, '/').'/composer.json';

    if (! is_file($composerPath)) {
        fwrite(STDERR, "refusing workspace source fallback\n");
        exit(1);
    }

    $composer = json_decode((string) file_get_contents($composerPath), true, 512, JSON_THROW_ON_ERROR);
    $rootReal = realpath($root) ?: $root;
    $packages = $rootReal.'/packages';

    foreach ($composer['repositories'] ?? [] as $repository) {
        if (! is_array($repository) || ($repository['type'] ?? '') !== 'path') {
            continue;
        }

        $url = (string) ($repository['url'] ?? '');
        $resolved = $url;

        if ($url !== '' && ! str_starts_with($url, '/')) {
            $resolved = rtrim($appDir, '/').'/'.$url;
        }

        $real = realpath($resolved) ?: $resolved;

        if ($real === $packages || str_starts_with($real, $packages.'/') || str_contains($url, '/packages/')) {
            fwrite(STDERR, "refusing workspace source fallback\n");
            exit(1);
        }
    }
}

function consumerDbAuthProbe(): void
{
    $connection = getenv('DB_CONNECTION') ?: '';
    $host = getenv('DB_HOST') ?: '';
    $port = getenv('DB_PORT') ?: '';
    $database = getenv('DB_DATABASE') ?: '';
    $username = getenv('DB_USERNAME') ?: '';
    $password = getenv('DB_PASSWORD');

    if (! in_array($connection, ['pgsql', 'mysql'], true)
        || ! in_array($host, ['127.0.0.1', 'localhost'], true)
        || ! ctype_digit($port)
        || preg_match('/\A[a-z][a-z0-9_]*_test\z/', $database) !== 1
        || ! is_string($password)) {
        fwrite(STDERR, "database authentication failed\n");
        exit(1);
    }

    $dsn = $connection.':host='.$host.';port='.$port.';dbname='.$database;

    try {
        $pdo = new PDO($dsn, $username, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3]);
        $pdo->query('SELECT 1');
    } catch (Throwable) {
        fwrite(STDERR, "database authentication failed\n");
        exit(1);
    }
}

/** @param list<array<string, mixed>> $routes */
function consumerDbHostPort(string $inspectJson): string
{
    $rows = json_decode($inspectJson, true);

    if (! is_array($rows) || ! isset($rows[0]) || ! is_array($rows[0])) {
        throw new RuntimeException('missing host port');
    }

    $ip = (string) ($rows[0]['HostIp'] ?? '');
    $port = (string) ($rows[0]['HostPort'] ?? '');

    if ($ip !== '127.0.0.1') {
        throw new RuntimeException('non-loopback port binding');
    }

    if (! ctype_digit($port) || (int) $port < 1) {
        throw new RuntimeException('missing host port');
    }

    return $port;
}

/**
 * The inspect payload is the container this wrapper started. A matching host,
 * port and database name is not ownership.
 */
function consumerDbAssertOwned(string $inspectJson, string $engine, string $container, string $network, string $port, string $database): void
{
    $decoded = json_decode($inspectJson, true);

    if (! is_array($decoded)) {
        throw new RuntimeException('refusing database without container inspect');
    }

    $row = array_is_list($decoded) ? ($decoded[0] ?? null) : $decoded;

    if (! is_array($row)) {
        throw new RuntimeException('refusing database without container inspect');
    }

    $labels = $row['Config']['Labels'] ?? [];

    if (! is_array($labels) || ($labels['chatom.consumer-db'] ?? null) !== '1') {
        throw new RuntimeException('refusing database without ownership label');
    }

    $name = ltrim((string) ($row['Name'] ?? ''), '/');

    if ($name !== $container) {
        throw new RuntimeException('refusing database container identity mismatch');
    }

    $private = $engine === 'pgsql' ? '5432/tcp' : '3306/tcp';
    $bindings = $row['NetworkSettings']['Ports'][$private] ?? [];
    $matched = false;

    foreach (is_array($bindings) ? $bindings : [] as $binding) {
        if (is_array($binding) && ($binding['HostIp'] ?? '') === '127.0.0.1' && (string) ($binding['HostPort'] ?? '') === $port) {
            $matched = true;
        }
    }

    if (! $matched) {
        throw new RuntimeException('refusing database port mismatch');
    }

    $envName = $engine === 'pgsql' ? 'POSTGRES_DB' : 'MYSQL_DATABASE';
    $env = $row['Config']['Env'] ?? [];

    if (! is_array($env) || ! in_array($envName.'='.$database, $env, true)) {
        throw new RuntimeException('refusing database identity mismatch');
    }

    $networks = $row['NetworkSettings']['Networks'] ?? [];

    if (! is_array($networks) || ! isset($networks[$network])) {
        throw new RuntimeException('refusing database network mismatch');
    }
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath((string) $argv[0]) === realpath(__FILE__)) {
    consumerMatrixRowsMain($argv);
}
