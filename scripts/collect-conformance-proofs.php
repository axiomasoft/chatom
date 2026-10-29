<?php

declare(strict_types=1);

require_once __DIR__.'/architecture-conformance.php';

const CONFORMANCE_PROOF_CONTROLS = 'tests/Arch/fixtures/conformance-proof-controls.json';

/** Inventory is deliberately total: a source/document reference is not silently converted to a passing test. */
function conformanceProofInventory(array $registry, string $root): array
{
    $manifest = conformanceReadJson($root.'/'.CONFORMANCE_PROOF_CONTROLS);
    $controls = ($manifest['schema'] ?? null) === 'chatom-proof-controls/v1' ? ($manifest['cases'] ?? []) : [];
    $bindings = [];
    foreach ($registry['invariants'] ?? [] as $row) {
        foreach (['positive', 'negative'] as $kind) {
            foreach ($row['proof'][$kind] ?? [] as $proof) {
                $parsed = conformanceRef($proof);
                $control = $controls[$proof] ?? null;
                $reason = match (true) {
                    $parsed === null => 'INVALID_REFERENCE',
                    ! str_ends_with($parsed[0], 'Test.php') => 'NON_RUNNER_REFERENCE',
                    $parsed[1] === null => 'EXPLICIT_SELECTOR_REQUIRED',
                    ! is_file($root.'/'.$parsed[0]) => 'TEST_SOURCE_MISSING',
                    ! is_array($control) => 'CONTROL_MISSING',
                    ($control['kind'] ?? null) !== $kind => 'CONTROL_KIND_MISMATCH',
                    ($control['assertions'] ?? []) === [] => 'CONTROL_ASSERTIONS_MISSING',
                    default => 'CONTROL_READY_NOT_RUN',
                };
                $bindings[] = ['invariant' => $row['id'], 'kind' => $kind, 'proof_ref' => $proof, 'reason' => $reason];
            }
        }
    }

    return $bindings;
}

function conformanceProofArtifact(string $root, string $path): array
{
    if (! is_file($root.'/'.$path)) {
        throw new RuntimeException('Missing runner artifact: '.$path);
    }

    return ['path' => $path, 'sha256' => hash_file('sha256', $root.'/'.$path)];
}

function conformanceProofWrite(string $root, string $path, array $value): array
{
    $stream = fopen($root.'/'.$path, 'x');

    if ($stream === false) {
        throw new RuntimeException('Evidence already exists or cannot be created: '.$path);
    }
    fwrite($stream, json_encode($value, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
    fclose($stream);

    return conformanceProofArtifact($root, $path);
}

/** Only a literal canonical test description is executable; no caller-supplied shell commands or suite selectors. */
function conformanceProofRunner(string $proof, string $directory, string $database = 'sqlite'): array
{
    $parsed = conformanceRef($proof);

    if ($parsed === null || $parsed[1] === null || ! str_ends_with($parsed[0], 'Test.php')) {
        throw new InvalidArgumentException('A canonical file and exact test description are required.');
    }

    if (! in_array($database, ['sqlite', 'pgsql', 'mysql'], true)) {
        throw new InvalidArgumentException('Unsupported proof database.');
    }

    if ($database !== 'sqlite') {
        $sqlite = conformanceProofRunner($proof, $directory);

        return ['bash', 'scripts/test-db.sh', $database, $parsed[0], $sqlite[4], $sqlite[5], $sqlite[6]];
    }

    return [PHP_BINARY, 'scripts/with-clean-testbench.php', 'vendor/bin/pest', $parsed[0],
        '--configuration=phpunit.xml', '--filter', '/^(?:.*::)?(?:it )?'.preg_quote($parsed[1], '/').'(?:(?: with [^\r\n]+)? with data set (?:"[^\r\n]+"|#[0-9]+))?$/D',
        '--colors=never', '--log-junit='.$directory.'/junit.xml'];
}

/** Run one selected case, keeping stdout/stderr and detector output separate and unmodified. */
function conformanceProofExecute(string $root, string $proof, string $directory, string $sha, array $sourceFiles): array
{
    $controls = conformanceReadJson($root.'/'.CONFORMANCE_PROOF_CONTROLS)['cases'] ?? [];
    $database = $controls[$proof]['input']['database'] ?? 'sqlite';
    $command = conformanceProofRunner($proof, $directory, $database);
    $environment = getenv();
    $environment['DB_CONNECTION'] = 'sqlite';
    $environment['DB_DATABASE'] = ':memory:';
    // The clean framework skeleton has no App\Models\User; use Testbench's actual model default.
    $environment['AUTH_MODEL'] = 'Illuminate\Foundation\Auth\User';
    $environment['CHATOM_PROOF_REPORT'] = $directory.'/detector.json';

    if ($database !== 'sqlite') {
        $environment['TEST_LOG_DIR'] = $directory;
        $environment['DB_PARALLEL'] = '0';
        $environment['DB_KEEP'] = '0';
        $environment['PHP_IMAGE_RUN'] = 'PHP84';
    }
    $junitPath = $directory.'/'.($database === 'sqlite' ? 'junit.xml' : $database.'-junit.xml');
    $discoveryCommand = [...$command, '--list-tests-xml='.$directory.'/inventory.xml'];
    $discovery = proc_open($discoveryCommand, [0 => ['pipe', 'r'], 1 => ['file', $root.'/'.$directory.'/discovery.log', 'w'], 2 => ['file', $root.'/'.$directory.'/discovery.stderr.log', 'w']], $discoveryPipes, $root, $environment);

    if (! is_resource($discovery)) {
        throw new RuntimeException('Could not start native test discovery.');
    }
    fclose($discoveryPipes[0]);
    $discoveryExit = proc_close($discovery);

    if ($discoveryExit !== 0 || ! is_file($root.'/'.$directory.'/inventory.xml')) {
        return [null, ['proof_ref' => $proof, 'reason' => 'NATIVE_DISCOVERY_FAILED', 'exit_code' => $discoveryExit,
            'command' => implode(' ', array_map('escapeshellarg', $discoveryCommand)), 'runner_output' => conformanceProofArtifact($root, $directory.'/discovery.log'), 'runner_stderr' => conformanceProofArtifact($root, $directory.'/discovery.stderr.log')]];
    }
    $inventory = conformanceProofArtifact($root, $directory.'/inventory.xml');
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $root.'/'.$directory.'/runner.log', 'w'],
        2 => ['file', $root.'/'.$directory.'/runner.stderr.log', 'w']], $pipes, $root, $environment);

    if (! is_resource($process)) {
        throw new RuntimeException('Could not start the canonical test runner.');
    }
    fclose($pipes[0]);
    $exit = proc_close($process);
    $log = conformanceProofArtifact($root, $directory.'/runner.log');
    $stderr = conformanceProofArtifact($root, $directory.'/runner.stderr.log');
    $failure = ['proof_ref' => $proof, 'command' => implode(' ', array_map('escapeshellarg', $command)),
        'exit_code' => $exit, 'runner_output' => $log, 'runner_stderr' => $stderr];

    if ($exit !== 0) {
        return [null, [...$failure, 'reason' => 'RUNNER_FAILED']];
    }

    if (! is_file($root.'/'.$junitPath) || ! is_file($root.'/'.$directory.'/detector.json')) {
        return [null, [...$failure, 'reason' => 'RUNNER_PROOF_ABSENT']];
    }
    $junit = conformanceProofArtifact($root, $junitPath);
    $cases = conformanceJUnitCases($root, [$junit], [], [$inventory]);
    $output = conformanceProofArtifact($root, $directory.'/detector.json');
    $report = conformanceReadJson($root.'/'.$output['path']);
    $actual = $report['cases'][0] ?? [];
    $controls = conformanceReadJson($root.'/'.CONFORMANCE_PROOF_CONTROLS)['cases'] ?? [];

    // No zero-test greens, prefix matches, unrelated cases, skips, or wrapper assertion totals.
    if ($cases === null || array_filter($cases, static fn (array $case): bool => ! conformanceCaseMatches($case, $proof) || $case['assertions'] < 1) !== []
        || ! conformanceProofDatasetsMatch($actual, $cases, $controls[$proof] ?? []) || count($report['cases'] ?? []) !== 1
        || ($report['schema'] ?? null) !== 'chatom-detector-report/v1'
        || ($report['source_sha'] ?? null) !== $sha || ($actual['proof_ref'] ?? null) !== $proof
        || ! is_array($report['environment'] ?? null)) {
        return [null, [...$failure, 'reason' => 'RUNNER_CASE_NOT_PROVEN']];
    }

    if (conformanceHead($root) !== $sha || conformanceSourceDirty($root) || conformanceSourceFiles($root) !== $sourceFiles) {
        return [null, [...$failure, 'reason' => 'SOURCE_DRIFT']];
    }
    $run = [...$failure, 'source_sha' => $sha, 'source_files' => $sourceFiles, 'assertions' => array_sum(array_column($cases, 'assertions')),
        'skips' => [], 'environment' => $report['environment'], 'proof_ref' => $proof,
        'test_sha256' => hash_file('sha256', $root.'/'.conformanceRef($proof)[0]),
        'fixture' => ['path' => CONFORMANCE_PROOF_CONTROLS, 'sha256' => hash_file('sha256', $root.'/'.CONFORMANCE_PROOF_CONTROLS)],
        'detector_version' => $actual['detector_version'] ?? null, 'reports' => [$junit], 'test_inventory' => $inventory, 'output' => $output,
        'observations' => [['contains' => $proof, 'passed' => str_contains((string) conformanceArtifact($root, $output), $proof)]],
        'diagnostic' => $actual['diagnostic'] ?? null,
        'invalid_rejected' => ($actual['kind'] ?? null) === 'negative' && ($actual['outcome'] ?? null) === 'rejected'];

    return [conformanceProofWrite($root, $directory.'/run.json', $run), null];
}

/** Produces proof inputs/receipts only. Historical checks, sessions, approvals and phase reviews remain coordinator inputs. */
function conformanceProofCollection(string $root, array $registry, array $selected = [], ?string $output = null): array
{
    $inventory = conformanceProofInventory($registry, $root);
    $sha = conformanceHead($root);
    $dirty = conformanceSourceDirty($root);
    $result = ['schema' => 'chatom-proof-collection/v1', 'source_sha' => $dirty ? null : $sha,
        'checkout_head' => $sha, 'source_dirty' => $dirty,
        'registry_digest' => conformanceRegistryDigest($registry), 'complete' => false,
        'required_bindings' => count($inventory), 'inputs' => [], 'receipts' => [], 'unproven' => $inventory, 'failures' => [],
        'commands' => []];
    foreach ($inventory as $binding) {
        if ($binding['reason'] === 'CONTROL_READY_NOT_RUN') {
            $proof = $binding['proof_ref'];
            $command = [PHP_BINARY, 'scripts/collect-conformance-proofs.php', '--collect', '--proof='.$proof,
                '--output=artifacts/architecture/proof-'.substr(hash('sha256', $proof), 0, 12).'-fresh'];
            $result['commands'][$proof] = implode(' ', array_map('escapeshellarg', $command));
        }
    }

    if ($output === null) {
        return [0, $result];
    }

    if ($selected === []) {
        return [2, [...$result, 'failures' => [['reason' => 'EXPLICIT_PROOF_SELECTION_REQUIRED']]]];
    }

    if ($sha === null || $dirty) {
        return [1, [...$result, 'failures' => [['reason' => 'SOURCE_DRIFT', 'detail' => 'Commit/freeze product sources before collecting; no source override is accepted.']]]];
    }

    if (($registry['schema'] ?? null) !== 'chatom-invariants/v1' || ($registry['digest'] ?? null) !== conformanceRegistryDigest($registry)) {
        return [1, [...$result, 'failures' => [['reason' => 'REGISTRY_DIGEST_STALE']]]];
    }

    if (conformanceRef($output) !== [$output, null] || ! str_starts_with($output, 'artifacts/architecture/')
        || str_contains($output, '//') || is_link($root.'/artifacts') || is_link($root.'/artifacts/architecture')) {
        throw new InvalidArgumentException('Output must be a fresh directory under artifacts/architecture/.');
    }
    $ancestor = $root.'/'.$output;
    while (! file_exists($ancestor) && ! is_link($ancestor)) {
        $ancestor = dirname($ancestor);
    }
    $resolvedAncestor = realpath($ancestor);
    $evidenceBase = $root.'/artifacts/architecture';

    if ($resolvedAncestor === false || ($resolvedAncestor !== $root && $resolvedAncestor !== $root.'/artifacts'
        && $resolvedAncestor !== $evidenceBase && ! str_starts_with($resolvedAncestor, $evidenceBase.'/'))
        || file_exists($root.'/'.$output) || is_link($root.'/'.$output)
        || ! mkdir($root.'/'.$output, 0700, true)) {
        throw new RuntimeException('Output must be new and confined to the repository: '.$output);
    }
    $sourceFiles = conformanceSourceFiles($root);
    foreach (array_unique($selected) as $proof) {
        $bindings = array_values(array_filter($inventory, static fn (array $binding): bool => $binding['proof_ref'] === $proof));
        $ready = array_values(array_filter($bindings, static fn (array $binding): bool => $binding['reason'] === 'CONTROL_READY_NOT_RUN'));

        if ($ready === []) {
            $result['failures'][] = ['proof_ref' => $proof, 'reason' => $bindings[0]['reason'] ?? 'UNKNOWN_PROOF_REFERENCE'];

            continue;
        }
        $directory = $output.'/'.hash('sha256', $proof);
        mkdir($root.'/'.$directory, 0700);
        [$raw, $failure] = conformanceProofExecute($root, $proof, $directory, $sha, $sourceFiles);

        if ($failure !== null) {
            $result['failures'][] = $failure;

            continue;
        }
        $input = ['raw' => $raw, 'bindings' => array_map(static fn (array $binding): array => array_intersect_key($binding, array_flip(['invariant', 'kind'])), $ready)];
        [$receipts, $errors] = conformanceCollectProofs($registry, $root, [$input]);

        if ($errors !== []) {
            $result['failures'][] = ['proof_ref' => $proof, 'reason' => 'PROOF_INVALID', 'diagnostics' => $errors];

            continue;
        }
        $result['inputs'][] = $input;
        $result['receipts'] = [...$result['receipts'], ...$receipts];
    }
    $proven = [];
    foreach ($result['receipts'] as $receipt) {
        $proven[$receipt['invariant'].'/'.$receipt['kind'].'/'.$receipt['proof_ref']] = true;
    }
    $result['unproven'] = array_values(array_filter($inventory, static fn (array $binding): bool => ! isset($proven[$binding['invariant'].'/'.$binding['kind'].'/'.$binding['proof_ref']])));
    $failed = array_column($result['failures'], 'reason', 'proof_ref');
    foreach ($result['unproven'] as &$binding) {
        $binding['reason'] = $failed[$binding['proof_ref']] ?? $binding['reason'];
    }
    unset($binding);
    $result['complete'] = $result['unproven'] === [];
    conformanceProofWrite($root, $output.'/collection.json', $result);

    return [$result['failures'] === [] ? 0 : 1, $result];
}

function conformanceProofCollectorRun(array $arguments): array
{
    $root = dirname(__DIR__);
    $selected = [];
    $output = null;
    $collect = false;
    $inventory = false;
    foreach ($arguments as $argument) {
        if ($argument === '--help') {
            return [0, "Usage: php scripts/collect-conformance-proofs.php --inventory\n"
                ."       php scripts/collect-conformance-proofs.php --collect --proof='<canonical proof_ref>' [--proof=...] --output=artifacts/architecture/<fresh-directory>\n"
                ."Options: --root=<checkout>. Collection requires clean committed sources and selects individual controls only.\n"
                ."collection.json lists reusable raw inputs, passing receipts and every remaining unproven binding. It is not a qualification bundle.\n"
                ."Exit 0 means the selected controls passed; inspect complete/unproven for registry coverage. Use a fresh output directory for every run.\n"];
        } elseif ($argument === '--collect') {
            $collect = true;
        } elseif ($argument === '--inventory') {
            $inventory = true;
        } elseif (str_starts_with($argument, '--root=')) {
            $root = substr($argument, 7);
        } elseif (str_starts_with($argument, '--proof=')) {
            $selected[] = substr($argument, 8);
        } elseif (str_starts_with($argument, '--output=')) {
            $output = substr($argument, 9);
        } else {
            return [2, 'Unknown option: '.$argument."\n"];
        }
    }

    if (($collect && ($inventory || $output === null || $selected === [])) || (! $collect && ($output !== null || $selected !== []))) {
        return [2, "Use --inventory or --collect with explicit --proof and --output.\n"];
    }

    try {
        $root = realpath($root) ?: throw new RuntimeException('Missing checkout root.');
        $registry = conformanceReadJson($root.'/'.CONFORMANCE_REGISTRY) ?? throw new RuntimeException('Missing canonical registry.');
        [$exit, $result] = conformanceProofCollection($root, $registry, $selected, $output);

        return [$exit, json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n"];
    } catch (Throwable $exception) {
        return [2, $exception->getMessage()."\n"];
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    [$exit, $report] = conformanceProofCollectorRun(array_slice($argv, 1));
    fwrite(STDOUT, $report);
    exit($exit);
}
