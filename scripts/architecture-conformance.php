<?php

declare(strict_types=1);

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

    foreach (['kind', 'title', 'audit_lines', 'contract', 'owner', 'disposition', 'status', 'security', 'sources', 'proof'] as $key) {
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

    $expected = $sourceSha ?? conformanceHead($root);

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

        $seen[$subject] = true;
    }

    foreach ($fixed as $id) {
        foreach (['positive', 'negative'] as $kind) {
            if (! isset($seen["{$id}/{$kind}"])) {
                conformanceAdd($findings, 'RECEIPT_MISSING', "{$id}/{$kind}", 'no passing receipt.');
            }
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
function conformanceCloseReview(array $registry, ?array $bundle, string $reviewPath): array
{
    $findings = [];
    $review = conformanceReadJson($reviewPath);

    if ($review === null) {
        conformanceAdd($findings, 'FINAL_REVIEW_REQUIRED', 'review', 'no independent final review envelope: '.$reviewPath);

        return $findings;
    }

    if (($review['schema'] ?? null) !== 'chatom-final-review/v1') {
        conformanceAdd($findings, 'REVIEW_MALFORMED', 'review', 'schema must be chatom-final-review/v1.');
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
        || (($reviewer['provider'] ?? null) === ($executor['provider'] ?? false) && ($reviewer['model'] ?? null) === ($executor['model'] ?? false)))) {
        conformanceAdd($findings, 'REVIEW_NOT_INDEPENDENT', 'review', 'the reviewer shares a session or a model with the executor.');
    }

    if (($review['verdict'] ?? null) !== 'approved') {
        conformanceAdd($findings, 'REVIEW_NOT_APPROVED', 'review', 'the verdict is not approved.');
    }

    $dispositions = [];

    foreach ((array) ($registry['invariants'] ?? []) as $row) {
        if (is_array($row)) {
            $dispositions[(string) $row['id']] = $row['disposition'] ?? null;
        }
    }

    $covered = array_map('strval', (array) ($review['coverage'] ?? []));

    if (array_diff(conformanceFixedIds(), $covered) !== [] || array_diff($covered, conformanceFixedIds()) !== []) {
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

    return $findings;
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
    $head = trim((string) @shell_exec('git -C '.escapeshellarg($root).' rev-parse HEAD 2>/dev/null'));

    return preg_match('~^[0-9a-f]{40}$~', $head) === 1 ? $head : null;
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
            $findings = [...$findings, ...conformanceCloseReview($registry, $bundle, (string) ($options['review'] ?? $root.'/'.CONFORMANCE_REVIEW))];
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
