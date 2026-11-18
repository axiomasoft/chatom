<?php

declare(strict_types=1);

require_once __DIR__.'/package-source-hash.php';
require_once __DIR__.'/measure-package-budgets.php';

/**
 * Proof identity of a receipt. Clock and one-shot boot samples are not part of it.
 *
 * @param  array<string, mixed>  $receipt
 * @return array<string, mixed>
 */
function consumerReceiptProof(array $receipt): array
{
    unset($receipt['observed_at']);

    if (isset($receipt['package_budgets']) && is_array($receipt['package_budgets'])) {
        unset($receipt['package_budgets']['boot_ms'], $receipt['package_budgets']['memory_bytes']);
    }

    $names = ['uuid' => [], 'topic' => []];

    return consumerReceiptCanonicalize($receipt, $names);
}

/**
 * The source receipt keeps the reproducible fingerprint. The literal per-run
 * digest stays in the raw evidence file written beside this call.
 *
 * @param  array<string, mixed>  $report
 * @return array<string, mixed>
 */
function consumerReceiptDropRawDigests(array $report): array
{
    if (! is_array($report['stage_evidence'] ?? null)) {
        return $report;
    }

    foreach ($report['stage_evidence'] as $stage => $row) {
        if (! is_array($row) || ! is_array($row['digests'] ?? null)) {
            continue;
        }

        unset($report['stage_evidence'][$stage]['digests']['definitions_raw']);
    }

    return $report;
}

/**
 * One complete file per run. The name is that run's clock and process, not "current".
 *
 * @param  array<string, mixed>  $report
 */
function consumerReceiptStoreRawLifecycle(string $rowId, string $observedAt, array $report): string
{
    $directory = dirname(__DIR__).'/var/consumer-evidence/'.$rowId;

    if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
        throw new RuntimeException('cannot create raw lifecycle evidence directory');
    }

    $name = str_replace(':', '-', $observedAt).'-'.getmypid().'.json';
    $final = $directory.'/'.$name;
    $partial = $final.'.partial';
    $encoded = json_encode([
        'evidence_role' => 'raw-lifecycle-run',
        'row_id' => $rowId,
        'observed_at' => $observedAt,
        'lifecycle' => $report,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";

    if (file_put_contents($partial, $encoded) === false || ! rename($partial, $final)) {
        throw new RuntimeException('cannot store raw lifecycle evidence');
    }

    return $final;
}

/** @param  array{uuid: array<string, string>, topic: array<string, string>}  $names */
function consumerReceiptCanonicalize(mixed $value, array &$names): mixed
{
    if (is_string($value)) {
        return consumerReceiptCanonicalString($value, $names);
    }

    if (! is_array($value)) {
        return $value;
    }

    if (! array_is_list($value)) {
        ksort($value);
    }

    foreach ($value as $key => $item) {
        $value[$key] = consumerReceiptCanonicalize($item, $names);
    }

    return $value;
}

/** @param  array{uuid: array<string, string>, topic: array<string, string>}  $names */
function consumerReceiptCanonicalString(string $value, array &$names): string
{
    $value = preg_replace(
        '/(var\/consumer-work\/cell-[A-Za-z0-9-]+)\.[A-Za-z0-9]+/',
        '$1.WORK',
        $value,
    ) ?? $value;
    $value = preg_replace_callback(
        '/lifecycle-topic-[0-9a-f]+/',
        static function (array $match) use (&$names): string {
            $names['topic'][$match[0]] ??= 'topic:'.(count($names['topic']) + 1);

            return $names['topic'][$match[0]];
        },
        $value,
    ) ?? $value;

    return preg_replace_callback(
        '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/',
        static function (array $match) use (&$names): string {
            $names['uuid'][$match[0]] ??= 'id:'.(count($names['uuid']) + 1);

            return $names['uuid'][$match[0]];
        },
        $value,
    ) ?? $value;
}

if (PHP_SAPI !== 'cli' || ! isset($argv[0]) || realpath((string) $argv[0]) !== realpath(__FILE__)) {
    return;
}

$rowFile = $argv[1] ?? '';
$appDir = $argv[2] ?? '';
$status = $argv[3] ?? '';
$artifactsDir = $argv[4] ?? '';
$receiptsDir = $argv[5] ?? '';

if ($rowFile === '' || $appDir === '' || $status === '' || $artifactsDir === '' || $receiptsDir === '') {
    fwrite(STDERR, "usage: consumer-receipt.php <row.json> <app-dir> <green|red> <artifacts> <receipts>\n");
    exit(1);
}

$row = json_decode(file_get_contents($rowFile), true, 512, JSON_THROW_ON_ERROR);
$artifactHashes = [];
$artifactMetrics = [];
foreach (glob($artifactsDir.'/*.zip') ?: [] as $zip) {
    $artifactHashes[basename($zip)] = hash_file('sha256', $zip);
    $artifactMetrics[basename($zip)] = packageBudgetArchive($zip);
}

$receipt = [
    'row_id' => $row['id'],
    'baseline' => $row['baseline'] ?? null,
    'profile' => $row['profile'] ?? null,
    'resolution_mode' => $row['resolution_mode'] ?? null,
    'scenario' => $row['scenario'] ?? 'install',
    'runtime' => $row['runtime'] ?? 'host',
    'expect' => $row['expect'],
    'status' => $status,
    'observed_at' => gmdate('c'),
    'php_cli' => PHP_VERSION,
    'composer' => trim((string) shell_exec('composer --version 2>/dev/null')),
    'artifact_sha256' => $artifactHashes,
    'artifact_metrics' => $artifactMetrics,
    'input_sha' => trim((string) shell_exec('git -C '.escapeshellarg(dirname(__DIR__)).' rev-parse HEAD')),
    'dependency_lock_sha256' => is_file($appDir.'/composer.lock') ? hash_file('sha256', $appDir.'/composer.lock') : null,
    'source_sha256' => [
        'axiomasoft/chatom' => chatomPackageSourceHash(dirname(__DIR__).'/packages/core'),
    ],
    'command' => 'scripts/test-consumer-install.sh',
];

if ($status === 'red') {
    $receipt['reason'] = $row['note'] ?? 'documented red row';
    $receipt['evidence'] = [
        'library_manifest_floor' => 'php ^8.2',
        'monorepo_pest' => trim((string) shell_exec('cd '.escapeshellarg(dirname(__DIR__)).' && composer show pestphp/pest 2>/dev/null | grep versions')),
    ];
} else {
    // What the packed install proved (scripts/test-consumer-install.sh): archive contents, install mode and the
    // owners of optional dependencies, and the deterministic smoke lines of the profile.
    $archiveCheck = $artifactsDir.'/archive-check.txt';
    $runtime = $appDir.'/runtime.json';
    $smoke = $appDir.'/smoke-uncached.txt';
    $receipt['evidence'] = [
        'archive_check' => is_file($archiveCheck) ? trim((string) file_get_contents($archiveCheck)) : null,
        'runtime' => is_file($runtime) ? json_decode((string) file_get_contents($runtime), true, 512, JSON_THROW_ON_ERROR) : null,
        'smoke' => is_file($smoke) ? array_values(array_filter(
            explode("\n", (string) file_get_contents($smoke)),
            static fn (string $line): bool => $line !== '' && ! str_starts_with($line, 'chatom-definitions-digest='),
        )) : null,
    ];
    $receipt['resolved'] = [
        'laravel/framework' => trim((string) shell_exec('cd '.escapeshellarg($appDir).' && composer show laravel/framework 2>/dev/null | grep versions')),
        'axiomasoft/chatom' => trim((string) shell_exec('cd '.escapeshellarg($appDir).' && composer show axiomasoft/chatom 2>/dev/null | grep versions')),
    ];
    $budget = $appDir.'/package-budgets.json';
    $receipt['package_budgets'] = is_file($budget) ? json_decode((string) file_get_contents($budget), true, flags: JSON_THROW_ON_ERROR) : null;
    foreach (['minimum' => $appDir.'/minimum.json', 'lifecycle' => $appDir.'/lifecycle-report.json'] as $key => $path) {
        if (! is_file($path)) {
            continue;
        }
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($decoded)) {
            $receipt[$key] = null;

            continue;
        }

        if ($key === 'lifecycle') {
            try {
                consumerReceiptStoreRawLifecycle((string) $row['id'], (string) $receipt['observed_at'], $decoded);
            } catch (RuntimeException $exception) {
                fwrite(STDERR, 'lifecycle receipt: '.$exception->getMessage()."\n");
                exit(1);
            }
            $decoded = consumerReceiptDropRawDigests($decoded);
        }

        $receipt[$key] = consumerReceiptStripSecrets($decoded);
    }

    if (($row['scenario'] ?? '') === 'forum-lifecycle') {
        $lifecycleProblems = consumerLifecycleReceiptProblems(is_array($receipt['lifecycle'] ?? null) ? $receipt['lifecycle'] : []);

        if ($lifecycleProblems !== []) {
            fwrite(STDERR, 'lifecycle receipt: '.implode('; ', $lifecycleProblems)."\n");
            exit(1);
        }
    }
}

/**
 * Stage evidence has to stay recoverable after the run. One final registry is not enough.
 *
 * @param  array<string, mixed>  $report
 * @return list<string>
 */
function consumerLifecycleReceiptProblems(array $report): array
{
    $required = [
        'forum-installed',
        'cache-parity',
        'cache-parity-cleared',
        'disabled-retain',
        'code-removed',
        'reinstalled',
        'uninstall-component',
    ];
    $problems = [];
    $evidence = $report['stage_evidence'] ?? null;

    if (! is_array($evidence)) {
        return ['missing stage evidence'];
    }

    foreach ($required as $stage) {
        $row = $evidence[$stage] ?? null;

        if (! is_array($row)) {
            $problems[] = 'missing stage evidence '.$stage;

            continue;
        }

        foreach (['registry', 'status', 'journal', 'digests', 'identities'] as $key) {
            if (! array_key_exists($key, $row)) {
                $problems[] = 'stage '.$stage.' is missing '.$key;
            }
        }

        $digests = $row['digests'] ?? null;

        if (! is_array($digests) || (string) ($digests['definitions'] ?? '') === '' || (string) ($digests['core_body_sha256'] ?? '') === '') {
            $problems[] = 'stage '.$stage.' is missing observed digests';
        }
    }

    $commands = $report['commands'] ?? null;

    if (! is_array($commands) || $commands === []) {
        $problems[] = 'missing command receipts';
    } else {
        $seen = [];

        foreach ($commands as $command) {
            if (! is_array($command) || ! is_string($command['name'] ?? null) || $command['name'] === ''
                || ! is_string($command['stage'] ?? null) || $command['stage'] === ''
                || ! is_int($command['exit'] ?? null)) {
                $problems[] = 'incomplete command evidence';

                break;
            }

            $seen[$command['stage']] = true;
        }

        foreach (['forum-installed', 'disabled-retain', 'code-removed', 'reinstalled', 'uninstall-component'] as $stage) {
            if (! isset($seen[$stage])) {
                $problems[] = 'missing command receipt for '.$stage;
            }
        }
    }

    return $problems;
}

/** @param array<string, mixed> $value */
function consumerReceiptStripSecrets(array $value): array
{
    foreach ($value as $key => $item) {
        if (is_string($key) && preg_match('/password|secret|credential/i', $key) === 1) {
            unset($value[$key]);

            continue;
        }

        if (is_array($item)) {
            $value[$key] = consumerReceiptStripSecrets($item);
        }
    }

    return $value;
}

$out = rtrim($receiptsDir, '/').'/'.$row['id'].'.json';
$encoded = json_encode($receipt, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";

// Observational fields move on every run. A second acceptance of the same proof must not
// rewrite the source receipt, or the conductor reports CHECKS_MUTATED.
if (is_file($out)) {
    $previous = json_decode((string) file_get_contents($out), true);

    if (is_array($previous) && consumerReceiptProof($previous) === consumerReceiptProof($receipt)) {
        fwrite(STDOUT, "receipt: {$out} unchanged\n");

        return;
    }
}

file_put_contents($out, $encoded);
fwrite(STDOUT, "receipt: {$out}\n");
