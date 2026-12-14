<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3).'/scripts/architecture-conformance.php';

/**
 * The architecture conformance registry and its three levels (scripts/architecture-conformance.php). The real registry
 * is checked structurally; every other behaviour is proved on synthetic workspaces, so a green real registry cannot
 * stand in for the negative controls. Fixtures are built here and discarded: nothing executes a tested command.
 */
const CONFORMANCE_TEST_SHA = '17168c71241ac8c9724748117a4cb78b5f6cd15b';
const CONFORMANCE_TEST_OTHER_SHA = '0000000000000000000000000000000000000001';

/** @var list<string> */
$GLOBALS['conformanceWorkspaces'] = [];
$GLOBALS['conformanceInitialHeads'] = [];

afterAll(function (): void {
    foreach ($GLOBALS['conformanceWorkspaces'] as $directory) {
        conformanceTestRemove($directory);
    }
});

function conformanceTestRemove(string $directory): void
{
    if (is_link($directory)) {
        unlink($directory);

        return;
    }
    foreach (array_map(static fn (string $name): string => $directory.'/'.$name, scandir($directory) ?: []) as $entry) {
        if (in_array(basename($entry), ['.', '..'], true)) {
            continue;
        }

        is_dir($entry) ? conformanceTestRemove($entry) : unlink($entry);
    }

    rmdir($directory);
}

/** @return array<string, mixed> */
function conformanceTestRealRegistry(): array
{
    return json_decode((string) file_get_contents(__DIR__.'/invariants.json'), true, flags: JSON_THROW_ON_ERROR);
}

/** @param array<string, mixed> $registry */
function conformanceTestSeal(array $registry): array
{
    $registry['digest'] = conformanceRegistryDigest($registry);

    return $registry;
}

/** A registry of the whole fixed identifier set in a throwaway root, every row verified against files that exist there. */
function conformanceTestWorkspace(string $status = 'verified', int $debt = 0): string
{
    $directory = sys_get_temp_dir().'/chatom-conformance-'.bin2hex(random_bytes(6));
    mkdir($directory.'/inventories', 0700, true);
    $GLOBALS['conformanceWorkspaces'][] = $directory;
    mkdir($directory.'/artifacts/architecture', 0700, true);
    file_put_contents($directory.'/source.txt', "source\n");
    file_put_contents($directory.'/proof.php', "<?php // alpha omega\n");
    file_put_contents($directory.'/.gitignore', "/artifacts/\n");
    file_put_contents($directory.'/phpunit.xml', '<phpunit><testsuites><testsuite name="Unit"><directory>tests/Unit</directory></testsuite><testsuite name="Feature"><directory>tests/Feature</directory></testsuite></testsuites></phpunit>');
    foreach (['tests/Unit', 'tests/Feature', 'packages/core/tests'] as $path) {
        mkdir($directory.'/'.$path, 0700, true);
        file_put_contents($directory.'/'.$path.'/ExampleTest.php', '<?php it("complete suite case", fn () => expect(true)->toBeTrue());');
    }
    file_put_contents($directory.'/packages/core/phpunit.xml', '<phpunit><testsuites><testsuite name="Unit"><directory>tests</directory></testsuite></testsuites></phpunit>');
    mkdir($directory.'/tests/Fixtures/Architecture', 0700, true);
    file_put_contents($directory.'/tests/Fixtures/Architecture/projections.json', json_encode(['database_matrix' => [
        ['proof' => 'tests/Feature/ExampleTest.php::lock and replay', 'engines' => ['mysql' => ['requirement' => 'required'], 'pgsql' => ['requirement' => 'required']]],
    ]]));
    $controls = [];
    foreach (['positive' => 'alpha', 'negative' => 'omega'] as $kind => $name) {
        $controls['proof.php::'.$name] = ['kind' => $kind, 'detector_version' => 'synthetic/v1',
            'input' => $kind === 'negative' ? [['source_file' => 'unapproved.php', 'occurrences' => 1]] : [],
            'diagnostic' => $kind === 'negative' ? 'RATCHET_WIDENED' : 'VALID_CONTROL', 'outcome' => $kind === 'negative' ? 'rejected' : 'accepted',
            'assertions' => ['ratchet_result' => $kind === 'negative' ? ['RATCHET_WIDENED'] : [], 'case_completed' => true]];
    }
    file_put_contents($directory.'/controls.json', json_encode(['schema' => 'chatom-proof-controls/v1', 'cases' => $controls]));
    file_put_contents($directory.'/adr.md', implode("\n", array_map(static fn (int $number): string => "- **Q{$number}** answer", range(1, 57)))."\n");
    file_put_contents($directory.'/inventories/write-seams.json', json_encode(['seams' => array_fill(0, $debt, ['caller' => 'x'])]));

    $rows = [];

    foreach (conformanceFixedIds() as $id) {
        $row = [
            'id' => $id, 'kind' => $id[0], 'title' => "Invariant {$id}", 'audit_lines' => '1-2', 'contract' => 'The selected guarantee.',
            'owner' => 'owner', 'disposition' => $id[0] === 'Q' ? 'answered' : 'complete_and_prove', 'status' => $status,
            'implementation_owners' => ['P1.1'], 'proof_owner' => 'P1.1', 'phase_gate' => 'P1.5', 'remaining_owners' => [],
            'security' => $id === 'A4', 'sources' => ['source.txt'],
            'proof' => $status === 'verified'
                ? ['positive' => ['proof.php::alpha'], 'negative' => ['proof.php::omega']]
                : ['positive' => ["tests/Future/{$id}Test.php::positive"], 'negative' => ["tests/Future/{$id}Test.php::negative"]],
        ];

        if ($id === 'A4' || $id === 'A23') {
            $row['migration_gated'] = true;
        }

        if ($id[0] === 'Q') {
            $row['answer_anchor'] = '**'.$id.'**';
        }

        $rows[] = $row;
    }

    file_put_contents($directory.'/invariants.json', json_encode(conformanceTestSeal([
        'schema' => 'chatom-invariants/v1', 'adr' => 'adr.md', 'digest' => '',
        'owners' => ['owner' => ['description' => 'An owner.', 'source' => 'source.txt']],
        'migration_contracts' => [['id' => 'owner-state-store', 'inventories' => [['path' => 'inventories/write-seams.json', 'required' => true]]]],
        'final_review' => ['state' => 'pending'],
        'qualification_checks' => conformanceQualificationChecks(),
        'phase_gates' => CONFORMANCE_PHASE_GATES,
        'invariants' => $rows,
    ]), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    $GLOBALS['conformanceInitialHeads'][$directory] = conformanceTestCommit($directory);

    return $directory;
}

/** Only throwaway fixtures are committed; the work repository is never mutated. */
function conformanceTestCommit(string $directory): string
{
    if (conformanceHead($directory) !== null && ! conformanceSourceDirty($directory)) {
        return conformanceHead($directory);
    }
    $commands = [['init', '-q'], ['add', '.'], ['-c', 'user.name=Conformance Fixture', '-c', 'user.email=fixture@example.invalid', 'commit', '-qm', 'Synthetic source identity', '--allow-empty']];
    foreach ($commands as $arguments) {
        $process = proc_open(['git', '-C', $directory, ...$arguments], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        if (proc_close($process) !== 0) {
            throw new RuntimeException($output);
        }
    }

    return conformanceHead($directory) ?? throw new RuntimeException('Fixture HEAD missing');
}

function conformanceTestSha(string $directory): string
{
    return $GLOBALS['conformanceInitialHeads'][$directory];
}

function conformanceTestJUnit(string $directory, string $name, array $cases): array
{
    $xml = new DOMDocument('1.0');
    $suite = $xml->appendChild($xml->createElement('testsuite'));
    foreach ($cases as $attributes) {
        $case = $suite->appendChild($xml->createElement('testcase'));
        foreach ($attributes as $key => $value) {
            $case->setAttribute($key, (string) $value);
        }
    }

    return conformanceTestArtifact($directory, $name.'.xml', $xml->saveXML());
}

/** @return array<string, mixed> */
function conformanceTestRegistryOf(string $directory): array
{
    return json_decode((string) file_get_contents($directory.'/invariants.json'), true, flags: JSON_THROW_ON_ERROR);
}

/** @param array<string, mixed> $registry */
function conformanceTestWriteRegistry(string $directory, array $registry, bool $seal = true): void
{
    file_put_contents($directory.'/invariants.json', json_encode($seal ? conformanceTestSeal($registry) : $registry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

/** Synthetic native records and runner artifacts are test inputs, never qualification receipts. */
function conformanceTestArtifact(string $directory, string $name, string $bytes): array
{
    $path = 'artifacts/architecture/'.$name;
    file_put_contents($directory.'/'.$path, $bytes);

    return ['path' => $path, 'sha256' => hash('sha256', $bytes)];
}

function conformanceTestNative(string $directory, string $session, string $provider, string $model, string $effort): array
{
    $records = $provider === 'codex'
        ? [['type' => 'session_meta', 'payload' => ['id' => $session, 'model_provider' => 'openai']], ['type' => 'turn_context', 'payload' => ['model' => $model, 'effort' => $effort]]]
        : [['type' => 'system', 'subtype' => 'init', 'session_id' => $session, 'model' => $model, 'effort' => $effort]];

    return ['provider' => $provider, 'model' => $model, 'effort' => $effort, 'session' => $session, 'items' => ['P1.1'],
        'native' => conformanceTestArtifact($directory, $session.'.jsonl', implode("\n", array_map(static fn (array $r): string => json_encode($r, JSON_THROW_ON_ERROR), $records)))];
}

/** @return array<string, mixed> */
function conformanceTestReceipts(string $directory, ?string $sha = null): array
{
    $head = conformanceTestCommit($directory);
    $sha ??= $head;
    $registry = conformanceTestRegistryOf($directory);
    $receipts = [];

    foreach (conformanceFixedIds() as $id) {
        foreach (['positive', 'negative'] as $kind) {
            $proof = 'proof.php::'.($kind === 'positive' ? 'alpha' : 'omega');
            $control = conformanceReadJson($directory.'/controls.json')['cases'][$proof];
            $fixture = ['path' => 'controls.json', 'sha256' => hash_file('sha256', $directory.'/controls.json')];
            $actual = array_column(conformanceRatchetFindings([], $control['input']), 0);
            $output = conformanceTestArtifact($directory, $kind.'-output.txt', json_encode(['schema' => 'chatom-detector-report/v1', 'source_sha' => $sha, 'source_dirty' => false,
                'environment' => ['php' => '8.4.1', 'database' => 'sqlite'], 'cases' => [[
                    'proof_ref' => $proof, 'kind' => $kind, 'fixture_sha256' => $fixture['sha256'], 'detector_version' => 'synthetic/v1',
                    'diagnostic' => $actual[0] ?? 'VALID_CONTROL', 'outcome' => $actual === [] ? 'accepted' : 'rejected',
                    'assertions' => ['ratchet_result' => ['actual' => $actual, 'passed' => $actual === $control['assertions']['ratchet_result']], 'case_completed' => ['actual' => true, 'passed' => true]],
                ]]], JSON_THROW_ON_ERROR));
            $run = ['source_sha' => $sha, 'command' => "/usr/bin/php8.4 vendor/bin/pest --filter {$id}", 'exit_code' => 0, 'assertions' => 2, 'skips' => [],
                'environment' => ['php' => '8.4.1', 'database' => 'sqlite'], 'proof_ref' => $proof, 'test_sha256' => hash_file('sha256', $directory.'/proof.php'),
                'fixture' => $fixture, 'detector_version' => 'synthetic/v1',
                'reports' => [conformanceTestJUnit($directory, $kind, [['file' => 'proof.php', 'name' => $kind === 'positive' ? 'alpha' : 'omega', 'assertions' => 2]])],
                'output' => $output, 'observations' => [['contains' => $proof, 'passed' => true]], 'diagnostic' => $control['diagnostic'], 'invalid_rejected' => $kind === 'negative'];
            $receipts[] = ['proof_ref' => $proof, 'environment' => $run['environment'], 'raw' => conformanceTestArtifact($directory, $sha.'-'.$id.'-'.$kind.'.json', json_encode($run, JSON_THROW_ON_ERROR)), 'invariant' => $id, 'kind' => $kind, 'command' => "/usr/bin/php8.4 vendor/bin/pest --filter {$id}", 'outcome' => 'pass', 'exit_code' => 0, 'assertions' => 2, 'skips' => [], 'source_sha' => $sha];
        }
    }

    $checks = [];
    foreach (conformanceQualificationChecks() as $required) {
        $checks[$required['id']] = conformanceTestCheck($directory, $required, $sha);
    }
    $phases = [];
    foreach (CONFORMANCE_PHASE_GATES as $gate) {
        $phases[$gate] = ['source_sha' => conformanceTestSha($directory), 'acceptance' => 'approved', 'raw' => conformanceTestArtifact($directory, $gate.'.json', json_encode([
            'source_sha' => conformanceTestSha($directory), 'review_kind' => 'code', 'round' => 1, 'verdict' => 'approved',
        ], JSON_THROW_ON_ERROR))];
    }

    return conformanceTestSealBundle([
        'schema' => 'chatom-conformance-receipts/v1', 'source_sha' => $sha, 'registry_digest' => conformanceRegistryDigest($registry),
        'executor' => ['provider' => 'claude-code', 'model' => 'claude-sonnet-5-5', 'session' => 'executor-session'],
        'implementation_sessions' => [conformanceTestNative($directory, 'executor-session', 'claude-code', 'claude-sonnet-5-5', 'high')],
        'source_files' => conformanceSourceFiles($directory), 'checks' => $checks, 'phase_reviews' => $phases,
        'environment' => ['php' => '8.4.1', 'database' => 'sqlite'], 'receipts' => $receipts, 'exceptions' => [], 'digest' => '',
    ]);
}

function conformanceTestCheck(string $directory, array $required, string $sha): array
{
    $id = $required['id'];
    $run = ['source_sha' => $sha, 'command' => $required['command'], 'exit_code' => 0, 'skips' => [], 'environment' => $required['environment']];

    if ($required['format'] === 'junit') {
        $cases = in_array($id, ['mysql-semantics', 'pgsql-semantics'], true)
            ? [['file' => 'tests/Feature/ExampleTest.php', 'name' => 'lock and replay', 'assertions' => 2]]
            : array_map(static fn (string $file): array => ['file' => $file, 'name' => 'complete suite case', 'assertions' => 2], conformanceSuiteFiles($directory, $required['coverage']));
        $inventory = new DOMDocument('1.0');
        $list = $inventory->appendChild($inventory->createElement('testSuite'));
        foreach ($cases as $case) {
            $method = $list->appendChild($inventory->createElement('testMethod'));
            $method->setAttribute('id', '::'.$case['name']);
        }
        // The real list-tests-xml inventory contains class-qualified native case IDs.
        // Give each synthetic case a class as well, so different suite files remain distinct.
        foreach ($cases as &$case) {
            $case['classname'] = str_replace('/', '_', $case['file']);
        }
        unset($case);
        foreach ($inventory->getElementsByTagName('testMethod') as $n => $method) {
            $method->setAttribute('id', $cases[$n]['classname'].'::'.$cases[$n]['name']);
        }
        $run['reports'] = [conformanceTestJUnit($directory, $id, $cases)];
        $run['test_inventory'] = conformanceTestArtifact($directory, $id.'-inventory.xml', $inventory->saveXML());
        $run['assertions'] = array_sum(array_column($cases, 'assertions'));
        $output = 'Full synthetic suite';
    } elseif ($required['format'] === 'phpstan') {
        $output = json_encode(['totals' => ['errors' => 0, 'file_errors' => 0], 'files' => [], 'errors' => []]);
    } else {
        $output = json_encode(['schema' => 'chatom-check-jobs/v1', 'coverage' => $required['coverage'], 'source_sha' => $sha, 'complete' => true,
            'jobs' => [['exit_code' => 0, 'skips' => [], 'output' => conformanceTestArtifact($directory, $id.'-job.log', 'Synthetic job output')]]]);
    }
    $run['output'] = conformanceTestArtifact($directory, $id.'-output.log', $output);

    return [...$run, 'outcome' => 'pass', 'raw' => conformanceTestArtifact($directory, $id.'-run.json', json_encode($run, JSON_THROW_ON_ERROR))];
}

/** @param array<string, mixed> $bundle */
function conformanceTestSealBundle(array $bundle): array
{
    $bundle['digest'] = conformanceBundleDigest($bundle);

    return $bundle;
}

/** @param array<string, mixed> $bundle */
function conformanceTestWriteBundle(string $directory, array $bundle): void
{
    file_put_contents($directory.'/artifacts/architecture/receipts.json', json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

/**
 * @param  array<string, mixed>  $bundle
 * @return array<string, mixed>
 */
function conformanceTestReview(string $directory, array $bundle): array
{
    $registry = conformanceTestRegistryOf($directory);

    return [
        'schema' => 'chatom-final-review/v1', 'review_kind' => 'code', 'verdict' => 'approved',
        'source_sha' => $bundle['source_sha'], 'bundle_digest' => $bundle['digest'],
        'reviewer' => ['provider' => 'codex', 'model' => 'gpt-6.1-sol', 'session' => 'reviewer-session'],
        'coverage' => conformanceFixedIds(),
        'dispositions' => array_column($registry['invariants'], 'disposition', 'id'),
        'findings' => [['id' => 'F1', 'severity' => 'minor', 'status' => 'open', 'confirmed' => true]],
    ];
}

/** @param array<string, mixed> $review */
function conformanceTestWriteReview(string $directory, array $review): void
{
    file_put_contents($directory.'/artifacts/architecture/review.json', json_encode($review, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

/**
 * @param  list<string>  $arguments
 * @return array{int, string, list<string>} exit code, report and the codes of the failures
 */
function conformanceTestRun(string $directory, array $arguments, ?string $sha = null): array
{
    $sha ??= conformanceHead($directory);
    [$code, $report] = conformanceRun([...$arguments, '--root='.$directory, '--registry='.$directory.'/invariants.json', '--receipts='.$directory.'/artifacts/architecture/receipts.json', '--review='.$directory.'/artifacts/architecture/review.json', '--source-sha='.$sha]);
    preg_match_all('~^FAIL ([A-Z_]+) ~m', $report, $codes);

    return [$code, $report, array_values(array_unique($codes[1]))];
}

/** A fully qualified workspace: every row verified, receipts for every proof, and an independent approving review. */
function conformanceTestQualified(): string
{
    $directory = conformanceTestWorkspace();
    $bundle = conformanceTestReceipts($directory);
    conformanceTestWriteBundle($directory, $bundle);
    conformanceTestWriteReview($directory, conformanceTestReview($directory, $bundle));

    return $directory;
}

/** A committed miniature checkout using the production collector, detector and real installed Pest runner. */
function conformanceTestCollectorWorkspace(): string
{
    $directory = conformanceTestWorkspace();
    $root = dirname(__DIR__, 3);
    foreach (['scripts/architecture-conformance.php', 'scripts/collect-conformance-proofs.php', 'scripts/with-clean-testbench.php',
        'tests/Arch/DocumentationBoundaryTest.php', 'tests/Arch/Support/ConformanceProofControl.php',
        'tests/Arch/fixtures/conformance-proof-controls.json'] as $path) {
        if (! is_dir(dirname($directory.'/'.$path))) {
            mkdir(dirname($directory.'/'.$path), 0700, true);
        }
        copy($root.'/'.$path, $directory.'/'.$path);
    }
    symlink($root.'/vendor', $directory.'/vendor');
    file_put_contents($directory.'/.gitignore', "/artifacts/\n/var/\n/vendor/\n/.phpunit.result.cache\n");
    file_put_contents($directory.'/tests/Pest.php', "<?php\n");
    file_put_contents($directory.'/phpunit.xml', '<phpunit bootstrap="vendor/autoload.php" failOnEmptyTestSuite="true" failOnRisky="true" beStrictAboutOutputDuringTests="true"><testsuites><testsuite name="Arch"><directory>tests/Arch</directory></testsuite></testsuites></phpunit>');
    $registry = conformanceTestRegistryOf($directory);
    $controls = conformanceReadJson($directory.'/tests/Arch/fixtures/conformance-proof-controls.json')['cases'];
    foreach ($registry['invariants'] as &$row) {
        if ($row['id'] === 'T01' || $row['id'] === 'A18') {
            $row['proof'] = ['positive' => [array_keys($controls)[0]], 'negative' => [array_keys($controls)[1]]];
        }
    }
    unset($row);
    file_put_contents($directory.'/tests/Fixtures/Architecture/invariants.json', json_encode(conformanceTestSeal($registry), JSON_THROW_ON_ERROR));
    conformanceTestCommit($directory);

    return $directory;
}
