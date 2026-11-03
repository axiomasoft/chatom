#!/usr/bin/env php
<?php

declare(strict_types=1);

use Chatom\Bench\Results\Comparison;
use Chatom\Bench\Results\PairedPolicy;
use Chatom\Bench\Results\Percentiles;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Illuminate\Support\Facades\Artisan;

require_once __DIR__.'/package-source-hash.php';

function packageBudgetCanonical(mixed $value, array $roots = []): mixed
{
    if (is_object($value)) {
        return ['type' => $value::class, 'value' => packageBudgetCanonical(get_object_vars($value), $roots)];
    }

    if (is_string($value)) {
        // Only known root prefixes are replaced; owner/type/relative path/value remain visible.
        foreach ($roots as $root => $label) {
            if (str_starts_with($value, $root.'/')) {
                return $label.substr($value, strlen($root));
            }
        }

        return $value;
    }

    if (! is_array($value)) {
        return $value;
    }

    if (! array_is_list($value)) {
        ksort($value);
    }

    return array_map(static fn ($item) => packageBudgetCanonical($item, $roots), $value);
}

function packageBudgetJson(mixed $value): string
{
    return json_encode(packageBudgetCanonical($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
}

function packageBudgetArchive(string $path): array
{
    if (! is_file($path)) {
        throw new RuntimeException('Missing archive '.$path);
    }
    $entries = [];

    if (str_ends_with($path, '.zip')) {
        $zip = new ZipArchive;

        if ($zip->open($path) !== true) {
            throw new RuntimeException('Invalid zip '.$path);
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $zip->statIndex($i);

            if (! str_ends_with($entry['name'], '/')) {
                $entries[$entry['name']] = $entry['size'];
            }
        }
        $zip->close();
    } else {
        $archive = new PharData($path);
        foreach (new RecursiveIteratorIterator($archive) as $file) {
            if ($file->isFile()) {
                $entries[substr($file->getPathname(), strlen('phar://'.$path.'/'))] = $file->getSize();
            }
        }
    }
    ksort($entries);

    return ['sha256' => hash_file('sha256', $path), 'compressed_bytes' => filesize($path), 'unpacked_bytes' => array_sum($entries), 'files' => count($entries), 'entries' => $entries];
}

/** Exact sets and measured integer bounds; exceptions bind one axis to one immutable source pair. */
function packageBudgetCompare(array $base, array $candidate, array $changes): array
{
    $errors = [];

    if (($base['source_tree'] ?? null) === ($candidate['source_tree'] ?? null)) {
        foreach ($base['artifacts'] ?? [] as $name => $artifact) {
            if (($candidate['artifacts'][$name]['sha256'] ?? null) !== $artifact['sha256']) {
                $errors[] = 'same source tree produced different archive: '.$name;
            }
        }
    }
    foreach (['core-only', 'forum'] as $profile) {
        $old = $base['profiles'][$profile] ?? [];
        $new = $candidate['profiles'][$profile] ?? [];

        if (($old['profile'] ?? null) !== $profile || ($new['profile'] ?? null) !== $profile || ($old['packages'] ?? null) !== ($new['packages'] ?? null)) {
            $errors[] = $profile.': profile identity mismatch';

            continue;
        }
        foreach ($old['deterministic'] ?? [] as $axis => $limit) {
            $actual = $new['deterministic'][$axis] ?? null;
            $ok = is_int($limit) ? is_int($actual) && $actual <= $limit : $actual === $limit;

            if ($ok) {
                continue;
            }
            $accepted = false;
            foreach ($changes as $change) {
                if (($change['base'] ?? null) === $base['source_tree'] && ($change['candidate'] ?? null) === $candidate['source_tree'] && ($change['profile'] ?? null) === $profile && ($change['axis'] ?? null) === $axis && ($change['before'] ?? null) === $limit && ($change['after'] ?? null) === $actual && trim($change['rationale'] ?? '') !== '' && trim($change['review_evidence'] ?? '') !== '') {
                    $accepted = true;
                }
            }

            if (! $accepted) {
                $errors[] = $profile.': unreviewed delta '.$axis;
            }
        }

        if (array_diff_key($new['deterministic'] ?? [], $old['deterministic'] ?? []) !== []) {
            $errors[] = $profile.': unknown axes';
        }
    }

    return $errors;
}

/** Unqualified same-host samples are observations, never regression PASS/FAIL. */
function packageBudgetObservation(?array $base, ?array $candidate): array
{
    $result = ['verdict' => 'INCONCLUSIVE', 'reason' => 'missing matched samples'];

    if ($base === null || $candidate === null) {
        return $result;
    }
    foreach (['host', 'php', 'dependencies', 'cache', 'profile', 'repeats'] as $key) {
        if (! isset($base[$key], $candidate[$key]) || $base[$key] !== $candidate[$key]) {
            return ['verdict' => 'INCONCLUSIVE', 'reason' => 'mismatched '.$key];
        }
    }
    $medians = [];
    foreach (['boot_ms', 'memory_bytes'] as $metric) {
        foreach (['base' => $base, 'candidate' => $candidate] as $side => $samples) {
            $values = $samples[$metric] ?? [];

            if (count($values) !== $base['repeats'] || count($values) < 3 || array_filter($values, static fn ($n): bool => ! is_numeric($n) || ! is_finite((float) $n) || $n <= 0) !== []) {
                return $result;
            }
            sort($values);
            $n = count($values);
            $median = ($values[intdiv($n - 1, 2)] + $values[intdiv($n, 2)]) / 2;
            $medians[$metric][$side] = $median;

            // A dispersion diagnostic, not a product limit or a regression threshold.
            if ((max($values) - min($values)) / $median > 0.2) {
                return ['verdict' => 'INCONCLUSIVE', 'reason' => 'noisy '.$metric, 'medians' => $medians];
            }
        }
    }

    return ['verdict' => 'OBSERVED', 'reason' => 'paired fresh processes; no qualified performance threshold', 'medians' => $medians];
}

/** Validate bounded paired observations without turning unqualified timings into budgets. */
function packageBudgetForumPair(array $bundle, string $directory): array
{
    $errors = [];
    $queryCounts = [];
    $unsigned = $bundle;
    unset($unsigned['digest']);

    if (! in_array($bundle['schema'] ?? null, ['chatom.forum-paired/v1', 'chatom.forum-paired/v2'], true) || ($bundle['digest'] ?? null) !== hash('sha256', packageBudgetJson($unsigned))) {
        $errors[] = 'Forum pair digest/schema mismatch';
    }
    $order = packageBudgetForumOrder(($bundle['schema'] ?? null) === 'chatom.forum-paired/v2' ? 7 : 3);

    if (array_column($bundle['receipts'] ?? [], 'side') !== $order) {
        $errors[] = 'Forum pair missing predeclared matched samples';
    }
    foreach ($bundle['receipts'] ?? [] as $receipt) {
        $side = $receipt['side'] ?? '';
        $sha = $bundle['sources'][$side]['source_sha'] ?? null;
        $output = $receipt['output'] ?? [];
        $path = $directory.'/'.basename($output['path'] ?? 'missing');
        $stderr = $receipt['stderr'] ?? [];
        $errorPath = $directory.'/'.basename($stderr['path'] ?? 'missing');

        if (($receipt['exit'] ?? null) !== 0 || ($receipt['skips'] ?? null) !== 0
            || ! is_file($path) || hash_file('sha256', $path) !== ($output['sha256'] ?? null)
            || ! is_file($errorPath) || hash_file('sha256', $errorPath) !== ($stderr['sha256'] ?? null)) {
            $errors[] = 'Forum pair failed/skipped or changed raw output';

            continue;
        }
        $raw = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        if (! is_string($sha) || preg_match('/^[a-f0-9]{40}$/', $sha) !== 1
            || ($receipt['source_sha'] ?? null) !== $sha || ($raw['source_sha'] ?? null) !== $sha) {
            $errors[] = 'Forum pair observed source mismatch';
        }
        $sample = $raw['sample'] ?? [];
        $rerank = $sample['rerank'] ?? [];
        $delivery = $sample['delivery'] ?? [];

        if (($sample['assertions'] ?? 0) < 10 || ($rerank['before'] ?? null) !== 4 || ($rerank['after'] ?? null) !== 0
            || ($delivery['before'] ?? null) !== 12 || ($delivery['after'] ?? null) !== 0 || ($delivery['processed'] ?? null) !== 12
            || count(array_unique($delivery['event_ids'] ?? [])) !== 12
            || array_diff($delivery['event_ids'] ?? [], $delivery['delivered_ids'] ?? []) !== []
            || count($delivery['delivered_ids'] ?? []) !== 12) {
            $errors[] = 'Forum pair did not prove bounded rerank and durable backlog drain';
        }
        foreach ([$rerank['ms'] ?? null, $delivery['drain_ms'] ?? null, $delivery['creation_to_drain_ms'] ?? null] as $value) {
            if (! is_numeric($value) || ! is_finite((float) $value) || $value <= 0) {
                $errors[] = 'Forum pair missing real timing';
            }
        }
        foreach ([1, 4] as $limit) {
            $reads = $sample['reads'][$limit] ?? [];

            if (count($reads) !== 3) {
                $errors[] = 'Forum pair missing bounded reads';
            }
            foreach ($reads as $read) {
                if (! is_numeric($read['latency_ms'] ?? null) || $read['latency_ms'] <= 0
                    || ! is_int($read['queries'] ?? null) || $read['queries'] <= 0) {
                    $errors[] = 'Forum pair missing read timing/query count';
                } else {
                    $queryCounts[$side][$limit][] = $read['queries'];
                }
            }
        }
    }
    foreach ([1, 4] as $limit) {
        $base = $queryCounts['base'][$limit] ?? [];
        $candidate = $queryCounts['candidate'][$limit] ?? [];

        if ($base !== [] && $candidate !== [] && max($candidate) > min($base)) {
            $errors[] = 'Forum pair exceeds measured base query count';
        }
    }

    return array_values(array_unique($errors));
}

/** Balanced, predeclared pair order; never select samples after measuring. */
function packageBudgetForumOrder(int $pairs): array
{
    $order = [];
    for ($i = 0; $i < $pairs; $i++) {
        array_push($order, ...($i % 2 === 0 ? ['base', 'candidate'] : ['candidate', 'base']));
    }

    return $order;
}

/** Owner-approved local Forum binding of the existing 5% qualification policy. */
function packageBudgetForumTiming(array $bundle, string $directory, ?string $calibrationPath = null): array
{
    $errors = packageBudgetForumPair($bundle, $directory);
    $mode = $bundle['mode'] ?? null;
    $threshold = PairedPolicy::threshold('qualification');

    if (($bundle['schema'] ?? null) !== 'chatom.forum-paired/v2'
        || ! in_array($mode, ['calibration', 'qualification'], true)
        || ($bundle['protocol']['timing_threshold'] ?? null) !== $threshold
        || ($bundle['protocol']['order'] ?? null) !== packageBudgetForumOrder(7)
        || ($bundle['protocol']['topics'] ?? null) !== 4
        || ($bundle['protocol']['read_limits'] ?? null) !== [1, 4]
        || ($bundle['protocol']['reads_per_limit'] ?? null) !== 3
        || ($bundle['protocol']['rerank_chunk'] ?? null) !== 2
        || ($bundle['protocol']['relay_limit'] ?? null) !== 12
        || ($bundle['protocol']['sleep'] ?? null) !== 0) {
        $errors[] = 'Forum timing requires the fixed seven-pair 5% protocol';
    }

    if ($mode === 'calibration' && ($bundle['sources']['base'] ?? null) !== ($bundle['sources']['candidate'] ?? null)) {
        $errors[] = 'Forum A/A calibration requires identical source archives';
    }

    if ($mode === 'qualification') {
        if ($calibrationPath === null || ! is_file($calibrationPath)) {
            $errors[] = 'Forum timing requires an actual A/A calibration';
        } else {
            $calibration = json_decode(file_get_contents($calibrationPath), true, flags: JSON_THROW_ON_ERROR);
            $calibrated = packageBudgetForumTiming($calibration, dirname($calibrationPath));

            if (($calibration['mode'] ?? null) !== 'calibration' || $calibrated['exit'] !== 0
                || ($bundle['calibration']['sha256'] ?? null) !== hash_file('sha256', $calibrationPath)
                || ($bundle['calibration']['digest'] ?? null) !== ($calibration['digest'] ?? null)
                || ($bundle['sources']['base'] ?? null) !== ($calibration['sources']['base'] ?? null)
                || ($bundle['environment'] ?? null) !== ($calibration['environment'] ?? null)
                || ($bundle['harness'] ?? null) !== ($calibration['harness'] ?? null)) {
                $errors[] = 'Forum calibration failed or source/environment/harness binding differs';
            }
        }
    }

    if ($errors !== []) {
        return ['exit' => 1, 'status' => 'NOT_PROVEN', 'errors' => array_values(array_unique($errors)), 'metrics' => []];
    }
    $samples = [];
    foreach ($bundle['receipts'] as $receipt) {
        $raw = json_decode(file_get_contents($directory.'/'.basename($receipt['output']['path'])), true, flags: JSON_THROW_ON_ERROR)['sample'];
        $values = [
            'latency' => Percentiles::median(array_column($raw['reads'][4], 'latency_ms')),
            'lag' => (float) $raw['delivery']['creation_to_drain_ms'],
            'rerank' => (float) $raw['rerank']['ms'],
            'backlog' => (float) $raw['delivery']['drain_ms'],
        ];
        foreach ($values as $axis => $value) {
            $samples[$axis][$receipt['side']][] = $value;
        }
    }
    $metrics = [];
    $exit = 0;
    foreach ($samples as $axis => $sides) {
        $result = Comparison::paired($sides['base'], $sides['candidate'], $threshold, 'qualification');

        if ($mode === 'calibration') {
            // A/A must resolve 5% in either direction; a faster second label is noise too.
            $reverse = Comparison::paired($sides['candidate'], $sides['base'], $threshold, 'qualification');

            if ($reverse['exit'] === 1 || ($result['exit'] === 0 && $reverse['exit'] === 78)) {
                $result['exit'] = $reverse['exit'];
                $result['status'] = $reverse['status'];
            }
            $result['reverse'] = $reverse;
        }
        $metrics[$axis] = [...$result, 'samples' => $sides];

        if ($result['exit'] === 1 || ($exit === 0 && $result['exit'] === 78)) {
            $exit = $result['exit'];
        }
    }

    return ['exit' => $exit, 'status' => $exit === 0 ? 'PASS' : ($exit === 78 ? 'INCONCLUSIVE' : 'FAIL'), 'errors' => [], 'metrics' => $metrics];
}

/** Bind the npm measurement to this package's complete current build, not merely a tarball hash. */
function packageBudgetNpmArtifact(string $path, string $package): array
{
    $artifact = packageBudgetArchive($path);
    $archive = new PharData($path);
    $manifest = json_decode(file_get_contents($package.'/package.json'), true, flags: JSON_THROW_ON_ERROR);
    $packed = isset($archive['package/package.json']) ? json_decode($archive['package/package.json']->getContent(), true, flags: JSON_THROW_ON_ERROR) : [];

    if (packageBudgetJson($packed) !== packageBudgetJson($manifest)) {
        throw new RuntimeException('npm package identity/manifest mismatch');
    }
    $expected = ['package/package.json'];
    foreach (['LICENSE', 'README.md'] as $name) {
        if (is_file($package.'/'.$name)) {
            $expected[] = 'package/'.$name;
        }
    }

    if (! is_file($package.'/dist/core/index.js')) {
        throw new RuntimeException('Missing npm build; run pnpm --dir packages/core build');
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($package.'/dist', FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->isFile()) {
            $expected[] = 'package/'.substr($file->getPathname(), strlen($package) + 1);
        }
    }
    sort($expected);

    if (array_keys($artifact['entries']) !== $expected) {
        throw new RuntimeException('npm build file set mismatch');
    }
    foreach ($expected as $entry) {
        if ($entry !== 'package/package.json' && hash('sha256', $archive[$entry]->getContent()) !== hash_file('sha256', $package.'/'.substr($entry, 8))) {
            throw new RuntimeException('npm build content mismatch: '.$entry);
        }
    }
    $exports = static function (mixed $value) use (&$exports, $artifact): void {
        if (is_array($value)) {
            foreach ($value as $target) {
                $exports($target);
            }
        } elseif (is_string($value) && ! array_filter(array_keys($artifact['entries']), static fn ($entry): bool => fnmatch('package/'.substr($value, 2), $entry))) {
            throw new RuntimeException('Missing npm export: '.$value);
        }
    };
    $exports($manifest['exports']);

    return $artifact;
}

function packageBudgetRemoveTree(string $target): void
{
    if (is_link($target)) {
        unlink($target);
    } elseif (is_dir($target)) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($target, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            if ($file->isDir() && ! $file->isLink()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($target);
    }
}

/** Replace the complete extraction tree: deleted archive files must never survive a capture. */
function packageBudgetExtract(ZipArchive $zip, string $target): void
{
    packageBudgetRemoveTree($target);

    if (! mkdir($target, 0755, true) || ! $zip->extractTo($target)) {
        throw new RuntimeException('Cannot extract archive to '.$target);
    }
}

function packageBudgetVerifyArtifacts(array $receipt, string $directory, array $sources): array
{
    $errors = [];

    if (($receipt['package_sources'] ?? null) !== $sources || ($receipt['source_tree'] ?? null) !== hash('sha256', packageBudgetJson($sources))) {
        $errors[] = 'source digest mismatch';
    }
    foreach ($receipt['artifacts'] ?? [] as $name => $artifact) {
        if (basename($name) !== $name || ! is_file($directory.'/'.$name) || packageBudgetArchive($directory.'/'.$name) !== $artifact) {
            $errors[] = 'archive digest/content mismatch: '.$name;
        }
    }

    if (($receipt['artifacts'] ?? []) === []) {
        $errors[] = 'missing artifacts';
    }

    return $errors;
}

function packageBudgetRuntimeMetrics($app, array $roots, array $packagePaths): array
{
    $definitions = $app->make(RuntimeDefinitions::class);
    $graph = get_object_vars($definitions->plugins);
    // The compiler fingerprint is derived from inputs including absolute paths; the full declarations remain.
    unset($graph['key']);
    $canonical = packageBudgetCanonical($graph, $roots);
    $routes = [];
    foreach ($app['router']->getRoutes() as $route) {
        if (str_starts_with($route->getName() ?? '', 'chatom.')) {
            $routes[] = [$route->getName(), $route->methods(), $route->uri()];
        }
    }
    sort($routes);
    $commands = array_values(array_filter(array_keys(Artisan::all()), static fn ($name): bool => str_starts_with($name, 'chatom:')));
    sort($commands);
    $config = [];
    foreach ($definitions->schema as $section) {
        $config[] = $section;
    }
    $tables = [];
    foreach ($definitions->compiledSchema->components as $component => $definition) {
        $tables[$component] = $definition['tables'];
        sort($tables[$component]);
    }
    $contributions = [];
    foreach ($graph as $field => $value) {
        if (is_array($value)) {
            $contributions[$field] = count($value);
        }
    }
    $classes = [];
    foreach ([...get_declared_classes(), ...get_declared_interfaces(), ...get_declared_traits()] as $class) {
        if (! str_starts_with($class, 'Chatom\\')) {
            continue;
        }
        $path = (new ReflectionClass($class))->getFileName();
        $owned = false;
        foreach ($roots as $root => $label) {
            if (str_starts_with($path, $root.'/')) {
                $classes[$class] = $label.substr($path, strlen($root));
                $owned = true;

                break;
            }
        }

        if (! $owned) {
            throw new RuntimeException('Loaded product class outside archive: '.$class);
        }
    }
    $requirements = $providers = [];
    foreach ($packagePaths as $slug => $directory) {
        $manifest = json_decode(file_get_contents($directory.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $requirements[$slug] = $manifest['require'];
        $providers[$slug] = $manifest['extra']['laravel']['providers'];
    }

    return packageBudgetCanonical(['runtime_require' => $requirements, 'providers' => $providers, 'routes' => $routes, 'route_count' => count($routes), 'commands' => $commands, 'config_schema' => packageBudgetCanonical($config, $roots), 'logical_tables' => $tables,
        'graph_bytes' => strlen(packageBudgetJson($canonical)), 'graph_sha256' => hash('sha256', packageBudgetJson($canonical)), 'contributions' => $contributions, 'autoload_count' => count($classes), 'autoload_classes' => $classes]);
}

/** Collect exclusively from installed archive code, using one shared dependency lock for both profiles. */
function packageBudgetCapture(string $directory, string $root): array
{
    $artifacts = [];
    $sources = [];
    $installed = $directory.'/installed';
    $prefixes = [];
    $providers = [];
    foreach (['core', 'forum'] as $slug) {
        $sources[$slug] = chatomPackageSourceHash($root.'/packages/'.$slug);
        $manifest = json_decode(file_get_contents($root.'/packages/'.$slug.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $meta = json_decode(file_get_contents($root.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $name = 'axiomasoft-chatom'.($slug === 'core' ? '' : '-'.$slug).'-'.$meta['extra']['chatom']['packages'][$slug].'.zip';
        $path = $directory.'/'.$name;
        $artifacts[$name] = packageBudgetArchive($path);
        $target = $installed.'/'.$slug;
        $zip = new ZipArchive;
        $zip->open($path);
        foreach ($artifacts[$name]['entries'] as $entry => $_size) {
            if (str_contains($entry, '..') || str_starts_with($entry, '/')) {
                throw new RuntimeException('Unsafe archive path');
            }
            $content = $zip->getFromName($entry);
            $source = $root.'/packages/'.$slug.'/'.$entry;

            if ($entry === 'composer.json') {
                $a = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
                unset($a['version']);

                if ($a !== $manifest) {
                    throw new RuntimeException('Archive manifest source mismatch');
                }
            } elseif (! is_file($source) || hash('sha256', $content) !== hash_file('sha256', $source)) {
                throw new RuntimeException('Archive source mismatch: '.$slug.'/'.$entry);
            }
        }
        packageBudgetExtract($zip, $target);
        $zip->close();
        $prefixes[$slug] = $manifest['autoload']['psr-4'];
        $providers[$slug] = $manifest['extra']['laravel']['providers'];
    }
    $npm = glob($directory.'/*.tgz') ?: [];

    if (count($npm) !== 1) {
        throw new RuntimeException('Expected exactly one npm tarball; reuse release/build-archives.sh after pnpm build');
    }
    // Reject substitutions cheaply, then bind the tarball to a fresh build of this source tree.
    packageBudgetNpmArtifact($npm[0], $root.'/packages/core');
    $build = proc_open(['pnpm', '--dir', $root.'/packages/core', 'build'], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $buildPipes);

    if (! is_resource($build)) {
        throw new RuntimeException('Cannot start npm source build');
    }
    $buildOutput = stream_get_contents($buildPipes[1]);
    fclose($buildPipes[1]);

    if (proc_close($build) !== 0) {
        throw new RuntimeException('npm source build failed: '.$buildOutput);
    }
    $artifacts[basename($npm[0])] = packageBudgetNpmArtifact($npm[0], $root.'/packages/core');
    $dependencyHash = hash_file('sha256', $root.'/composer.lock');
    $profiles = [];

    try {
        // Interleave the two fixed profiles; every sample is a new PHP process.
        for ($repeat = 0; $repeat < 3; $repeat++) {
            foreach (['core-only' => ['core'], 'forum' => ['core', 'forum']] as $profile => $packages) {
                $input = ['root' => $root, 'installed' => $installed, 'prefixes' => $prefixes, 'providers' => $providers, 'packages' => $packages, 'profile' => $profile];
                $process = proc_open([PHP_BINARY, '-d', 'opcache.enable_cli=0', __DIR__.'/package-budget-bootstrap.php', base64_encode(json_encode($input, JSON_THROW_ON_ERROR))], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                $out = stream_get_contents($pipes[1]);
                $error = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);

                if (proc_close($process) !== 0) {
                    throw new RuntimeException('Artifact bootstrap failed: '.$out.$error);
                }
                $sample = json_decode($out, true, flags: JSON_THROW_ON_ERROR);

                if (isset($profiles[$profile]) && $profiles[$profile]['deterministic'] !== $sample['deterministic']) {
                    throw new RuntimeException('Nonrepeatable deterministic profile '.$profile);
                }
                $profiles[$profile]['profile'] = $profile;
                $profiles[$profile]['packages'] = $packages;
                $profiles[$profile]['deterministic'] = $sample['deterministic'];
                $profiles[$profile]['observation'] ??= ['host' => hash('sha256', php_uname()), 'php' => PHP_VERSION, 'dependencies' => $dependencyHash, 'cache' => 'cold-no-opcache', 'profile' => $profile, 'repeats' => 3];
                $profiles[$profile]['observation']['boot_ms'][] = $sample['boot_ms'];
                $profiles[$profile]['observation']['memory_bytes'][] = $sample['memory_bytes'];
            }
        }
    } finally {
        packageBudgetRemoveTree($installed);
    }
    foreach ($profiles as $profile => &$data) {
        foreach ($artifacts as $name => $artifact) {
            if (str_contains($name, '-forum-') && $profile === 'core-only') {
                continue;
            }
            $kind = str_ends_with($name, '.tgz') ? 'npm' : (str_contains($name, '-forum-') ? 'php_forum' : 'php_core');
            foreach (['compressed_bytes', 'unpacked_bytes', 'files'] as $axis) {
                $data['deterministic'][$kind.'_'.$axis] = $artifact[$axis];
            }
        }
        foreach (['compressed_bytes', 'unpacked_bytes', 'files'] as $axis) {
            $data['deterministic']['php_total_'.$axis] = $data['deterministic']['php_core_'.$axis] + ($data['deterministic']['php_forum_'.$axis] ?? 0);
        }
        $data['deterministic'] = packageBudgetCanonical($data['deterministic']);
    }
    unset($data);
    $delta = [];
    foreach ($profiles['core-only']['deterministic'] as $axis => $value) {
        if (is_int($value)) {
            $delta[$axis] = $profiles['forum']['deterministic'][$axis] - $value;
        }
    }

    return ['schema' => 'chatom.package-budgets/v1', 'input_sha' => trim(shell_exec('git -C '.escapeshellarg($root).' rev-parse HEAD')), 'source_tree' => hash('sha256', packageBudgetJson($sources)), 'package_sources' => $sources,
        'tool_sha256' => hash_file('sha256', __FILE__), 'bootstrap_sha256' => hash_file('sha256', __DIR__.'/package-budget-bootstrap.php'),
        'environment' => ['php' => PHP_VERSION, 'laravel' => IlluminateVersion($root), 'composer' => trim(shell_exec('composer --version 2>/dev/null')), 'node' => trim(shell_exec('node --version')), 'dependency_lock_sha256' => $dependencyHash, 'harness' => 'fresh isolated Testbench, SQLite :memory:, extracted release archives, shared locked framework dependencies'],
        'artifacts' => $artifacts, 'profiles' => $profiles, 'forum_delta' => $delta];
}

function IlluminateVersion(string $root): string
{
    $lock = json_decode(file_get_contents($root.'/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
    foreach ($lock['packages'] as $package) {
        if ($package['name'] === 'laravel/framework') {
            return $package['version'];
        }
    }

    throw new RuntimeException('Laravel dependency missing');
}

if (PHP_SAPI === 'cli' && realpath($argv[0] ?? '') === __FILE__) {
    try {
        $options = getopt('', ['capture:', 'output:', 'check', 'candidate:', 'base:', 'changes:', 'artifacts:']);
        $root = dirname(__DIR__);

        if (isset($options['capture'], $options['output'])) {
            $receipt = packageBudgetCapture(realpath($options['capture']) ?: throw new RuntimeException('Missing artifact directory'), $root);
            file_put_contents($options['output'], json_encode($receipt, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
            echo 'captured '.$options['output']."\n";
            exit(0);
        }

        if (! isset($options['check'])) {
            throw new RuntimeException('Use --capture=<release-artifacts> --output=<receipt> or --check [--candidate=<receipt>]');
        }
        $read = static fn (string $path): array => json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $base = $read($options['base'] ?? $root.'/tests/Fixtures/Budgets/package-artifacts.json');
        $artifactDirectory = realpath($options['artifacts'] ?? $root.'/var/package-budgets/archives') ?: throw new RuntimeException('Build the release archives before --check');
        $actual = packageBudgetCapture($artifactDirectory, $root);
        $candidate = isset($options['candidate']) ? $read($options['candidate']) : $actual;
        $changes = $read($options['changes'] ?? $root.'/tests/Fixtures/Budgets/changes.json');
        $errors = packageBudgetCompare($base, $candidate, $changes['changes']);
        foreach (['core-only', 'forum'] as $profile) {
            if ($candidate['profiles'][$profile]['deterministic'] !== $actual['profiles'][$profile]['deterministic']) {
                $errors[] = $profile.': receipt does not match fresh artifact bootstrap';
            }
        }
        $sources = [];
        foreach (['core', 'forum'] as $slug) {
            $sources[$slug] = chatomPackageSourceHash($root.'/packages/'.$slug);
        }
        $errors = [...$errors, ...packageBudgetVerifyArtifacts($candidate, $artifactDirectory, $sources)];
        foreach (['core-only', 'forum'] as $profile) {
            echo $profile.' '.json_encode(packageBudgetObservation($base['profiles'][$profile]['observation'], $candidate['profiles'][$profile]['observation']))."\n";
        }
        foreach ($errors as $error) {
            fwrite(STDERR, $error."\n");
        }
        exit($errors === [] ? 0 : 1);
    } catch (Throwable $error) {
        fwrite(STDERR, 'PACKAGE_BUDGET_ERROR: '.$error->getMessage()."\n");
        exit(1);
    }
}
