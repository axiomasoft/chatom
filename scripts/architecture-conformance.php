<?php

declare(strict_types=1);
use PHPUnit\Event\Facade;
use PHPUnit\Logging\TestDox\NamePrettifier;

/*
 * Architecture conformance: the registry of every audit obligation (T01-T56, A1-A25, Q1-Q57) and the three levels at
 * which it is checked. The registry (tests/Fixtures/Architecture/invariants.json) reads no runtime state and names no
 * lifecycle item; the tool reads files only and executes nothing.
 *
 *   php scripts/architecture-conformance.php --check                      structural consistency while developing
 *   php scripts/architecture-conformance.php --check --qualification      every proof exists and ran, nothing planned
 *   php scripts/architecture-conformance.php --check --closure            qualification + the independent final review
 *   php scripts/architecture-conformance.php --security-matrix            the security rows and their proofs only
 *   php scripts/architecture-conformance.php --update-digest              rewrite the registry digest after a reviewed edit
 *
 * Options: --root=<dir> --registry=<file> --receipts=<file> --review=<file> --source-sha=<sha>
 *
 * --check does not qualify: a planned row is accepted only with explicit future proof references, and an inventory of
 * migration debt is reported as migration_pending. --qualification refuses any planned row, any nonempty inventory, and
 * any missing, failed, skipped or unbound receipt. The independent final code review is the only thing it does not
 * need; --closure needs it, bound to the same source SHA and the same receipts bundle digest. A required invariant is
 * deleted from none of the levels: the fixed identifier set is compiled in here, not read from the registry.
 * The tool never needs its own result as an input: the registry digest covers the rows and the receipts digest covers
 * the receipts, both sealed before any run of the tool.
 */
const CONFORMANCE_REGISTRY = 'tests/Fixtures/Architecture/invariants.json';
const CONFORMANCE_RECEIPTS = 'artifacts/architecture/receipts.json';
const CONFORMANCE_REVIEW = 'artifacts/architecture/final-review.json';
const CONFORMANCE_DISPOSITIONS = ['preserve_adapted', 'complete_and_prove', 'answered'];
const CONFORMANCE_STATUSES = ['planned', 'verified'];
// Frozen after the owner-boundary migration: no package-graph allowance remains. Updating the current snapshot
// cannot increase this ceiling. A changed ceiling is an explicit contract change to this gate.
const CONFORMANCE_PACKAGE_GRAPH_BASELINE = [];
const CONFORMANCE_QUALIFICATION_CHECKS = ['php-suite', 'package-suites', 'phpstan', 'contracts-docs', 'composer-consumers', 'npm-consumers', 'mysql-semantics', 'pgsql-semantics', 'support-minimum', 'support-current'];
const CONFORMANCE_PHASE_GATES = ['P1.5', 'P2.6', 'P3.10', 'P4.5', 'P5.5'];

/** Compare identities and occurrence ceilings with a frozen baseline, independently of today's scanner snapshot. */
function conformanceRatchetFindings(array $baseline, array $current): array
{
    $errors = [];
    $counts = [];
    foreach ($baseline as $entry) {
        $key = conformanceHash(array_intersect_key($entry, array_flip(['source_file', 'source_class', 'target_fqcn', 'kind', 'owner'])));
        $counts[$key] = $entry['occurrences'] ?? 1;
    }
    $seen = [];
    foreach ($current as $entry) {
        $key = conformanceHash(array_intersect_key($entry, array_flip(['source_file', 'source_class', 'target_fqcn', 'kind', 'owner'])));
        $count = $entry['occurrences'] ?? 1;

        if (! is_int($count) || $count < 1 || isset($seen[$key]) || ! isset($counts[$key]) || $count > $counts[$key]) {
            conformanceAdd($errors, 'RATCHET_WIDENED', (string) ($entry['source_file'] ?? '?'), 'new identity, duplicate or occurrence ceiling exceeds the frozen baseline.');
        }
        $seen[$key] = true;
    }

    return $errors;
}

/** @return list<string> */
function conformanceFixedIds(): array
{
    $ids = [];

    foreach (range(1, 56) as $number) {
        $ids[] = sprintf('T%02d', $number);
    }

    foreach (range(1, 25) as $number) {
        $ids[] = 'A'.$number;
    }

    foreach (range(1, 57) as $number) {
        $ids[] = 'Q'.$number;
    }

    return $ids;
}

/** Key-sorted recursively (lists keep their order), so a digest does not depend on how a file was written. */
function conformanceCanonical(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }

    $value = array_map('conformanceCanonical', $value);

    if (! array_is_list($value)) {
        ksort($value);
    }

    return $value;
}

function conformanceHash(mixed $value): string
{
    return hash('sha256', json_encode(conformanceCanonical($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

/** @param array<string, mixed> $registry */
function conformanceRegistryDigest(array $registry): string
{
    $rows = array_values(array_filter((array) ($registry['invariants'] ?? []), 'is_array'));
    usort($rows, static fn (array $a, array $b): int => strcmp((string) ($a['id'] ?? ''), (string) ($b['id'] ?? '')));

    return conformanceHash(['invariants' => $rows]);
}

/** @param array<string, mixed> $bundle */
function conformanceBundleDigest(array $bundle): string
{
    unset($bundle['digest']);

    return conformanceHash($bundle);
}

/** Content-addressed evidence is confined to the evidence directory, never a plan or the bundle itself. */
function conformanceArtifact(string $root, mixed $artifact): ?string
{
    if (! is_array($artifact) || ! is_string($artifact['path'] ?? null)
        || ! str_starts_with($artifact['path'], 'artifacts/architecture/') || conformanceRef($artifact['path']) === null
        || ! is_string($artifact['sha256'] ?? null)) {
        return null;
    }
    $path = realpath($root.'/'.$artifact['path']);
    $base = realpath($root.'/artifacts/architecture');

    if ($path === false || $base === false || ! str_starts_with($path, $base.'/') || ! is_file($path)
        || hash_file('sha256', $path) !== $artifact['sha256']) {
        return null;
    }

    return (string) file_get_contents($path);
}

/** The source inventory excludes only generated evidence, local outputs and planning material. */
function conformanceSourceFiles(string $root): array
{
    $files = [];
    $head = conformanceHead($root);
    $paths = $head !== null
        ? explode("\0", (string) shell_exec('git -C '.escapeshellarg($root).' ls-files -z --cached --others --exclude-standard'))
        : array_map(static fn (SplFileInfo $file): string => substr($file->getPathname(), strlen($root) + 1), iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS))));
    foreach ($paths as $path) {
        if ($path === '' || preg_match('~^(?:plans/|var/|artifacts/architecture/|tests/Consumer/receipts/|tests/Consumers/(?:Laravel|TypeScript)/receipts/|\.git/)~', $path) === 1) {
            continue;
        }

        if (is_file($root.'/'.$path)) {
            $files[$path] = hash_file('sha256', $root.'/'.$path);
        }
    }
    ksort($files);

    return $files;
}

/** Evidence may be created after freeze; a dirty product tree never represents its HEAD SHA. */
function conformanceSourceDirty(string $root): bool
{
    if (conformanceHead($root) === null) {
        return true;
    }
    $prefix = 'git -C '.escapeshellarg($root).' ';
    $paths = (string) shell_exec($prefix.'diff --name-only -z HEAD')."\0".(string) shell_exec($prefix.'ls-files -z --others --exclude-standard');
    foreach (explode("\0", $paths) as $path) {
        if ($path !== '' && preg_match('~^(?:plans/|var/|artifacts/architecture/|tests/Consumer/receipts/|tests/Consumers/(?:Laravel|TypeScript)/receipts/)~', $path) !== 1) {
            return true;
        }
    }

    return false;
}

/** Native Codex JSONL or a Claude Code init record; a free-form identity assertion is not provenance. */
function conformanceNativeSession(string $root, array $session): bool
{
    $raw = conformanceArtifact($root, $session['native'] ?? null);

    if ($raw === null) {
        return false;
    }
    $identity = [];
    $record = json_decode($raw, true);

    if (($record['$schema'] ?? null) === 'urn:swissknifeman:task:plan:item:v1') {
        // Earlier native lifecycle records preserved the executor even when the CLI stream was retired.
        // Read the immutable completed record as-is; never manufacture a CLI session transcript.
        if (! in_array($record['status'] ?? null, ['done', 'done_with_deviations'], true)
            || empty($record['result']['started_at']) || empty($record['result']['finished_at'])
            || (isset($session['items']) && ! in_array($record['id'], $session['items'], true))) {
            return false;
        }
        $identity = $record['result']['executor'] ?? [];
    } elseif (($record['schema'] ?? null) === 'chatom-native-execution-binding/v1') {
        $frameText = conformanceArtifact($root, $record['frame'] ?? null);
        $requestText = conformanceArtifact($root, $record['registration_request'] ?? null);
        $receiptText = conformanceArtifact($root, $record['registration_receipt'] ?? null);
        $frame = $frameText === null ? null : json_decode($frameText, true);
        $request = $requestText === null ? null : json_decode($requestText, true);
        $receipt = $receiptText === null ? null : json_decode($receiptText, true);

        if (! is_array($frame) || ! is_array($request) || ! is_array($receipt)
            || ($frame['attempt_id'] ?? null) !== ($request['attempt_id'] ?? false)
            || ($frame['ref'] ?? null) !== ($request['parameters']['ref'] ?? false)
            || ($receipt['op'] ?? null) !== 'register' || ($receipt['outcome'] ?? null) !== 'recorded'
            || (isset($session['items']) && ! in_array($frame['ref'], $session['items'], true))) {
            return false;
        }
        $identity = [...($request['parameters']['executed_by'] ?? []), 'session' => $frame['session'] ?? null];
    }

    if ($identity !== []) {
        foreach (['provider', 'model', 'effort', 'session'] as $key) {
            if (! is_string($identity[$key] ?? null) || $identity[$key] === '' || $identity[$key] !== ($session[$key] ?? null)) {
                return false;
            }
        }

        return true;
    }
    foreach (explode("\n", trim($raw)) as $line) {
        $record = json_decode($line, true);

        if (! is_array($record)) {
            return false;
        }
        $payload = (array) ($record['payload'] ?? []);

        if (($record['type'] ?? null) === 'session_meta') {
            $identity['session'] = $payload['id'] ?? $payload['session_id'] ?? null;
            $identity['provider'] = ($payload['model_provider'] ?? null) === 'openai' ? 'codex' : ($payload['model_provider'] ?? null);
        } elseif (($record['type'] ?? null) === 'turn_context') {
            $identity['model'] = $payload['model'] ?? null;
            $identity['effort'] = $payload['effort'] ?? null;
        } elseif (($record['type'] ?? null) === 'system' && ($record['subtype'] ?? null) === 'init') {
            $identity = ['provider' => 'claude-code', 'model' => $record['model'] ?? null, 'effort' => $record['effort'] ?? null, 'session' => $record['session_id'] ?? null];
        }
    }
    foreach (['provider', 'model', 'effort', 'session'] as $key) {
        if (! is_string($session[$key] ?? null) || $session[$key] === '' || $session[$key] !== ($identity[$key] ?? null)) {
            return false;
        }
    }

    return true;
}

/** Raw runner observations bind actual output, the selected test and fixture, and concrete assertions. */
function conformanceProofFindings(array $receipt, array $row, string $root): array
{
    $errors = [];
    $subject = ($receipt['invariant'] ?? '?').'/'.($receipt['kind'] ?? '?');
    $raw = conformanceArtifact($root, $receipt['raw'] ?? null);
    $run = $raw === null ? null : json_decode($raw, true);

    if (! is_array($run)) {
        return [['RAW_PROOF_INVALID', $subject, 'missing, stale or malformed raw runner observation.']];
    }
    foreach (['source_sha', 'command', 'exit_code', 'assertions', 'skips', 'environment'] as $key) {
        if (! array_key_exists($key, $receipt) || ($run[$key] ?? null) !== $receipt[$key]) {
            conformanceAdd($errors, 'RAW_PROOF_MISMATCH', $subject, 'raw observation differs: '.$key);
        }
    }
    $output = conformanceArtifact($root, $run['output'] ?? null);
    $proof = $receipt['proof_ref'] ?? null;
    $report = $output === null ? null : json_decode($output, true);

    if (! is_array($report) || ($report['source_sha'] ?? null) !== ($receipt['source_sha'] ?? null)
        || ($report['source_sha'] ?? null) !== ($run['source_sha'] ?? null)
        || ($report['source_dirty'] ?? null) !== false || ! is_array($report['environment'] ?? null)
        || ($report['environment'] ?? null) !== ($run['environment'] ?? null)) {
        conformanceAdd($errors, 'DETECTOR_PROVENANCE', $subject, 'detector source, clean state and environment must match the immutable runner observation.');
    }
    $cases = is_array($report) ? ($report['cases'] ?? []) : [];
    $matches = array_values(array_filter((array) $cases, static fn (mixed $case): bool => is_array($case) && ($case['proof_ref'] ?? null) === $proof));
    $actual = count($matches) === 1 ? $matches[0] : [];
    $parsed = conformanceRef($proof);
    $fixture = $run['fixture'] ?? null;
    $testBytes = $parsed === null ? null : conformanceSourceBytes($root, $parsed[0], $receipt['source_sha'] ?? null);
    $fixtureBytes = is_array($fixture) && conformanceRef($fixture['path'] ?? null) !== null
        ? conformanceSourceBytes($root, $fixture['path'], $receipt['source_sha'] ?? null) : null;

    if (! in_array($proof, (array) ($row['proof'][$receipt['kind'] ?? ''] ?? []), true)
        || ($run['proof_ref'] ?? null) !== $proof || $parsed === null
        || $testBytes === null || ($run['test_sha256'] ?? null) !== hash('sha256', $testBytes)
        || ! is_array($fixture) || conformanceRef($fixture['path'] ?? null) === null
        || $fixtureBytes === null || ($fixture['sha256'] ?? null) !== hash('sha256', $fixtureBytes)
        || ! is_string($run['detector_version'] ?? null) || $run['detector_version'] === '') {
        conformanceAdd($errors, 'PROOF_BINDING_INVALID', $subject, 'test selector, fixture hash or detector version is unbound.');
    }
    $assertions = $run['observations'] ?? [];

    if ($output === null || ! is_array($assertions) || $assertions === []) {
        conformanceAdd($errors, 'RAW_ASSERTION_MISSING', $subject, 'no concrete raw output and assertions.');
    } else {
        foreach ($assertions as $assertion) {
            if (! is_array($assertion) || ! is_string($assertion['contains'] ?? null) || trim($assertion['contains']) === ''
                || ($assertion['passed'] ?? null) !== true || ! str_contains($output, $assertion['contains'])) {
                conformanceAdd($errors, 'RAW_ASSERTION_MISSING', $subject, 'a claimed assertion is absent from raw output.');
            }
        }
    }

    if (($receipt['kind'] ?? null) === 'negative' && (! is_string($run['diagnostic'] ?? null) || trim($run['diagnostic']) === ''
        || $output === null || ($actual['diagnostic'] ?? null) !== $run['diagnostic'] || ($run['invalid_rejected'] ?? null) !== true
        || preg_match('~(?:class .*not found|failed opening required)~i', $output) === 1)) {
        conformanceAdd($errors, 'NEGATIVE_NOT_PROVEN', $subject, 'the invalid control was not rejected for its expected diagnostic.');
    }

    // The manifest is a source input, frozen before the run. Expectations cannot be invented in a receipt.
    $control = $fixtureBytes === null ? null : json_decode($fixtureBytes, true);
    $expectedCase = $control['cases'][$proof ?? ''] ?? null;
    $expectedAssertions = $expectedCase['assertions'] ?? [];
    $actualAssertions = $actual['assertions'] ?? [];

    if (($control['schema'] ?? null) !== 'chatom-proof-controls/v1' || ! is_array($expectedCase)
        || ($report['schema'] ?? null) !== 'chatom-detector-report/v1'
        || ($actual['fixture_sha256'] ?? null) !== ($fixture['sha256'] ?? false)
        || ($actual['detector_version'] ?? null) !== ($run['detector_version'] ?? false)
        || ($expectedCase['detector_version'] ?? null) !== ($run['detector_version'] ?? false)
        || ($actual['kind'] ?? null) !== ($receipt['kind'] ?? false)
        || ($actual['outcome'] ?? null) !== ($expectedCase['outcome'] ?? false)
        || ($actual['diagnostic'] ?? null) !== ($expectedCase['diagnostic'] ?? false)
        || ($run['diagnostic'] ?? null) !== ($expectedCase['diagnostic'] ?? false)
        || ($expectedCase['kind'] ?? null) !== ($receipt['kind'] ?? false)
        || ($expectedAssertions === []) || ! is_array($actualAssertions)
        || array_keys($expectedAssertions) !== array_keys($actualAssertions)
        || ($actual['assertion_count'] ?? count($actualAssertions)) < count($actualAssertions)
        || ($run['assertions'] ?? null) !== ($actual['assertion_count'] ?? count($actualAssertions))) {
        conformanceAdd($errors, 'CASE_NOT_PROVEN', $subject, 'raw detector result must execute the canonical case, fixture, diagnostic and assertion set.');
    } else {
        foreach ($expectedAssertions as $name => $expectedAssertion) {
            if (($actualAssertions[$name]['actual'] ?? null) !== $expectedAssertion || ($actualAssertions[$name]['passed'] ?? null) !== true) {
                conformanceAdd($errors, 'RAW_ASSERTION_MISSING', $subject, 'canonical assertion failed or was invented: '.$name);
            }
        }
    }

    if (($receipt['kind'] ?? null) === 'negative' && (($expectedCase['outcome'] ?? null) !== 'rejected'
        || ($actual['outcome'] ?? null) !== 'rejected' || ($expectedCase['diagnostic'] ?? '') === '')) {
        conformanceAdd($errors, 'NEGATIVE_NOT_PROVEN', $subject, 'canonical invalid twin rejection is absent.');
    }

    $junit = conformanceJUnitCases($root, (array) ($run['reports'] ?? []), [], conformanceRunInventories($run));
    $matched = array_filter($junit ?? [], static fn (array $case): bool => conformanceCaseMatches($case, (string) $proof));

    if ($matched === [] || count($matched) !== count($junit ?? []) || ! conformanceProofDatasetsMatch($actual, array_values($matched), $expectedCase ?? [])
        || array_sum(array_column($matched, 'assertions')) !== ($run['assertions'] ?? null)) {
        conformanceAdd($errors, 'CASE_NOT_PROVEN', $subject, 'the raw test-runner report must contain the passing canonical case and its actual assertion count.');
    }

    return $errors;
}

/** Each data-provider invocation must have its own actual JUnit count; no selected subset is a complete proof. */
function conformanceProofDatasetsMatch(array $actual, array $cases, array $control = []): bool
{
    if (! isset($actual['datasets'])) {
        return ! isset($control['input']['datasets']) && count($cases) === 1;
    }

    if (! is_array($actual['datasets']) || $actual['datasets'] === []) {
        return false;
    }
    $names = array_keys($actual['datasets']);
    $required = $control['input']['datasets'] ?? null;

    if (! is_array($required) || $required === []) {
        return false;
    }
    sort($names);
    sort($required);

    if ($names !== $required) {
        return false;
    }
    $observed = [];
    foreach ($cases as $case) {
        if (preg_match('/ with data set (?:"(.*)"|#([0-9]+))$/s', $case['name'], $match) !== 1) {
            return false;
        }
        $name = $match[1] !== '' ? $match[1] : ($match[2] ?? '');

        if (isset($observed[$name])) {
            return false;
        }
        $observed[$name] = $case['assertions'];
    }
    $expected = $actual['datasets'];
    ksort($observed);
    ksort($expected);

    return $observed === $expected;
}

/** Keep native per-package discovery artifacts separate: their autoloaders can use identical test class names. */
function conformanceRunInventories(array $run): array
{
    return isset($run['test_inventories']) ? (array) $run['test_inventories'] : (isset($run['test_inventory']) ? [$run['test_inventory']] : []);
}

function conformanceJUnitDirectory(string $root, array $artifact): ?string
{
    $directory = $artifact['working_directory'] ?? '';

    return is_string($directory) && ($directory === '' || (preg_match('~^packages/[a-z][a-z-]*$~D', $directory) === 1 && is_file($root.'/'.$directory.'/phpunit.xml')))
        ? $directory : null;
}

/** Parse actual PHPUnit/Pest JUnit case outcomes; wrapper totals never stand in for executed cases. */
function conformanceJUnitCases(string $root, array $reports, array $inapplicable = [], array $inventories = []): ?array
{
    $cases = [];
    $native = [];
    foreach ($inventories as $artifact) {
        $scope = conformanceJUnitDirectory($root, $artifact);

        if ($scope === null) {
            return null;
        }
        $bytes = conformanceArtifact($root, $artifact);
        $xml = new DOMDocument;

        if ($bytes === null || str_contains($bytes, '<!DOCTYPE') || ! @$xml->loadXML($bytes, LIBXML_NONET)) {
            return null;
        }
        foreach ($xml->getElementsByTagName('testClass') as $class) {
            // Older synthetic/native inventories may list IDs only. Those cannot resolve a TestDox label.
            if ($class->getAttribute('file') === '') {
                continue;
            }

            if ($scope !== '' && ! str_starts_with($class->getAttribute('file'), $root.'/'.$scope.'/')
                && ! str_starts_with($class->getAttribute('file'), '/app/'.$scope.'/')) {
                return null;
            }
            foreach ($class->getElementsByTagName('testMethod') as $method) {
                if ($method->getAttribute('name') === '') {
                    continue;
                }
                $native[$scope.'|'.$class->getAttribute('name')][] = ['id' => $method->getAttribute('id'), 'method' => $method->getAttribute('name'), 'file' => $class->getAttribute('file')];
            }
        }
    }
    foreach ($reports as $artifact) {
        $scope = conformanceJUnitDirectory($root, $artifact);

        if ($scope === null) {
            return null;
        }
        $bytes = conformanceArtifact($root, $artifact);
        $xml = new DOMDocument;

        if ($bytes === null || str_contains($bytes, '<!DOCTYPE') || ! @$xml->loadXML($bytes, LIBXML_NONET)) {
            return null;
        }
        foreach ($xml->getElementsByTagName('testcase') as $case) {
            $file = str_replace('\\', '/', $case->getAttribute('file'));
            $name = $case->getAttribute('name');
            $class = str_replace('\\\\', '\\', $case->getAttribute('class') ?: $case->getAttribute('classname'));

            if (! isset($native[$scope.'|'.$class]) && isset($native[$scope.'|'.str_replace('.', '\\', $class)])) {
                $class = str_replace('.', '\\', $class);
            }
            $runnerId = $class.'::'.$name;

            if (isset($native[$scope.'|'.$class])) {
                if (! class_exists(NamePrettifier::class)) {
                    $autoload = $root.'/vendor/autoload.php';

                    if (! is_file($autoload)) {
                        return null;
                    }
                    require_once $autoload;
                }
                // Pest TestDox replaces PHPUnit's source path and method with human labels.
                // Resolve those labels only against a hashed native discovery artifact, never a guessed file.
                $matches = [];
                foreach ($native[$scope.'|'.$class] as $method) {
                    $dataset = str_contains($method['id'], '#') ? explode('#', $method['id'], 2)[1] : null;
                    $suffixes = $dataset === null ? [''] : [' with data set "'.$dataset.'"', ...(ctype_digit($dataset) ? [' with data set #'.$dataset] : [])];
                    foreach ($suffixes as $suffix) {
                        $pretty = (new NamePrettifier(Facade::emitter()))->prettifyTestMethodName($method['method']);

                        if ($name === $pretty.$suffix || $name === $method['method'].$suffix) {
                            $matches[$method['id']] = [...$method, 'name' => $method['method'].$suffix];
                        }
                    }
                }

                if (count($matches) !== 1) {
                    return null;
                }
                $method = array_values($matches)[0];
                $file = $method['file'];
                $name = $method['name'];
                $runnerId = $method['id'];
            } elseif (str_contains($file, '::')) {
                // Pest's JUnit postprocessor replaces native method names and appends the description to file.
                $file = explode('::', $file, 2)[0];
                $description = $name;
                $dataset = '';

                if (preg_match('/^(.*) with data set "(.*)"$/s', $name, $match) === 1) {
                    $description = $match[1];
                    $dataset = '#'.$match[2];
                }
                $method = '__pest_evaluable_'.str_replace(' ', '_', str_replace('_', '__', $description));
                $method = (string) preg_replace('/[^a-zA-Z0-9_\x80-\xff]/', '_', $method);
                $runnerId = 'P\\'.$class.'::'.$method.$dataset;
            }
            $absolute = str_starts_with($file, '/');
            foreach ([$root.'/', '/app/'] as $prefix) {
                if (str_starts_with($file, $prefix)) {
                    $file = substr($file, strlen($prefix));
                }
            }

            if (conformanceRef($file) === null || ! ctype_digit($case->getAttribute('assertions'))
                || $case->getElementsByTagName('failure')->length > 0
                || $case->getElementsByTagName('error')->length > 0) {
                return null;
            }

            if ($scope !== '') {
                $file = $absolute ? $file : $scope.'/'.$file;
                $runnerId = $scope.'::'.$runnerId;
            }
            $observed = ['file' => $file, 'class' => $class, 'name' => $name, 'runner_id' => $runnerId, 'assertions' => (int) $case->getAttribute('assertions')];
            $skipped = $case->getElementsByTagName('skipped');

            if ($skipped->length > 0) {
                $reason = trim($skipped->item(0)->textContent);
                $rules = array_values(array_filter($inapplicable, static function (array $rule) use ($observed, $reason): bool {
                    // PHPUnit JUnit normally emits an empty <skipped/>. Do not invent an observed reason;
                    // exact declared applicability and a real passing counterpart remain mandatory.
                    if (! conformanceCaseMatches($observed, $rule['proof']) || ($reason !== '' && ! in_array($reason, $rule['skip_messages'], true))) {
                        return false;
                    }

                    return ! isset($rule['datasets']) || array_filter($rule['datasets'], static fn (string $dataset): bool => str_ends_with($observed['name'], ' with data set "'.$dataset.'"')) !== [];
                }));

                if ($skipped->length !== 1 || count($rules) !== 1 || $observed['assertions'] !== 0) {
                    return null;
                }
                $observed['skipped'] = $reason;
                $observed['applicability'] = $rules[0];
            }
            $cases[] = $observed;
        }
    }

    return $cases === [] ? null : $cases;
}

function conformanceCaseMatches(array $case, string $ref): bool
{
    $parsed = conformanceRef($ref);

    if ($parsed === null || $case['file'] !== $parsed[0]) {
        return false;
    }
    $name = (string) $case['name'];

    // Pest adds its it prefix and a dataset suffix; it never changes the selected description.
    if (str_starts_with($name, 'it ')) {
        $name = substr($name, 3);
    }

    return $parsed[1] === null || $name === $parsed[1]
        || preg_match('/^'.preg_quote($parsed[1], '/').' with data set (?:"[^\r\n]+"|#[0-9]+)$/D', $name) === 1;
}

/** Mandatory jobs are whole commands, not invariant proof selectors. */
function conformanceRuntimeSkipScope(string $root, string $database): array
{
    $rules = conformanceReadJson($root.'/tests/Fixtures/Architecture/runtime-applicability.json');

    if (($rules['schema'] ?? null) !== 'chatom-runtime-applicability/v1') {
        return [];
    }

    return array_values(array_filter((array) ($rules['cases'] ?? []), static fn (array $rule): bool => ! in_array($database, $rule['engines'] ?? [], true) || ($rule['profile'] ?? null) === 'forum_testing'));
}

/** The receipt author cannot invent or omit a scope exclusion: derive it from the actual JUnit cases. */
function conformanceObservedSkips(array $cases, string $database): array
{
    $skips = [];
    foreach ($cases as $case) {
        if (isset($case['skipped'])) {
            $skips[] = ['proof_ref' => $case['applicability']['proof'], 'file' => $case['file'], 'case' => $case['name'],
                'database' => $database, 'required' => false, 'reason' => $case['skipped']];
        }
    }
    usort($skips, static fn (array $a, array $b): int => [$a['file'], $a['case']] <=> [$b['file'], $b['case']]);

    return $skips;
}

/** An inapplicable case is never a pass: the same dataset must actually pass in an applicable final environment. */
function conformanceRuntimeCoverageFindings(array $runs): array
{
    $findings = [];
    foreach ($runs as $run) {
        foreach ($run['cases'] as $case) {
            if (! isset($case['skipped'])) {
                continue;
            }
            $rule = $case['applicability'];
            $proofs = [$rule['proof'], ...($rule['aliases'] ?? [])];
            // Package-local and explicitly retained composition copies must refer to the same dataset.
            $name = str_starts_with($case['name'], 'it ') ? substr($case['name'], 3) : $case['name'];
            $passed = false;
            foreach ($runs as $candidate) {
                if (! in_array($candidate['database'], $rule['engines'], true)) {
                    continue;
                }
                foreach ($candidate['cases'] as $actual) {
                    $actualName = str_starts_with($actual['name'], 'it ') ? substr($actual['name'], 3) : $actual['name'];

                    if (! isset($actual['skipped']) && $actual['assertions'] > 0 && $actualName === $name
                        && array_filter($proofs, static fn (string $proof): bool => conformanceCaseMatches($actual, $proof)) !== []) {
                        $passed = true;
                    }
                }
            }

            if (! $passed) {
                conformanceAdd($findings, 'APPLICABLE_CASE_NOT_PROVEN', $case['file'].'::'.$case['name'], 'the declared scope exclusion has no passing receipt in an applicable database environment.');
            }
        }
    }

    return array_values(array_unique($findings, SORT_REGULAR));
}

function conformanceQualificationChecks(): array
{
    $definitions = [
        'php-suite' => ['php vendor/bin/pest', 'junit', 'phpunit.xml', ['database' => 'sqlite']],
        'package-suites' => ['bash scripts/test-packages.sh', 'junit', 'packages/*/phpunit.xml', ['database' => 'sqlite']],
        'phpstan' => ['php vendor/bin/phpstan analyse --error-format=json --no-progress', 'phpstan', 'phpstan.neon', ['profile' => 'static']],
        'contracts-docs' => ['composer docs:check', 'jobs', 'contracts-docs', ['profile' => 'contracts-docs']],
        'composer-consumers' => ['bash scripts/test-consumer-install.sh', 'jobs', 'packed-composer', ['profile' => 'packed-composer']],
        'npm-consumers' => ['bash scripts/test-typescript-reference-consumer.sh', 'jobs', 'packed-npm', ['profile' => 'packed-npm']],
        'mysql-semantics' => ['bash scripts/test-db.sh mysql', 'junit', 'tests/Fixtures/Architecture/projections.json', ['database' => 'mysql']],
        'pgsql-semantics' => ['bash scripts/test-db.sh pgsql', 'junit', 'tests/Fixtures/Architecture/projections.json', ['database' => 'pgsql']],
        'support-minimum' => ['bash scripts/test-consumer-install.sh', 'jobs', 'minimum', ['profile' => 'minimum']],
        'support-current' => ['bash scripts/test-consumer-install.sh', 'jobs', 'current', ['profile' => 'current']],
    ];
    $checks = [];
    foreach ($definitions as $id => [$command, $format, $coverage, $environment]) {
        $checks[] = compact('id', 'command', 'format', 'coverage', 'environment');
    }

    return $checks;
}

/** Enumerate the configured suite's source files, not a receipt author's claimed coverage. */
function conformanceSuiteFiles(string $root, string $config): array
{
    $files = [];
    foreach (glob($root.'/'.$config) ?: [] as $path) {
        $xml = new DOMDocument;

        if (! @$xml->load($path, LIBXML_NONET)) {
            continue;
        }
        $xpath = new DOMXPath($xml);
        foreach ($xpath->query('//testsuite/directory | //testsuite/file') as $node) {
            $base = dirname($path).'/'.trim($node->textContent);
            $entries = is_dir($base) ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)) : [new SplFileInfo($base)];
            foreach ($entries as $file) {
                if ($file->isFile() && str_ends_with($file->getFilename(), 'Test.php') && conformanceFileDeclaresTests($file->getPathname())) {
                    $files[] = substr($file->getPathname(), strlen($root) + 1);
                }
            }
        }
    }

    return array_values(array_unique($files));
}

/** Helper classes can retain a Test.php filename without declaring an executable test. */
function conformanceFileDeclaresTests(string $path): bool
{
    $tokens = array_values(array_filter(token_get_all((string) file_get_contents($path)), static fn (array|string $token): bool => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT], true)));
    foreach ($tokens as $index => $token) {
        if (! is_array($token)) {
            continue;
        }
        $previous = $tokens[$index - 1] ?? null;
        $next = $tokens[$index + 1] ?? null;

        if ($token[0] === T_STRING && in_array($token[1], ['it', 'test'], true) && $next === '('
            && (! is_array($previous) || ! in_array($previous[0], [T_FUNCTION, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true))) {
            return true;
        }

        if ($token[0] === T_FUNCTION && is_array($next) && $next[0] === T_STRING && str_starts_with($next[1], 'test')) {
            return true;
        }

        if ($token[0] === T_ATTRIBUTE && is_array($next) && ($next[1] === 'Test' || str_ends_with($next[1], '\\Test'))) {
            return true;
        }

        if ($token[0] === T_DOC_COMMENT && preg_match('~@test(?:\s|\*/)~', $token[1]) === 1) {
            return true;
        }
    }

    return false;
}

/** Normalize execution-only options; suite, filter, group and configuration selectors remain significant. */
function conformanceNormalizeCheckCommand(string $command): string
{
    $command = (string) preg_replace('~^(?:/[^ ]+/)?php(?:8\.[45])? ~', 'php ', $command);
    $command = (string) preg_replace('~^php -d memory_limit=(?:-1|[1-9][0-9]*[KMG]?) ~', 'php ', $command);
    $command = (string) preg_replace('~ --(?:colors=never|log-junit(?:=| +)[A-Za-z0-9_./-]+|parallel|processes(?:=| +)[1-9][0-9]*|memory-limit=[1-9][0-9]*[KMG]?)(?= |$)~', '', $command);
    $command = (string) preg_replace('~ --passthru-php="\'-d\' \'memory_limit=[1-9][0-9]*[KMG]?\'"(?= |$)~', '', $command);

    return $command;
}

function conformanceRequiredCheckFindings(array $required, array $check, string $root, ?string $sha): array
{
    $id = $required['id'];
    $raw = conformanceArtifact($root, $check['raw'] ?? null);
    $run = $raw === null ? null : json_decode($raw, true);
    $command = conformanceNormalizeCheckCommand((string) ($check['command'] ?? ''));
    $commandMatches = $command === $required['command'] || (in_array($id, ['mysql-semantics', 'pgsql-semantics'], true)
        && str_starts_with($command, $required['command'].' ')
        && preg_match('~^[A-Za-z0-9_./ =:-]+$~D', substr($command, strlen($required['command']) + 1)) === 1);
    $valid = is_array($run) && $commandMatches && ($check['source_sha'] ?? null) === $sha
        && ($check['exit_code'] ?? null) === 0 && ($check['outcome'] ?? null) === 'pass' && is_array($check['skips'] ?? null)
        && ($required['format'] === 'junit' || $check['skips'] === [])
        && array_diff_assoc($required['environment'], (array) ($check['environment'] ?? [])) === [];
    foreach (['source_sha', 'command', 'exit_code', 'skips', 'environment'] as $key) {
        $valid = $valid && array_key_exists($key, $check) && ($run[$key] ?? null) === $check[$key];
    }
    $output = conformanceArtifact($root, $run['output'] ?? null);
    $valid = $valid && $output !== null;

    if ($required['format'] === 'junit') {
        $database = $required['environment']['database'];
        $cases = conformanceJUnitCases($root, (array) ($run['reports'] ?? []), conformanceRuntimeSkipScope($root, $database), conformanceRunInventories($run));
        $valid = $valid && $cases !== null && array_sum(array_column($cases ?? [], 'assertions')) === ($run['assertions'] ?? null)
            && conformanceObservedSkips($cases ?? [], $database) === ($check['skips'] ?? null);

        if (in_array($id, ['php-suite', 'package-suites'], true)) {
            $listed = [];
            foreach (conformanceRunInventories($run) as $artifact) {
                $inventory = conformanceArtifact($root, $artifact);
                $scope = conformanceJUnitDirectory($root, $artifact);
                $discovery = new DOMDocument;

                if ($scope === null || $inventory === null || str_contains($inventory, '<!DOCTYPE') || ! @$discovery->loadXML($inventory, LIBXML_NONET)) {
                    $valid = false;

                    continue;
                }
                foreach ($discovery->getElementsByTagName('testMethod') as $method) {
                    $listed[] = ($scope === '' ? '' : $scope.'::').$method->getAttribute('id');
                }
            }
            $executed = array_column($cases ?? [], 'runner_id');
            sort($listed);
            sort($executed);
            $valid = $valid && $listed !== [] && $listed === $executed && count($listed) === count(array_unique($listed));
        }

        if (in_array($id, ['mysql-semantics', 'pgsql-semantics'], true)) {
            $catalogue = conformanceReadJson($root.'/'.$required['coverage']) ?? [];
            $scenarios = [...(array) ($catalogue['database_matrix'] ?? []), ...(array) ($catalogue['additional_server_scenarios'] ?? [])];
            $needed = array_filter($scenarios, static fn (array $scenario): bool => ($scenario['engines'][$required['environment']['database']]['requirement'] ?? null) === 'required');
            $valid = $valid && $needed !== [];
            foreach ($needed as $scenario) {
                $valid = $valid && array_filter($cases ?? [], static fn (array $case): bool => conformanceCaseMatches($case, $scenario['proof'])) !== [];
            }
        } else {
            $files = conformanceSuiteFiles($root, $required['coverage']);
            $valid = $valid && $files !== [] && array_diff($files, array_column($cases ?? [], 'file')) === [];
        }
    } elseif ($required['format'] === 'phpstan') {
        $report = $output === null ? null : json_decode($output, true);
        $valid = $valid && ($report['totals']['errors'] ?? null) === 0 && ($report['totals']['file_errors'] ?? null) === 0
            && ($report['files'] ?? null) === [] && ($report['errors'] ?? null) === [];
    } else {
        // These jobs have their own native per-profile receipts. Preserve each output, not a focused Pest proxy.
        $report = $output === null ? null : json_decode($output, true);
        $valid = $valid && ($report['schema'] ?? null) === 'chatom-check-jobs/v1'
            && ($report['coverage'] ?? null) === $required['coverage'] && ($report['source_sha'] ?? null) === $sha
            && ($report['complete'] ?? null) === true && ($report['jobs'] ?? []) !== [];
        foreach ((array) ($report['jobs'] ?? []) as $job) {
            $valid = $valid && ($job['exit_code'] ?? null) === 0 && ($job['skips'] ?? null) === []
                && conformanceArtifact($root, $job['output'] ?? null) !== null;
        }
    }

    return $valid ? [] : [['REQUIRED_CHECK', $id, 'required command, full suite/scenario coverage, raw report or environment is missing, skipped, stale or failed.']];
}

/**
 * Collect explicit invariant bindings from immutable runner observations; never run commands or rewrite observed SHAs.
 * A shared observation can bind several IDs that name the same canonical case. Invalid inputs produce no receipt.
 *
 * @return array{array, array} receipts and diagnostics
 */
function conformanceCollectProofs(array $registry, string $root, array $inputs): array
{
    $receipts = [];
    $errors = [];
    $rows = array_column((array) ($registry['invariants'] ?? []), null, 'id');
    foreach ($inputs as $input) {
        $bytes = conformanceArtifact($root, $input['raw'] ?? null);
        $run = $bytes === null ? null : json_decode($bytes, true);

        if (! is_array($run) || ($input['bindings'] ?? []) === []) {
            conformanceAdd($errors, 'RAW_PROOF_INVALID', 'collector', 'an immutable raw run and explicit bindings are required.');

            continue;
        }

        if (($run['source_sha'] ?? null) !== conformanceHead($root) || conformanceSourceDirty($root)
            || (isset($run['source_files']) && $run['source_files'] !== conformanceSourceFiles($root))) {
            conformanceAdd($errors, 'SOURCE_DRIFT', 'collector', 'observations must belong to the clean current source, without reattribution.');

            continue;
        }
        foreach ($input['bindings'] as $binding) {
            $receipt = array_intersect_key($run, array_flip(['source_sha', 'command', 'exit_code', 'assertions', 'skips', 'environment', 'proof_ref']));
            $receipt += ['raw' => $input['raw'], 'invariant' => $binding['invariant'] ?? '', 'kind' => $binding['kind'] ?? '',
                'outcome' => ($run['exit_code'] ?? null) === 0 ? 'pass' : 'fail'];
            $invalid = conformanceProofFindings($receipt, $rows[$receipt['invariant']] ?? [], $root);

            if ($receipt['outcome'] !== 'pass' || ($receipt['assertions'] ?? 0) < 1 || ($receipt['skips'] ?? null) !== []) {
                conformanceAdd($invalid, 'RECEIPT_FAILED', $receipt['invariant'], 'failed, skipped or assertion-free collection input.');
            }

            if ($invalid === []) {
                $receipts[] = $receipt;
            }
            $errors = [...$errors, ...$invalid];
        }
    }

    return [$receipts, $errors];
}

/** @return array<string, mixed>|null null when the file is missing or is not a JSON object */
function conformanceReadJson(string $path): ?array
{
    if (! is_file($path)) {
        return null;
    }

    $decoded = json_decode((string) file_get_contents($path), true);

    return is_array($decoded) ? $decoded : null;
}

/** @return array{string, string|null}|null path and optional needle, null when the reference is not a repository-relative path */
function conformanceRef(mixed $ref): ?array
{
    if (! is_string($ref) || $ref === '') {
        return null;
    }

    [$path, $needle] = array_pad(explode('::', $ref, 2), 2, null);

    if ($path === '' || str_starts_with($path, '/') || preg_match('~(^|/)\.\.(/|$)~', $path) === 1 || preg_match('~^[A-Za-z0-9_@.*{},/-]+$~', $path) !== 1) {
        return null;
    }

    return [$path, $needle === '' ? null : $needle];
}

/** @param list<array{string, string, string}> $findings */
function conformanceAdd(array &$findings, string $code, string $subject, string $message): void
{
    $findings[] = [$code, $subject, $message];
}

/**
 * The entries of one migration inventory: the exact starting-code debt a gate accepts as migration_pending and refuses
 * at qualification.
 *
 * @return array{int, bool} entry count and whether the inventory file exists
 */
function conformanceInventory(string $root, string $path): array
{
    $inventory = conformanceReadJson($root.'/'.$path);

    if ($inventory === null) {
        return [0, false];
    }

    return [count((array) ($inventory['seams'] ?? [])), true];
}

/**
 * Structural consistency of the registry: the fixed identifier set, complete rows with a known owner, existing
 * sources, proof references and ADR answers, honest status, bounded non-goals and a matching digest.
 *
 * @param  array<string, mixed>  $registry
 * @return array{list<array{string, string, string}>, int} findings and the migration_pending count
 */
function conformanceCheckRegistry(array $registry, string $root): array
{
    $findings = [];

    if (($registry['schema'] ?? null) !== 'chatom-invariants/v1') {
        conformanceAdd($findings, 'REGISTRY_INVALID', 'registry', 'schema must be chatom-invariants/v1.');
    }

    if (array_diff(CONFORMANCE_QUALIFICATION_CHECKS, array_column((array) ($registry['qualification_checks'] ?? []), 'id')) !== []
        || ($registry['phase_gates'] ?? null) !== CONFORMANCE_PHASE_GATES
        || ($registry['qualification_checks'] ?? null) !== conformanceQualificationChecks()) {
        conformanceAdd($findings, 'REGISTRY_INVALID', 'gates', 'the required qualification environments and five historical phase gates cannot be removed.');
    }

    $owners = is_array($registry['owners'] ?? null) ? $registry['owners'] : [];

    foreach ($owners as $key => $owner) {
        $source = is_array($owner) ? ($owner['source'] ?? null) : null;

        if (! is_string($source) || ! file_exists($root.'/'.$source)) {
            conformanceAdd($findings, 'OWNER_UNKNOWN', (string) $key, 'owner source does not exist.');
        }
    }

    $pending = 0;
    $contracts = is_array($registry['migration_contracts'] ?? null) ? $registry['migration_contracts'] : [];

    foreach ($contracts as $contract) {
        foreach ((array) ($contract['inventories'] ?? []) as $inventory) {
            if (! is_array($inventory) || ! is_string($inventory['path'] ?? null)) {
                conformanceAdd($findings, 'REGISTRY_INVALID', (string) ($contract['id'] ?? 'migration'), 'inventory without a path.');

                continue;
            }

            [$count, $exists] = conformanceInventory($root, $inventory['path']);

            if (! $exists && ($inventory['required'] ?? false) === true) {
                conformanceAdd($findings, 'INVENTORY_MISSING', $inventory['path'], 'a required migration inventory is missing.');
            }

            $pending += $count;
        }
    }

    $adr = is_string($registry['adr'] ?? null) ? (string) @file_get_contents($root.'/'.$registry['adr']) : '';

    if ($adr === '') {
        conformanceAdd($findings, 'ADR_ANCHOR_MISSING', 'adr', 'the ADR that holds the answers is missing or empty.');
    }

    if (($registry['final_review']['state'] ?? null) !== 'pending') {
        conformanceAdd($findings, 'FALSE_COMPLETE', 'final_review', 'the registry cannot hold the final review; its state is pending and the envelope is a separate file.');
    }

    $rows = [];

    foreach ((array) ($registry['invariants'] ?? []) as $row) {
        if (! is_array($row) || ! is_string($row['id'] ?? null)) {
            conformanceAdd($findings, 'ROW_INVALID', '?', 'a row without an id.');

            continue;
        }

        if (isset($rows[$row['id']])) {
            conformanceAdd($findings, 'ID_DUPLICATE', $row['id'], 'the identifier appears twice.');
        }

        $rows[$row['id']] = $row;
    }

    $fixed = conformanceFixedIds();

    foreach (array_diff($fixed, array_keys($rows)) as $id) {
        conformanceAdd($findings, 'ID_MISSING', $id, 'a required invariant is not in the registry.');
    }

    foreach (array_diff(array_keys($rows), $fixed) as $id) {
        conformanceAdd($findings, 'ID_UNEXPECTED', (string) $id, 'the identifier is not in the fixed set.');
    }

    foreach ($rows as $id => $row) {
        foreach (conformanceCheckRow($row, $owners, $adr, $root, $pending) as $finding) {
            $findings[] = $finding;
        }
    }

    if (($registry['digest'] ?? null) !== conformanceRegistryDigest($registry)) {
        conformanceAdd($findings, 'DIGEST_MISMATCH', 'registry', 'the rows changed without a reviewed digest update (--update-digest).');
    }

    return [$findings, $pending];
}

/**
 * @param  array<string, mixed>  $row
 * @param  array<string, mixed>  $owners
 * @return list<array{string, string, string}>
 */
function conformanceCheckRow(array $row, array $owners, string $adr, string $root, int $pending): array
{
    $findings = [];
    $id = (string) $row['id'];

    foreach (['kind', 'title', 'audit_lines', 'contract', 'owner', 'disposition', 'status', 'security', 'sources', 'proof', 'implementation_owners', 'proof_owner', 'phase_gate'] as $key) {
        if (! array_key_exists($key, $row) || $row[$key] === '' || $row[$key] === [] || $row[$key] === null) {
            conformanceAdd($findings, 'ROW_INVALID', $id, "missing field {$key}.");
        }
    }

    if (($row['kind'] ?? null) !== $id[0]) {
        conformanceAdd($findings, 'ROW_INVALID', $id, 'kind does not match the identifier.');
    }

    if (! in_array($row['disposition'] ?? null, CONFORMANCE_DISPOSITIONS, true)) {
        conformanceAdd($findings, 'DISPOSITION_OPEN', $id, 'disposition is open, unmapped or unknown.');
    }

    if (! in_array($row['status'] ?? null, CONFORMANCE_STATUSES, true)) {
        conformanceAdd($findings, 'ROW_INVALID', $id, 'status must be planned or verified.');
    }

    if (! isset($owners[$row['owner'] ?? ''])) {
        conformanceAdd($findings, 'OWNER_UNKNOWN', $id, 'the row has no implementation owner in the catalogue.');
    }

    foreach ((array) ($row['sources'] ?? []) as $source) {
        if (! is_string($source) || ! file_exists($root.'/'.$source)) {
            conformanceAdd($findings, 'SOURCE_MISSING', $id, 'current source '.json_encode($source).' does not exist.');
        }
    }

    $verified = ($row['status'] ?? null) === 'verified';

    if (! is_array($row['implementation_owners'] ?? null) || ($row['implementation_owners'] ?? []) === []
        || ! in_array($row['proof_owner'] ?? null, (array) ($row['implementation_owners'] ?? []), true)) {
        conformanceAdd($findings, 'OWNER_UNKNOWN', $id, 'implementation owners and exact proof owner are required.');
    }

    if (in_array('P6.4', (array) ($row['implementation_owners'] ?? []), true)
        || ($row['proof_owner'] ?? null) === 'P6.4'
        || in_array('P6.4', (array) ($row['remaining_owners'] ?? []), true)) {
        conformanceAdd($findings, 'PHASE_GATE_AS_OWNER', $id, 'P6.4 is a separate final assurance gate, never an implementation or qualification prerequisite.');
    }

    if ($verified && ($row['remaining_owners'] ?? []) !== []) {
        conformanceAdd($findings, 'FALSE_COMPLETE', $id, 'verified while an implementation/proof owner is still pending.');
    }

    foreach (['positive', 'negative'] as $side) {
        $refs = (array) ($row['proof'][$side] ?? []);

        if ($refs === []) {
            conformanceAdd($findings, 'PROOF_MISSING', $id, "no {$side} proof is named.");
        }

        foreach ($refs as $ref) {
            $parsed = conformanceRef($ref);

            if ($parsed === null) {
                conformanceAdd($findings, 'PROOF_REF_INVALID', $id, "{$side} proof ".json_encode($ref).' is not a repository-relative path.');

                continue;
            }

            // A planned row names where the proof will stand; a verified row's proof exists now and holds its needle.
            if (! $verified) {
                continue;
            }

            $content = is_file($root.'/'.$parsed[0]) ? (string) file_get_contents($root.'/'.$parsed[0]) : null;

            if ($content === null || ($parsed[1] !== null && ! str_contains($content, $parsed[1]))) {
                conformanceAdd($findings, 'FALSE_COMPLETE', $id, "verified, but the {$side} proof ".$ref.' does not exist.');
            }
        }
    }

    if ($verified && ($row['migration_gated'] ?? false) === true && $pending > 0) {
        conformanceAdd($findings, 'FALSE_COMPLETE', $id, 'verified while migration debt is recorded; the row stays planned until the inventories are empty.');
    }

    if ($id[0] === 'Q') {
        $anchor = $row['answer_anchor'] ?? null;

        if (! is_string($anchor) || $anchor === '' || ! str_contains($adr, $anchor)) {
            conformanceAdd($findings, 'ADR_ANCHOR_MISSING', $id, 'the answer is not recorded in the ADR under its anchor.');
        }
    }

    foreach ((array) ($row['non_goals'] ?? []) as $nonGoal) {
        if (! is_array($nonGoal) || trim((string) ($nonGoal['what'] ?? '')) === '' || trim((string) ($nonGoal['rationale'] ?? '')) === '') {
            conformanceAdd($findings, 'NON_GOAL_RATIONALE_MISSING', $id, 'a bounded non-goal has no rationale.');
        }
    }

    return $findings;
}

/**
 * What qualification adds to the structural check: every row verified, no migration debt, and a receipts bundle that
 * proves each row by a positive and a negative run of the same source.
 *
 * @param  array<string, mixed>  $registry
 * @return array{list<array{string, string, string}>, array<string, mixed>|null} findings and the receipts bundle when readable
 */
function conformanceQualify(array $registry, int $pending, string $root, string $receiptsPath, ?string $sourceSha): array
{
    $findings = [];

    foreach ((array) ($registry['invariants'] ?? []) as $row) {
        if (is_array($row) && ($row['status'] ?? null) !== 'verified') {
            conformanceAdd($findings, 'NOT_VERIFIED', (string) ($row['id'] ?? '?'), 'the row is '.json_encode($row['status'] ?? null).', not verified.');
        }
    }

    if ($pending > 0) {
        conformanceAdd($findings, 'MIGRATION_PENDING', 'inventories', "{$pending} recorded migration entries; qualification refuses a nonempty inventory.");
    }

    $bundle = conformanceReadJson($receiptsPath);

    if ($bundle === null || ($bundle['schema'] ?? null) !== 'chatom-conformance-receipts/v1') {
        conformanceAdd($findings, 'RECEIPTS_MISSING', 'receipts', 'the receipts bundle is missing or malformed: '.$receiptsPath);

        return [$findings, null];
    }

    $head = conformanceHead($root);
    $expected = $head;

    if (array_diff(array_keys($bundle), ['schema', 'source_sha', 'registry_digest', 'executor', 'environment', 'receipts', 'exceptions', 'digest', 'source_files', 'implementation_sessions', 'checks', 'phase_reviews']) !== []) {
        conformanceAdd($findings, 'INPUT_SELF_DEPENDENCY', 'receipts', 'only frozen input receipts belong in the bundle; qualification/closure/review outputs are excluded.');
    }

    if ($head === null || ($sourceSha !== null && $sourceSha !== $head) || conformanceSourceDirty($root)) {
        conformanceAdd($findings, 'SOURCE_DRIFT', 'source', '--source-sha must match a clean actual checkout HEAD.');
    }

    if ($sourceSha !== null && $sourceSha !== $head) {
        conformanceAdd($findings, 'WRONG_SOURCE', 'source', 'the requested source SHA does not identify the actual checkout HEAD.');
    }

    if (($bundle['source_files'] ?? null) !== conformanceSourceFiles($root)) {
        conformanceAdd($findings, 'SOURCE_DRIFT', 'source', 'source inventory/content changed since the evidence freeze.');
    }

    $sessions = $bundle['implementation_sessions'] ?? [];
    $writers = [];
    $implemented = [];

    if (! is_array($sessions) || $sessions === []) {
        conformanceAdd($findings, 'WRITER_PROVENANCE', 'writers', 'native provenance for every historical and correction writer is required.');
    } else {
        foreach ($sessions as $session) {
            if (! is_array($session) || ! conformanceNativeSession($root, $session) || isset($writers[$session['session'] ?? ''])
                || ! is_array($session['items'] ?? null) || ($session['items'] ?? []) === []) {
                conformanceAdd($findings, 'WRITER_PROVENANCE', 'writers', 'invalid or duplicate native writer session.');
            }
            $writers[$session['session'] ?? ''] = true;
            $implemented = [...$implemented, ...(array) ($session['items'] ?? [])];
        }
    }
    foreach ((array) ($registry['invariants'] ?? []) as $row) {
        if (array_diff((array) ($row['implementation_owners'] ?? []), $implemented) !== []) {
            conformanceAdd($findings, 'WRITER_PROVENANCE', (string) ($row['id'] ?? '?'), 'the writer manifest omits an implementation owner, including historical P1 writers.');
        }
    }

    if (! isset($writers[$bundle['executor']['session'] ?? ''])) {
        conformanceAdd($findings, 'WRITER_PROVENANCE', 'executor', 'qualification executor is absent from implementation_sessions.');
    }

    if (! is_string($bundle['source_sha'] ?? null) || preg_match('~^[0-9a-f]{40}$~', $bundle['source_sha']) !== 1 || $bundle['source_sha'] !== $expected) {
        conformanceAdd($findings, 'WRONG_SOURCE', 'receipts', 'the bundle was produced for '.json_encode($bundle['source_sha'] ?? null).', not for '.json_encode($expected).'.');
    }

    if (($bundle['digest'] ?? null) !== conformanceBundleDigest($bundle)) {
        conformanceAdd($findings, 'BUNDLE_DIGEST', 'receipts', 'the bundle digest does not match its content.');
    }

    if (($bundle['registry_digest'] ?? null) !== conformanceRegistryDigest($registry)) {
        conformanceAdd($findings, 'REGISTRY_DIGEST_STALE', 'receipts', 'the receipts were produced against another registry.');
    }

    foreach (['php' => $bundle['environment']['php'] ?? null, 'session' => $bundle['executor']['session'] ?? null, 'model' => $bundle['executor']['model'] ?? null, 'provider' => $bundle['executor']['provider'] ?? null] as $name => $value) {
        if (! is_string($value) || $value === '') {
            conformanceAdd($findings, 'RECEIPT_INVALID', 'receipts', "the bundle does not state its {$name}.");
        }
    }

    $seen = [];
    $fixed = conformanceFixedIds();
    $rows = array_column((array) ($registry['invariants'] ?? []), null, 'id');

    foreach ((array) ($bundle['receipts'] ?? []) as $receipt) {
        $id = is_array($receipt) ? (string) ($receipt['invariant'] ?? '') : '';
        $kind = is_array($receipt) ? ($receipt['kind'] ?? null) : null;

        if (! in_array($id, $fixed, true) || ! in_array($kind, ['positive', 'negative'], true)) {
            conformanceAdd($findings, 'RECEIPT_UNKNOWN', $id, 'a receipt for an unknown invariant or kind.');

            continue;
        }

        $subject = "{$id}/{$kind}";

        if (($receipt['source_sha'] ?? null) !== ($bundle['source_sha'] ?? false)) {
            conformanceAdd($findings, 'WRONG_SOURCE', $subject, 'the receipt ran another source than the bundle.');
        }

        if (($receipt['outcome'] ?? null) !== 'pass' || ($receipt['exit_code'] ?? null) !== 0) {
            conformanceAdd($findings, 'RECEIPT_FAILED', $subject, 'the command did not pass with exit 0.');
        }

        if (! is_string($receipt['command'] ?? null) || trim($receipt['command']) === '') {
            conformanceAdd($findings, 'RECEIPT_INVALID', $subject, 'the receipt names no command.');
        }

        if (! is_int($receipt['assertions'] ?? null) || $receipt['assertions'] < 1) {
            conformanceAdd($findings, 'ASSERTIONS_EMPTY', $subject, 'a run without assertions proves nothing.');
        }

        foreach ((array) ($receipt['skips'] ?? []) as $skip) {
            if (! is_array($skip) || ($skip['required'] ?? true) !== false) {
                conformanceAdd($findings, 'REQUIRED_SKIP', $subject, 'a required test was skipped.');
            }
        }

        $findings = [...$findings, ...conformanceProofFindings($receipt, $rows[$id] ?? [], $root)];
        $binding = $subject.'/'.($receipt['proof_ref'] ?? '');

        if (isset($seen[$binding])) {
            conformanceAdd($findings, 'RECEIPT_DUPLICATE', $subject, 'duplicate proof binding.');
        }
        $seen[$binding] = true;
    }

    foreach ($fixed as $id) {
        foreach (['positive', 'negative'] as $kind) {
            foreach ((array) ($rows[$id]['proof'][$kind] ?? []) as $ref) {
                if (! isset($seen["{$id}/{$kind}/{$ref}"])) {
                    conformanceAdd($findings, 'RECEIPT_MISSING', "{$id}/{$kind}", 'no passing receipt for '.$ref);
                }
            }
        }
    }

    $runtimeRuns = [];
    foreach (conformanceQualificationChecks() as $required) {
        $check = $bundle['checks'][$required['id']] ?? [];
        $findings = [...$findings, ...conformanceRequiredCheckFindings($required, $check, $root, $expected)];

        if ($required['format'] === 'junit') {
            $raw = conformanceArtifact($root, $check['raw'] ?? null);
            $run = $raw === null ? null : json_decode($raw, true);
            $database = $required['environment']['database'];
            $cases = conformanceJUnitCases($root, (array) ($run['reports'] ?? []), conformanceRuntimeSkipScope($root, $database), conformanceRunInventories($run));

            if ($cases !== null && ($run['source_sha'] ?? null) === $expected && ($run['exit_code'] ?? null) === 0) {
                $runtimeRuns[] = ['database' => $database, 'cases' => $cases];
            }
        }
    }
    $findings = [...$findings, ...conformanceRuntimeCoverageFindings($runtimeRuns)];

    foreach ((array) ($registry['phase_gates'] ?? []) as $gate) {
        $phase = $bundle['phase_reviews'][$gate] ?? [];
        $raw = conformanceArtifact($root, $phase['raw'] ?? null);
        $record = $raw === null ? null : json_decode($raw, true);

        if (($phase['format'] ?? null) === 'native-historical-phase/v1') {
            $findings = [...$findings, ...conformanceHistoricalPhaseFindings($phase, $record ?? [], $root, $gate, (string) $expected)];

            continue;
        }

        if (! is_array($record) || ($record['source_sha'] ?? null) !== ($phase['source_sha'] ?? false)
            || preg_match('/^[a-f0-9]{40}$/', (string) ($phase['source_sha'] ?? '')) !== 1
            || ($record['review_kind'] ?? null) !== 'code' || ($record['round'] ?? null) !== 1
            || ! in_array($phase['acceptance'] ?? null, ['approved', 'corrected_after'], true)
            || (($phase['acceptance'] ?? null) === 'approved' && ($record['verdict'] ?? null) !== 'approved')) {
            conformanceAdd($findings, 'PHASE_REVIEW_REQUIRED', $gate, 'preserve the real historical phase envelope and source binding.');
        }

        if (is_array($record)) {
            $findings = [...$findings, ...conformancePhaseFindings($phase, $record, $root, $gate, $bundle)];
        }
    }

    foreach ((array) ($bundle['exceptions'] ?? []) as $exception) {
        if (! is_array($exception) || ($exception['proven'] ?? false) !== true) {
            conformanceAdd($findings, 'UNPROVEN_EXCEPTION', (string) ($exception['invariant'] ?? '?'), 'an exception without proof.');
        }
    }

    return [$findings, $bundle];
}

/**
 * The independent final code review: bound to the qualified source and bundle, by another session and model than the
 * executor, over every row with the registry's dispositions, with no open confirmed Major or Blocker.
 *
 * @param  array<string, mixed>  $registry
 * @param  array<string, mixed>|null  $bundle
 * @return list<array{string, string, string}>
 */
function conformanceCloseReview(array $registry, ?array $bundle, string $reviewPath, ?string $root = null): array
{
    $findings = [];
    $review = conformanceReadJson($reviewPath);

    if ($review === null) {
        conformanceAdd($findings, 'FINAL_REVIEW_REQUIRED', 'review', 'no independent final review envelope: '.$reviewPath);

        return $findings;
    }

    $v2 = ($review['schema'] ?? null) === 'chatom-final-review/v2';

    if (! $v2 && ($review['schema'] ?? null) !== 'chatom-final-review/v1') {
        conformanceAdd($findings, 'REVIEW_MALFORMED', 'review', 'schema must be chatom-final-review/v1 or v2.');
    }

    if (($review['review_kind'] ?? null) !== 'code') {
        conformanceAdd($findings, 'REVIEW_DESIGN_ONLY', 'review', 'only a code review of the implementation closes; a design review does not.');
    }

    if ($bundle !== null) {
        if (($review['source_sha'] ?? null) !== ($bundle['source_sha'] ?? false)) {
            conformanceAdd($findings, 'REVIEW_WRONG_SOURCE', 'review', 'the review is of another source than the qualified one.');
        }

        if (($review['bundle_digest'] ?? null) !== ($bundle['digest'] ?? false)) {
            conformanceAdd($findings, 'REVIEW_WRONG_BUNDLE', 'review', 'the review is bound to another evidence bundle.');
        }
    }

    $reviewer = is_array($review['reviewer'] ?? null) ? $review['reviewer'] : [];

    foreach (['provider', 'model', 'session'] as $key) {
        if (! is_string($reviewer[$key] ?? null) || $reviewer[$key] === '') {
            conformanceAdd($findings, 'REVIEW_MALFORMED', 'review', "the reviewer does not state its {$key}.");
        }
    }

    $executor = is_array($bundle['executor'] ?? null) ? $bundle['executor'] : [];

    if ($executor !== [] && (($reviewer['session'] ?? null) === ($executor['session'] ?? false)
        || (! $v2 && ($reviewer['provider'] ?? null) === ($executor['provider'] ?? false) && ($reviewer['model'] ?? null) === ($executor['model'] ?? false)))) {
        conformanceAdd($findings, 'REVIEW_NOT_INDEPENDENT', 'review', 'the reviewer shares a session or a model with the executor.');
    }

    foreach ((array) ($bundle['implementation_sessions'] ?? []) as $writer) {
        if (($writer['session'] ?? null) === ($reviewer['session'] ?? false)) {
            conformanceAdd($findings, 'REVIEW_NOT_INDEPENDENT', 'review', 'the reviewer is a historical or correction writer.');
        }
    }

    if (! $v2 && ($review['verdict'] ?? null) !== 'approved') {
        conformanceAdd($findings, 'REVIEW_NOT_APPROVED', 'review', 'the verdict is not approved.');
    }

    $dispositions = [];

    foreach ((array) ($registry['invariants'] ?? []) as $row) {
        if (is_array($row)) {
            $dispositions[(string) $row['id']] = $row['disposition'] ?? null;
        }
    }

    $covered = array_map('strval', (array) ($review['coverage'] ?? []));

    if (count($covered) !== 138 || array_diff(conformanceFixedIds(), $covered) !== [] || array_diff($covered, conformanceFixedIds()) !== []) {
        conformanceAdd($findings, 'REVIEW_COVERAGE', 'review', 'the review does not cover exactly every invariant.');
    }

    $reviewed = is_array($review['dispositions'] ?? null) ? $review['dispositions'] : [];

    ksort($reviewed);
    ksort($dispositions);

    if ($reviewed !== $dispositions) {
        conformanceAdd($findings, 'REVIEW_COVERAGE', 'review', 'the reviewed dispositions differ from the registry.');
    }

    foreach ((array) ($review['findings'] ?? []) as $finding) {
        $open = is_array($finding) && ($finding['status'] ?? 'open') === 'open';
        $severe = is_array($finding) && in_array(strtolower((string) ($finding['severity'] ?? '')), ['major', 'blocker'], true);

        if ($open && $severe && ($finding['confirmed'] ?? true) !== false) {
            conformanceAdd($findings, 'REVIEW_OPEN_FINDING', (string) ($finding['id'] ?? '?'), 'an open confirmed Major or Blocker finding.');
        }
    }

    return $v2 ? [...$findings, ...conformanceReviewV2($registry, $bundle ?? [], $review, $root ?? dirname(__DIR__))] : $findings;
}

/** One immutable model verdict followed by at most one evidence-based coordinator correction acceptance. */
function conformanceReviewV2(array $registry, array $bundle, array $review, string $root): array
{
    $errors = [];
    $rawText = conformanceArtifact($root, $review['raw_review'] ?? null);
    $raw = $rawText === null ? null : json_decode($rawText, true);

    if (! is_array($raw) || ($review['raw_review']['verdict'] ?? null) !== ($raw['verdict'] ?? false)) {
        return [['REVIEW_RAW_INVALID', 'review', 'immutable raw review hash/verdict is missing or stale.']];
    }
    foreach (['review_kind', 'reviewer', 'round', 'reviewed_sha', 'reviewed_bundle_digest', 'coverage', 'dispositions', 'verdict'] as $key) {
        if (! array_key_exists($key, $review) || ($raw[$key] ?? null) !== $review[$key]) {
            conformanceAdd($errors, 'REVIEW_RAW_MISMATCH', 'review', 'raw verdict/envelope mismatch: '.$key);
        }
    }

    if (($review['round'] ?? null) !== 1 || ! in_array($review['correction_cycles'] ?? null, [0, 1], true)) {
        conformanceAdd($errors, 'REVIEW_LIMIT', 'review', 'round must be 1 and correction_cycles 0 or 1.');
    }
    $reviewer = (array) ($review['reviewer'] ?? []);

    if (($reviewer['provider'] ?? null) !== 'claude-code' || ($reviewer['model'] ?? null) !== 'claude-sonnet-5-5'
        || ($reviewer['effort'] ?? null) !== 'high' || ! conformanceNativeSession($root, $reviewer)) {
        conformanceAdd($errors, 'REVIEW_POLICY', 'review', 'final phase reviewer must be a native separate Sonnet/high session.');
    }
    $errors = [...$errors, ...conformanceFindingDispositions($raw, $review)];
    $resolved = array_column((array) ($review['findings'] ?? []), null, 'id');

    if (($review['correction_cycles'] ?? null) === 0) {
        if (($review['acceptance'] ?? null) !== 'approved' || ($raw['verdict'] ?? null) !== 'approved'
            || ($review['reviewed_sha'] ?? null) !== ($bundle['source_sha'] ?? false)
            || ($review['reviewed_bundle_digest'] ?? null) !== ($bundle['digest'] ?? false)
            || isset($review['correction']) || array_filter($resolved, static fn (array $f): bool => ($f['status'] ?? null) === 'fixed') !== []) {
            conformanceAdd($errors, 'REVIEW_NOT_APPROVED', 'review', 'direct approval requires the identical reviewed source and bundle, with no correction.');
        }

        return $errors;
    }

    return [...$errors, ...conformanceCorrectionFindings($bundle, $review, $resolved, $root, (string) $raw['verdict'])];
}

/** The same finding and bounded-diff rules apply to historical phase corrections and final corrections. */
function conformanceFindingDispositions(array $raw, array $review): array
{
    $errors = [];
    $rawFindings = array_column((array) ($raw['findings'] ?? []), null, 'id');
    $resolved = array_column((array) ($review['findings'] ?? []), null, 'id');

    if (count($rawFindings) !== count((array) ($raw['findings'] ?? [])) || count($resolved) !== count((array) ($review['findings'] ?? []))
        || array_diff_key($rawFindings, $resolved) !== [] || array_diff_key($resolved, $rawFindings) !== []) {
        conformanceAdd($errors, 'REVIEW_FINDING_INVALID', 'review', 'each original finding needs exactly one explicit disposition.');
    }
    foreach ($resolved as $id => $finding) {
        $original = $rawFindings[$id] ?? [];

        if (($finding['severity'] ?? null) !== ($original['severity'] ?? false)
            || ($finding['paths'] ?? null) !== ($original['paths'] ?? false)
            || ! is_bool($finding['confirmed'] ?? null) || trim((string) ($finding['reason'] ?? '')) === ''
            || ! in_array($finding['status'] ?? null, ['fixed', 'rejected', 'bounded'], true)
            || (($finding['confirmed'] ?? false) && in_array(strtolower((string) ($finding['severity'] ?? '')), ['major', 'blocker'], true) && ($finding['status'] ?? null) !== 'fixed')
            || (($finding['status'] ?? null) === 'rejected' && ($finding['confirmed'] ?? true))) {
            conformanceAdd($errors, 'REVIEW_OPEN_FINDING', (string) $id, 'finding disposition is unresolved, unbounded or contradicts the raw review.');
        }
    }

    return $errors;
}

function conformanceCorrectionFindings(array $bundle, array $review, array $resolved, string $root, string $verdict): array
{
    $errors = [];
    $packet = (array) ($review['correction'] ?? []);
    $beforeText = conformanceArtifact($root, $packet['reviewed_bundle'] ?? null);
    $before = $beforeText === null ? null : json_decode($beforeText, true);

    if (($review['acceptance'] ?? null) !== 'corrected_after' || ! in_array($verdict, ['approved', 'attention', 'rejected'], true)
        || ! is_array($before) || ($before['digest'] ?? null) !== conformanceBundleDigest($before)
        || ($before['digest'] ?? null) !== ($review['reviewed_bundle_digest'] ?? false)
        || ($before['source_sha'] ?? null) !== ($review['reviewed_sha'] ?? false)
        || ($before['source_sha'] ?? null) === ($bundle['source_sha'] ?? null)
        || ($before['registry_digest'] ?? null) !== ($bundle['registry_digest'] ?? false)) {
        conformanceAdd($errors, 'CORRECTION_BINDING', 'correction', 'corrected_after needs the original reviewed bundle and unchanged selected contract.');

        return $errors;
    }
    foreach ((array) ($before['implementation_sessions'] ?? []) as $writer) {
        if (! in_array($writer, (array) ($bundle['implementation_sessions'] ?? []), true)) {
            conformanceAdd($errors, 'WRITER_PROVENANCE', 'correction', 'historical writers cannot disappear after a correction.');
        }
    }
    $old = (array) ($before['source_files'] ?? []);
    $new = (array) ($bundle['source_files'] ?? []);
    $changed = [];
    foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $path) {
        if (($old[$path] ?? null) !== ($new[$path] ?? null)) {
            $changed[$path] = ['before' => $old[$path] ?? null, 'after' => $new[$path] ?? null];
        }
    }
    $paths = (array) ($packet['paths'] ?? []);

    // Inventories alone cannot attest commit identity or conceal an extra source change.
    $reviewedSha = (string) ($before['source_sha'] ?? '');
    $acceptedSha = (string) ($bundle['source_sha'] ?? '');
    $actualPaths = [];
    $gitExit = 1;

    if (preg_match('/^[a-f0-9]{40}$/', $reviewedSha) === 1 && preg_match('/^[a-f0-9]{40}$/', $acceptedSha) === 1) {
        exec('git -C '.escapeshellarg($root).' diff --name-only '.escapeshellarg($reviewedSha).' '.escapeshellarg($acceptedSha).' -- 2>/dev/null', $actualPaths, $gitExit);
    }
    $actualPaths = array_values(array_filter($actualPaths, static fn (string $path): bool => preg_match('~^(?:plans/|var/|artifacts/architecture/|tests/Consumer/receipts/|tests/Consumers/(?:Laravel|TypeScript)/receipts/)~', $path) !== 1));

    if ($gitExit !== 0 || array_diff($actualPaths, array_keys($changed)) !== [] || array_diff(array_keys($changed), $actualPaths) !== []) {
        conformanceAdd($errors, 'CORRECTION_BINDING', 'correction', 'source inventories must describe the real reviewed-to-accepted Git diff.');
    }
    foreach ($changed as $path => $fingerprints) {
        foreach (['before' => $reviewedSha, 'after' => $acceptedSha] as $side => $sha) {
            $bytes = conformanceSourceBytes($root, $path, $sha);

            if (($bytes === null ? null : hash('sha256', $bytes)) !== $fingerprints[$side]) {
                conformanceAdd($errors, 'CORRECTION_BINDING', $path, 'content fingerprint differs from the committed reviewed/accepted source.');
            }
        }
    }

    if ($changed === [] || array_diff_key($changed, $paths) !== [] || array_diff_key($paths, $changed) !== []) {
        conformanceAdd($errors, 'CORRECTION_UNCOVERED_PATH', 'correction', 'the packet must cover the entire actual source diff, with no extra paths.');
    }
    $checks = [];
    foreach ((array) ($bundle['receipts'] ?? []) as $receipt) {
        $checks[$receipt['invariant'].'/'.$receipt['kind'].'/'.$receipt['proof_ref']] = $receipt;
    }
    foreach ($paths as $path => $proof) {
        $finding = $resolved[$proof['finding'] ?? ''] ?? [];

        if (($changed[$path] ?? null) !== ['before' => $proof['before'] ?? null, 'after' => $proof['after'] ?? null]
            || ($finding['confirmed'] ?? null) !== true || ($finding['status'] ?? null) !== 'fixed'
            || ! in_array($path, (array) ($finding['paths'] ?? []), true)
            || ($proof['checks'] ?? []) === [] || ($proof['invariants'] ?? []) === []) {
            conformanceAdd($errors, 'CORRECTION_UNCOVERED_PATH', (string) $path, 'path fingerprints, confirmed finding and affected checks/IDs are required.');
        }
        foreach ((array) ($proof['invariants'] ?? []) as $id) {
            foreach (['positive', 'negative'] as $kind) {
                $matches = array_filter((array) ($proof['checks'] ?? []), static fn (mixed $key): bool => is_string($key)
                    && isset($checks[$key]) && ($checks[$key]['invariant'] ?? null) === $id && ($checks[$key]['kind'] ?? null) === $kind);

                if ($matches === []) {
                    conformanceAdd($errors, 'CORRECTION_CHECK_MISSING', (string) $path, 'each affected ID needs fresh positive and negative proof.');
                }
            }
        }
        foreach ((array) ($proof['checks'] ?? []) as $key) {
            if (! is_string($key) || ! isset($checks[$key]) || ($checks[$key]['source_sha'] ?? null) !== ($bundle['source_sha'] ?? false)) {
                conformanceAdd($errors, 'CORRECTION_CHECK_MISSING', (string) $path, 'unknown or old-SHA check.');
            }
        }
        foreach ((array) ($proof['authors'] ?? []) as $author) {
            if (! in_array($author, array_column((array) ($bundle['implementation_sessions'] ?? []), 'session'), true)) {
                conformanceAdd($errors, 'WRITER_PROVENANCE', (string) $path, 'correction author has no native provenance.');
            }
        }

        if (($proof['authors'] ?? []) === []) {
            conformanceAdd($errors, 'WRITER_PROVENANCE', (string) $path, 'correction authors are required.');
        }
    }
    $unchanged = array_diff_key($old, $changed);

    if ($unchanged !== array_diff_key($new, $changed) || ($packet['unchanged_dependency_digest'] ?? null) !== conformanceHash($unchanged)) {
        conformanceAdd($errors, 'CORRECTION_DEPENDENCY', 'correction', 'unchanged dependencies must match the original content inventory.');
    }
    foreach ($resolved as $id => $finding) {
        if (($finding['status'] ?? null) === 'fixed' && ! in_array($id, array_column($paths, 'finding'), true)) {
            conformanceAdd($errors, 'CORRECTION_UNCOVERED_PATH', (string) $id, 'a fixed finding has no source change.');
        }
    }

    return $errors;
}

/** Decode only the five immutable, already accepted native phase envelopes; never reinterpret their raw verdicts. */
function conformanceHistoricalPhaseFindings(array $phase, array $raw, string $root, string $gate, string $source): array
{
    $catalogue = conformanceReadJson($root.'/tests/Fixtures/Architecture/historical-phase-reviews.json');
    $expected = $catalogue['phases'][$gate] ?? null;
    $invalid = [['PHASE_REVIEW_REQUIRED', $gate, 'the original accepted native phase record, authorization or source ancestry is invalid.']];

    if (! in_array($gate, ['P1.5', 'P2.6', 'P3.10', 'P4.5', 'P5.5'], true) || ! is_array($expected)
        || ($phase['raw']['sha256'] ?? null) !== ($expected['record_sha256'] ?? false)
        || json_decode((string) conformanceArtifact($root, $phase['raw'] ?? null), true) !== $raw
        || ($raw['$schema'] ?? null) !== 'urn:swissknifeman:task:plan:phase-review:v1'
        || ($raw['gate'] ?? null) !== $gate || ($phase['acceptance'] ?? null) !== 'corrected_after'
        || ($raw['acceptance']['status'] ?? null) !== 'corrected_after'
        || ($raw['verdict'] ?? null) !== $expected['raw_verdict']
        || ($raw['round'] ?? null) !== 1 || ($raw['correction_cycles'] ?? null) !== $expected['correction_cycles']
        || ($raw['open']['blocker'] ?? null) !== 0 || ($raw['open']['major'] ?? null) !== 0) {
        return $invalid;
    }
    foreach (['reviewed_sha', 'accepted_sha'] as $key) {
        $phaseKey = $key === 'reviewed_sha' ? 'source_sha' : $key;

        if (($raw[$key] ?? null) !== $expected[$key] || ($phase[$phaseKey] ?? null) !== $expected[$key]) {
            return $invalid;
        }
    }
    foreach ($expected['reviewer'] as $key => $value) {
        if (($raw['reviewer'][$key] ?? null) !== $value) {
            return $invalid;
        }
    }
    foreach ((array) ($raw['findings'] ?? []) as $finding) {
        if (($finding['confirmed'] ?? true) && in_array(strtolower((string) ($finding['severity'] ?? '')), ['major', 'blocker'], true)
            && ! in_array($finding['status'] ?? null, ['fixed', 'corrected', 'corrected_after'], true)) {
            return $invalid;
        }
    }
    foreach ($expected['assets'] as $role => $hash) {
        if (($phase['assets'][$role]['sha256'] ?? null) !== $hash || conformanceArtifact($root, $phase['assets'][$role] ?? null) === null) {
            return $invalid;
        }
    }

    // Gate P1.5 alone carries a recorded second correction (native acceptance); it is a fixed historical exception, not a general allowance.
    if ($gate === 'P1.5') {
        $acceptance = json_decode((string) conformanceArtifact($root, $phase['assets']['native_acceptance']), true);

        if (($acceptance['accepted_sha'] ?? null) !== $expected['accepted_sha']
            || ($acceptance['reviewed_sha'] ?? null) !== $expected['reviewed_sha']
            || ($acceptance['review_count'] ?? null) !== 1 || ($acceptance['phase_correction_packages'] ?? null) !== 2
            || ($acceptance['phase_correction_max'] ?? null) !== 2 || ($acceptance['checks'] ?? []) === []
            || array_filter($acceptance['checks'], static fn (mixed $exit): bool => $exit !== 0) !== []) {
            return $invalid;
        }
    }
    foreach ([[$expected['reviewed_sha'], $expected['accepted_sha']], [$expected['accepted_sha'], $source]] as [$before, $after]) {
        if (preg_match('/^[a-f0-9]{40}$/', $after) !== 1) {
            return $invalid;
        }
        exec('git -C '.escapeshellarg($root).' merge-base --is-ancestor '.escapeshellarg($before).' '.escapeshellarg($after).' 2>/dev/null', $output, $exit);

        if ($exit !== 0) {
            return $invalid;
        }
    }

    return [];
}

function conformancePhaseFindings(array $phase, array $raw, string $root, string $gate, array $currentBundle): array
{
    if (($phase['acceptance'] ?? null) === 'approved') {
        foreach ((array) ($raw['findings'] ?? []) as $finding) {
            if (($finding['confirmed'] ?? true) && in_array(strtolower((string) ($finding['severity'] ?? '')), ['major', 'blocker'], true)
                && ($finding['status'] ?? 'open') !== 'fixed') {
                return [['PHASE_REVIEW_REQUIRED', $gate, 'historical phase still has an unresolved confirmed severe finding.']];
            }
        }

        return [];
    }
    $bytes = conformanceArtifact($root, $phase['correction_receipt'] ?? null);
    $receipt = $bytes === null ? null : json_decode($bytes, true);
    $acceptedBytes = is_array($receipt) ? conformanceArtifact($root, $receipt['accepted_bundle'] ?? null) : null;
    $accepted = $acceptedBytes === null ? null : json_decode($acceptedBytes, true);

    if (! is_array($receipt) || ! is_array($accepted) || ($receipt['schema'] ?? null) !== 'chatom-phase-correction/v1'
        || ($receipt['round'] ?? null) !== 1 || ($receipt['correction_cycles'] ?? null) !== 1
        || ($receipt['raw_review'] ?? null) !== ($phase['raw'] ?? false)
        || ($receipt['reviewed_sha'] ?? null) !== ($raw['source_sha'] ?? false)
        || ($receipt['reviewed_bundle_digest'] ?? null) !== ($raw['bundle_digest'] ?? false)
        || ($accepted['source_sha'] ?? null) !== ($receipt['source_sha'] ?? false)
        || ($accepted['digest'] ?? null) !== ($receipt['bundle_digest'] ?? false)
        || ($accepted['digest'] ?? null) !== conformanceBundleDigest($accepted)) {
        return [['PHASE_REVIEW_REQUIRED', $gate, 'corrected_after requires the immutable raw review and a bound single correction receipt.']];
    }
    $errors = conformanceFindingDispositions($raw, $receipt);
    $errors = [...$errors, ...conformanceCorrectionFindings($accepted, $receipt, array_column((array) ($receipt['findings'] ?? []), null, 'id'), $root, (string) ($raw['verdict'] ?? ''))];
    $affectedKeys = [];
    foreach ((array) ($receipt['correction']['paths'] ?? []) as $path) {
        $affectedKeys = [...$affectedKeys, ...(array) ($path['checks'] ?? [])];
    }
    foreach ((array) ($accepted['implementation_sessions'] ?? []) as $writer) {
        if (! conformanceNativeSession($root, $writer) || ! in_array($writer, (array) ($currentBundle['implementation_sessions'] ?? []), true)) {
            conformanceAdd($errors, 'WRITER_PROVENANCE', $gate, 'historical correction authors need native provenance in the final writer manifest.');
        }
    }
    foreach ((array) ($accepted['receipts'] ?? []) as $check) {
        $key = $check['invariant'].'/'.$check['kind'].'/'.$check['proof_ref'];

        if (! in_array($key, $affectedKeys, true)) {
            continue;
        }

        if (($check['source_sha'] ?? null) !== ($accepted['source_sha'] ?? false) || ($check['exit_code'] ?? null) !== 0
            || ($check['outcome'] ?? null) !== 'pass' || ($check['skips'] ?? null) !== []) {
            conformanceAdd($errors, 'PHASE_REVIEW_REQUIRED', $gate, 'historical affected checks did not pass on the accepted phase source.');
        }
        $errors = [...$errors, ...conformanceProofFindings($check, ['proof' => [$check['kind'] => [$check['proof_ref']]]], $root)];
    }

    return $errors === [] ? [] : [['PHASE_REVIEW_REQUIRED', $gate, 'invalid historical correction chain.'], ...$errors];
}

/**
 * Bounded authoring gate: fenced/inline code FQCNs and Markdown source links only.
 * It does not infer dependencies from arbitrary prose, short class names or dynamic PHP.
 *
 * @param  array<string, bool>  $publicTypes  Types in the per-package API manifests.
 * @return list<string> Stable diagnostics with document and line.
 */
function conformanceDocumentationBoundary(string $markdown, string $path, array $publicTypes): array
{
    $findings = [];
    $fenced = false;
    $php = false;
    $codeLines = [];
    foreach (explode("\n", $markdown) as $index => $line) {
        if (preg_match('/^\s*(```|~~~)/', $line) === 1) {
            $fenced = ! $fenced;
            $php = $fenced && preg_match('/php(?:\s|$)/', trim($line)) === 1;
            $codeLines[] = '';

            continue;
        }
        $code = $php ? $line : '';

        if (! $fenced) {
            preg_match_all('/`([^`]+)`/', $line, $inline);
            $code = implode(' ', $inline[1]);
        }
        $codeLines[] = $code;
        preg_match_all('~\]\(([^)]+)\)~', $line, $links);
        foreach ($links[1] as $link) {
            $target = rawurldecode(explode('#', $link)[0]);

            if (preg_match('~(?:^|/)(?:packages/)?([^/]+)/src/(.+)\.php$~', $target, $source) !== 1) {
                continue;
            }

            if (preg_match('~(?:^|/)Internal/~', $source[2]) === 1) {
                $findings[] = 'DOC_INTERNAL_LINK '.$path.':'.($index + 1).' '.$link;
            }
        }
    }

    $code = str_replace('\\\\', '\\', implode("\n", $codeLines));
    $code = (string) preg_replace_callback('~use\s+(Chatom\\\\[A-Za-z0-9_\\\\]+)\\\\\{([^}]+)\}~', static function (array $group): string {
        // Expand the entire import, keeping every newline so member diagnostics retain their document line.
        return str_repeat("\n", substr_count($group[0], "\n") - substr_count($group[2], "\n"))
            .implode(',', array_map(static fn (string $member): string => (string) preg_replace_callback(
                '/^(\s*)(?=\S)/',
                static fn (array $whitespace): string => $whitespace[1].$group[1].'\\',
                $member,
            ), explode(',', $group[2])));
    }, $code);
    preg_match_all('~\bChatom\\\\[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)+~', $code, $types, PREG_OFFSET_CAPTURE);
    foreach ($types[0] as [$type, $offset]) {
        // App\Chatom\... is a host namespace, not a Chatom package reference.
        if ($offset > 1 && $code[$offset - 1] === '\\' && preg_match('/[A-Za-z0-9_]/', $code[$offset - 2]) === 1) {
            continue;
        }
        $namespace = false;
        foreach (array_keys($publicTypes) as $published) {
            $namespace = $namespace || str_starts_with($published, $type.'\\');
        }
        $diagnostic = str_contains($type, '\\Internal\\') ? 'DOC_INTERNAL_TYPE' : (! isset($publicTypes[$type]) && ! $namespace ? 'DOC_UNCLASSIFIED_TYPE' : null);

        if ($diagnostic !== null) {
            $findings[] = $diagnostic.' '.$path.':'.(substr_count($code, "\n", 0, $offset) + 1).' '.$type;
        }
    }

    return array_values(array_unique($findings));
}

/** @return list<string> */
function conformanceDocumentationFindings(string $root): array
{
    $types = [];
    foreach (glob($root.'/packages/*/resources/contracts/php-api.json') ?: [] as $manifest) {
        foreach (array_keys((array) (conformanceReadJson($manifest)['types'] ?? [])) as $type) {
            $types[$type] = true;
        }
    }
    $findings = [];
    $directories = [...(glob($root.'/packages/*/docs') ?: []), $root.'/docs/advanced', $root.'/docs/guides'];
    foreach ($directories as $directory) {
        if (! is_dir($directory)) {
            continue;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && $file->getExtension() === 'md') {
                $findings = [...$findings, ...conformanceDocumentationBoundary((string) file_get_contents($file->getPathname()), substr($file->getPathname(), strlen($root) + 1), $types)];
            }
        }
    }
    sort($findings);

    return $findings;
}

function conformanceHead(string $root): ?string
{
    $top = trim((string) @shell_exec('git -C '.escapeshellarg($root).' rev-parse --show-toplevel 2>/dev/null'));

    if (realpath($top) !== realpath($root)) {
        return null;
    }
    $head = trim((string) @shell_exec('git -C '.escapeshellarg($root).' rev-parse HEAD 2>/dev/null'));

    return preg_match('~^[0-9a-f]{40}$~', $head) === 1 ? $head : null;
}

/** Historical phase evidence is checked against its original committed files, never today's replacements. */
function conformanceSourceBytes(string $root, string $path, ?string $sha): ?string
{
    if (conformanceRef($path) === null || ! is_string($sha) || preg_match('/^[a-f0-9]{40}$/', $sha) !== 1) {
        return null;
    }
    static $cache = [];
    $key = $root.'/'.$sha.':'.$path;

    if (! array_key_exists($key, $cache)) {
        $process = proc_open(['git', '-C', $root, 'show', $sha.':'.$path], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

        if (! is_resource($process)) {
            return null;
        }
        fclose($pipes[0]);
        $bytes = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $cache[$key] = proc_close($process) === 0 ? $bytes : null;
    }

    return $cache[$key];
}

/**
 * @param  array<string, mixed>  $registry
 * @return list<string> the matrix of security rows, one line each
 */
function conformanceSecurityMatrix(array $registry): array
{
    $lines = [];

    foreach ((array) ($registry['invariants'] ?? []) as $row) {
        if (is_array($row) && ($row['security'] ?? false) === true) {
            $lines[] = sprintf('%-4s %-9s +%d -%d  %s', $row['id'], $row['status'], count((array) ($row['proof']['positive'] ?? [])), count((array) ($row['proof']['negative'] ?? [])), $row['title']);
        }
    }

    return $lines;
}

/**
 * @param  list<string>  $argv
 * @return array{int, string} exit code and the report
 */
function conformanceRun(array $argv): array
{
    $options = ['root' => dirname(__DIR__), 'registry' => null, 'receipts' => null, 'review' => null, 'source-sha' => null];
    $flags = [];

    foreach ($argv as $argument) {
        if (preg_match('~^--([a-z-]+)=(.*)$~', $argument, $match) === 1 && array_key_exists($match[1], $options)) {
            $options[$match[1]] = $match[2];
        } elseif (in_array($argument, ['--check', '--qualification', '--closure', '--security-matrix', '--update-digest'], true)) {
            $flags[$argument] = true;
        } else {
            return [2, "unknown argument {$argument}\n"];
        }
    }

    $level = isset($flags['--closure']) ? 'closure' : (isset($flags['--qualification']) ? 'qualification' : 'check');
    $standalone = isset($flags['--security-matrix']) || isset($flags['--update-digest']);

    if (! $standalone && ! isset($flags['--check'])) {
        return [2, "usage: architecture-conformance.php --check [--qualification|--closure] | --security-matrix | --update-digest\n"];
    }

    if (isset($flags['--qualification'], $flags['--closure'])) {
        return [2, "--qualification and --closure are exclusive; --closure includes qualification\n"];
    }

    $root = rtrim((string) $options['root'], '/');
    $registryPath = (string) ($options['registry'] ?? $root.'/'.CONFORMANCE_REGISTRY);
    $registry = conformanceReadJson($registryPath);

    if ($registry === null) {
        return [1, "FAIL REGISTRY_INVALID registry: unreadable {$registryPath}\n"];
    }

    if (isset($flags['--update-digest'])) {
        $updated = preg_replace('~("digest":\s*")[0-9a-f]*(")~', '${1}'.conformanceRegistryDigest($registry).'${2}', (string) file_get_contents($registryPath), 1, $count);

        if ($count !== 1) {
            return [1, "FAIL REGISTRY_INVALID registry: no digest field to update\n"];
        }

        file_put_contents($registryPath, $updated);

        return [0, 'digest '.conformanceRegistryDigest($registry)."\n"];
    }

    [$findings, $pending] = conformanceCheckRegistry($registry, $root);
    $report = '';

    if (isset($flags['--security-matrix'])) {
        $securityIds = array_column(array_filter((array) ($registry['invariants'] ?? []), static fn (mixed $row): bool => is_array($row) && ($row['security'] ?? false) === true), 'id');
        // The identifier set and the digest guard every row, so a deleted security row cannot hide behind the filter.
        $report = implode("\n", conformanceSecurityMatrix($registry))."\n";
        $findings = array_values(array_filter($findings, static fn (array $finding): bool => in_array($finding[1], $securityIds, true)
            || in_array($finding[0], ['REGISTRY_INVALID', 'ID_MISSING', 'ID_DUPLICATE', 'ID_UNEXPECTED', 'DIGEST_MISMATCH'], true)));
        $level = 'security-matrix';
    } else {
        $bundle = null;

        if ($level !== 'check') {
            [$qualified, $bundle] = conformanceQualify($registry, $pending, $root, (string) ($options['receipts'] ?? $root.'/'.CONFORMANCE_RECEIPTS), $options['source-sha']);
            $findings = [...$findings, ...$qualified];
        }

        if ($level === 'closure') {
            $findings = [...$findings, ...conformanceCloseReview($registry, $bundle, (string) ($options['review'] ?? $root.'/'.CONFORMANCE_REVIEW), $root)];
        }
    }

    foreach ($findings as [$code, $subject, $message]) {
        $report .= "FAIL {$code} {$subject}: {$message}\n";
    }

    $rows = array_filter((array) ($registry['invariants'] ?? []), 'is_array');
    $verified = count(array_filter($rows, static fn (array $row): bool => ($row['status'] ?? null) === 'verified'));
    $report .= sprintf("%s %s: %d invariants, %d verified, %d planned, migration_pending %d, %d findings\n", $findings === [] ? 'PASS' : 'FAIL', $level, count($rows), $verified, count($rows) - $verified, $pending, count($findings));

    return [$findings === [] ? 0 : 1, $report];
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    [$code, $output] = conformanceRun(array_slice($argv, 1));
    fwrite($code === 2 ? STDERR : STDOUT, $output);
    exit($code);
}
