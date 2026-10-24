<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2).'/scripts/architecture-conformance.php';

/**
 * The architecture conformance registry and its three levels (scripts/architecture-conformance.php). The real registry
 * is checked structurally; every other behaviour is proved on synthetic workspaces, so a green real registry cannot
 * stand in for the negative controls. Fixtures are built here and discarded: nothing executes a tested command.
 */
const CONFORMANCE_TEST_SHA = '17168c71241ac8c9724748117a4cb78b5f6cd15b';
const CONFORMANCE_TEST_OTHER_SHA = '0000000000000000000000000000000000000001';

/** @var list<string> */
$GLOBALS['conformanceWorkspaces'] = [];

afterAll(function (): void {
    foreach ($GLOBALS['conformanceWorkspaces'] as $directory) {
        conformanceTestRemove($directory);
    }
});

function conformanceTestRemove(string $directory): void
{
    foreach (glob($directory.'/{,.}*', GLOB_BRACE | GLOB_NOSORT) ?: [] as $entry) {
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
    return json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/Architecture/invariants.json'), true, flags: JSON_THROW_ON_ERROR);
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
    file_put_contents($directory.'/source.txt', "source\n");
    file_put_contents($directory.'/proof.php', "<?php // alpha omega\n");
    file_put_contents($directory.'/adr.md', implode("\n", array_map(static fn (int $number): string => "- **Q{$number}** answer", range(1, 57)))."\n");
    file_put_contents($directory.'/inventories/write-seams.json', json_encode(['seams' => array_fill(0, $debt, ['caller' => 'x'])]));

    $rows = [];

    foreach (conformanceFixedIds() as $id) {
        $row = [
            'id' => $id, 'kind' => $id[0], 'title' => "Invariant {$id}", 'audit_lines' => '1-2', 'contract' => 'The selected guarantee.',
            'owner' => 'owner', 'disposition' => $id[0] === 'Q' ? 'answered' : 'complete_and_prove', 'status' => $status,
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
        'invariants' => $rows,
    ]), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    return $directory;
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

/** @return array<string, mixed> */
function conformanceTestReceipts(string $directory, string $sha = CONFORMANCE_TEST_SHA): array
{
    $registry = conformanceTestRegistryOf($directory);
    $receipts = [];

    foreach (conformanceFixedIds() as $id) {
        foreach (['positive', 'negative'] as $kind) {
            $receipts[] = ['invariant' => $id, 'kind' => $kind, 'command' => "/usr/bin/php8.4 vendor/bin/pest --filter {$id}", 'outcome' => 'pass', 'exit_code' => 0, 'assertions' => 2, 'skips' => [], 'source_sha' => $sha];
        }
    }

    return conformanceTestSealBundle([
        'schema' => 'chatom-conformance-receipts/v1', 'source_sha' => $sha, 'registry_digest' => conformanceRegistryDigest($registry),
        'executor' => ['provider' => 'claude-code', 'model' => 'claude-sonnet-5-5', 'session' => 'executor-session'],
        'environment' => ['php' => '8.4.1', 'database' => 'sqlite'], 'receipts' => $receipts, 'exceptions' => [], 'digest' => '',
    ]);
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
    file_put_contents($directory.'/receipts.json', json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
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
    file_put_contents($directory.'/review.json', json_encode($review, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

/**
 * @param  list<string>  $arguments
 * @return array{int, string, list<string>} exit code, report and the codes of the failures
 */
function conformanceTestRun(string $directory, array $arguments, string $sha = CONFORMANCE_TEST_SHA): array
{
    [$code, $report] = conformanceRun([...$arguments, '--root='.$directory, '--registry='.$directory.'/invariants.json', '--receipts='.$directory.'/receipts.json', '--review='.$directory.'/review.json', '--source-sha='.$sha]);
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

test('the real registry holds exactly T01-T56, A1-A25 and Q1-Q57', function (): void {
    $registry = conformanceTestRealRegistry();
    $ids = array_column($registry['invariants'], 'id');

    expect($ids)->toHaveCount(138)
        ->and(array_unique($ids))->toHaveCount(138)
        ->and($ids)->toEqualCanonicalizing(conformanceFixedIds())
        ->and(conformanceFixedIds())->toContain('T01', 'T56', 'A1', 'A25', 'Q1', 'Q57');
});

test('the real registry passes the structural check and reports its migration debt', function (): void {
    [$code, $report] = conformanceRun([]);
    expect($code)->toBe(2);

    [$code, $report] = conformanceRun(['--check']);

    expect($report)->toContain('PASS check: 138 invariants')
        ->and($report)->toMatch('~migration_pending [1-9]~')
        ->and($code)->toBe(0);
});

test('the real registry never presents planned work as verified', function (): void {
    $rows = array_column(conformanceTestRealRegistry()['invariants'], null, 'id');

    // A4 and A23 stay planned while the recorded migration inventories list entries; so does every row that needs runtime work.
    expect($rows['A4']['status'])->toBe('planned')
        ->and($rows['A23']['status'])->toBe('planned')
        ->and($rows['A4']['migration_gated'])->toBeTrue()
        ->and($rows['A23']['migration_gated'])->toBeTrue()
        ->and(array_filter($rows, static fn (array $row): bool => $row['status'] === 'planned'))->not->toBeEmpty();

    [$code, $report] = conformanceRun(['--check', '--qualification']);

    expect($code)->toBe(1)
        ->and($report)->toContain('NOT_VERIFIED A4')
        ->and($report)->toContain('MIGRATION_PENDING');
});

test('the real registry is cross-checked: every row has an owner, both proofs, a disposition and an ADR answer', function (): void {
    $registry = conformanceTestRealRegistry();

    foreach ($registry['invariants'] as $row) {
        expect($registry['owners'])->toHaveKey($row['owner'])
            ->and($row['proof']['positive'])->not->toBeEmpty()
            ->and($row['proof']['negative'])->not->toBeEmpty()
            ->and($row['disposition'])->toBeIn(CONFORMANCE_DISPOSITIONS)
            ->and($row['sources'])->not->toBeEmpty();
    }

    $adr = (string) file_get_contents(dirname(__DIR__, 2).'/'.$registry['adr']);

    foreach (array_filter($registry['invariants'], static fn (array $row): bool => $row['kind'] === 'Q') as $row) {
        expect($adr)->toContain($row['answer_anchor']);
    }
});

test('the real baseline and write inventory are consistent with the registry', function (): void {
    $registry = conformanceTestRealRegistry();
    $baseline = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/Architecture/baseline.json'), true, flags: JSON_THROW_ON_ERROR);
    $seams = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/Ownership/write-seams.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($baseline['head'])->toBe($registry['baseline_head'])
        ->and($seams['baseline_head'])->toBe($registry['baseline_head'])
        ->and($seams['contract'])->toBe($registry['migration_contracts'][0]['id'])
        ->and($baseline['identities'])->not->toBeEmpty()
        ->and($baseline['host_only_deprecated'])->not->toBeEmpty()
        ->and($baseline['new_spi'])->not->toBeEmpty()
        ->and($baseline['intentional_tightening'][0]['code'])->toBe('CHANNEL_LISTING_POLICY_REQUIRED')
        ->and($baseline['intentional_tightening'][0]['endpoints'])->toContain('core ChannelController index', 'core MentionController lookup');

    foreach ($baseline['identities'] as $identity) {
        expect($identity['sha256'])->toMatch('~^[0-9a-f]{64}$~')
            ->and(dirname(__DIR__, 2).'/'.$identity['path'])->toBeFile();
    }

    foreach ($baseline['boundary_callsites']['viewable_channel_ids'] as $callsite) {
        expect(dirname(__DIR__, 2).'/'.$callsite['file'])->toBeFile();
    }

    foreach ($seams['seams'] as $seam) {
        expect($seam['baseline_source_sha256'])->toMatch('~^[0-9a-f]{64}$~')
            ->and($seam['migration_owner'])->toBe('owner-state-store')
            ->and($seam['target_owner'])->not->toBe('')
            ->and(dirname(__DIR__, 2).'/'.$seam['file'])->toBeFile();
    }
});

test('rejects a removed invariant row at every level', function (): void {
    $directory = conformanceTestQualified();
    $registry = conformanceTestRegistryOf($directory);
    $registry['invariants'] = array_values(array_filter($registry['invariants'], static fn (array $row): bool => $row['id'] !== 'A4'));
    conformanceTestWriteRegistry($directory, $registry);
    $bundle = conformanceTestReceipts($directory);
    conformanceTestWriteBundle($directory, $bundle);
    conformanceTestWriteReview($directory, conformanceTestReview($directory, $bundle));

    foreach ([['--check'], ['--check', '--qualification'], ['--check', '--closure'], ['--security-matrix']] as $arguments) {
        [$code, , $codes] = conformanceTestRun($directory, $arguments);

        expect($code)->toBe(1, implode(' ', $arguments))->and($codes)->toContain('ID_MISSING');
    }

    // An unsealed deletion is caught as well, and an extra or duplicated row is not part of the fixed set.
    $registry = conformanceTestRegistryOf(conformanceTestWorkspace());
    $registry['invariants'] = array_values(array_filter($registry['invariants'], static fn (array $row): bool => $row['id'] !== 'T20'));
    $unsealed = conformanceTestWorkspace();
    conformanceTestWriteRegistry($unsealed, $registry, seal: false);
    [, , $codes] = conformanceTestRun($unsealed, ['--check']);
    expect($codes)->toContain('ID_MISSING', 'DIGEST_MISMATCH');

    $extra = conformanceTestRegistryOf(conformanceTestWorkspace());
    $extra['invariants'][] = [...$extra['invariants'][0], 'id' => 'T57'];
    $extra['invariants'][] = $extra['invariants'][1];
    $directory = conformanceTestWorkspace();
    conformanceTestWriteRegistry($directory, $extra);
    [, , $codes] = conformanceTestRun($directory, ['--check']);
    expect($codes)->toContain('ID_UNEXPECTED', 'ID_DUPLICATE');
});

test('rejects a Q answer missing from the ADR', function (): void {
    $directory = conformanceTestWorkspace();
    $registry = conformanceTestRegistryOf($directory);
    $registry['invariants'] = array_map(static fn (array $row): array => $row['id'] === 'Q31' ? [...$row, 'answer_anchor' => '**Q31 unanswered**'] : $row, $registry['invariants']);
    conformanceTestWriteRegistry($directory, $registry);

    [$code, $report, $codes] = conformanceTestRun($directory, ['--check']);

    expect($code)->toBe(1)->and($codes)->toBe(['ADR_ANCHOR_MISSING'])->and($report)->toContain('Q31');
});

test('rejects stale and missing proof, sources, owners and dispositions', function (string $case, string $expected): void {
    $directory = conformanceTestWorkspace();
    $registry = conformanceTestRegistryOf($directory);
    $mutate = static function (string $id, callable $change) use (&$registry): void {
        $registry['invariants'] = array_map(static fn (array $row): array => $row['id'] === $id ? $change($row) : $row, $registry['invariants']);
    };

    match ($case) {
        'verified proof file removed' => $mutate('T10', static fn (array $row): array => [...$row, 'proof' => ['positive' => ['gone.php::alpha'], 'negative' => $row['proof']['negative']]]),
        'verified proof needle stale' => $mutate('T10', static fn (array $row): array => [...$row, 'proof' => ['positive' => $row['proof']['positive'], 'negative' => ['proof.php::renamed-test']]]),
        'no negative proof' => $mutate('T10', static fn (array $row): array => [...$row, 'proof' => ['positive' => $row['proof']['positive'], 'negative' => []]]),
        'absolute proof path' => $mutate('T10', static fn (array $row): array => [...$row, 'status' => 'planned', 'proof' => ['positive' => ['/etc/passwd'], 'negative' => ['../outside.php']]]),
        'source removed' => $mutate('T10', static fn (array $row): array => [...$row, 'sources' => ['gone.txt']]),
        'owner unknown' => $mutate('T10', static fn (array $row): array => [...$row, 'owner' => 'nobody']),
        'disposition open' => $mutate('T10', static fn (array $row): array => [...$row, 'disposition' => 'open']),
        'status invented' => $mutate('T10', static fn (array $row): array => [...$row, 'status' => 'done']),
        'field missing' => $mutate('T10', static function (array $row): array {
            unset($row['contract']);

            return $row;
        }),
        'non-goal without rationale' => $mutate('T10', static fn (array $row): array => [...$row, 'non_goals' => [['what' => 'Something', 'rationale' => ' ']]]),
        'final review inside the registry' => $registry['final_review']['state'] = 'verified',
        default => throw new LogicException($case),
    };

    conformanceTestWriteRegistry($directory, $registry);
    [$code, , $codes] = conformanceTestRun($directory, ['--check']);

    expect($code)->toBe(1)->and($codes)->toContain($expected);
})->with([
    ['verified proof file removed', 'FALSE_COMPLETE'],
    ['verified proof needle stale', 'FALSE_COMPLETE'],
    ['no negative proof', 'PROOF_MISSING'],
    ['absolute proof path', 'PROOF_REF_INVALID'],
    ['source removed', 'SOURCE_MISSING'],
    ['owner unknown', 'OWNER_UNKNOWN'],
    ['disposition open', 'DISPOSITION_OPEN'],
    ['status invented', 'ROW_INVALID'],
    ['field missing', 'ROW_INVALID'],
    ['non-goal without rationale', 'NON_GOAL_RATIONALE_MISSING'],
    ['final review inside the registry', 'FALSE_COMPLETE'],
]);

test('an edit that is not resealed fails the digest, and --update-digest reseals a reviewed edit', function (): void {
    $directory = conformanceTestWorkspace();
    $registry = conformanceTestRegistryOf($directory);
    $registry['invariants'][0]['title'] = 'Reworded';
    conformanceTestWriteRegistry($directory, $registry, seal: false);

    [$code, , $codes] = conformanceTestRun($directory, ['--check']);
    expect($code)->toBe(1)->and($codes)->toBe(['DIGEST_MISMATCH']);

    [$code] = conformanceTestRun($directory, ['--update-digest']);
    expect($code)->toBe(0);
    [$code] = conformanceTestRun($directory, ['--check']);
    expect($code)->toBe(0);
});

test('migration debt is pending at --check and refused at qualification and closure, and a gated row stays planned', function (): void {
    $directory = conformanceTestWorkspace(debt: 2);
    $bundle = conformanceTestReceipts($directory);
    conformanceTestWriteBundle($directory, $bundle);
    conformanceTestWriteReview($directory, conformanceTestReview($directory, $bundle));

    [$code, $report, $codes] = conformanceTestRun($directory, ['--check']);
    expect($report)->toContain('migration_pending 2')
        // Every row is verified, so the gated A4 and A23 contradict the recorded debt.
        ->and($codes)->toBe(['FALSE_COMPLETE'])
        ->and($code)->toBe(1);

    $registry = conformanceTestRegistryOf($directory);
    $registry['invariants'] = array_map(static fn (array $row): array => ($row['migration_gated'] ?? false) ? [...$row, 'status' => 'planned', 'proof' => ['positive' => ['tests/Future/X.php'], 'negative' => ['tests/Future/Y.php']]] : $row, $registry['invariants']);
    conformanceTestWriteRegistry($directory, $registry);
    [$code, $report, $codes] = conformanceTestRun($directory, ['--check']);
    expect($code)->toBe(0)->and($report)->toContain('migration_pending 2');

    foreach (['--qualification', '--closure'] as $level) {
        [$code, , $codes] = conformanceTestRun($directory, ['--check', $level]);
        expect($code)->toBe(1)->and($codes)->toContain('MIGRATION_PENDING', 'NOT_VERIFIED');
    }
});

test('three levels: complete structural future proofs pass --check only', function (): void {
    $directory = conformanceTestWorkspace('planned');

    [$code, $report] = conformanceTestRun($directory, ['--check']);
    expect($code)->toBe(0)->and($report)->toContain('PASS check: 138 invariants, 0 verified, 138 planned');

    foreach (['--qualification', '--closure'] as $level) {
        [$code, , $codes] = conformanceTestRun($directory, ['--check', $level]);
        expect($code)->toBe(1)->and($codes)->toContain('NOT_VERIFIED', 'RECEIPTS_MISSING');
    }
});

test('three levels: full implementation receipts without a review pass qualification and closure needs FINAL_REVIEW_REQUIRED', function (): void {
    $directory = conformanceTestWorkspace();
    conformanceTestWriteBundle($directory, conformanceTestReceipts($directory));

    [$code, $report] = conformanceTestRun($directory, ['--check', '--qualification']);
    expect($code)->toBe(0)->and($report)->toContain('PASS qualification');

    [$code, , $codes] = conformanceTestRun($directory, ['--check', '--closure']);
    expect($code)->toBe(1)->and($codes)->toBe(['FINAL_REVIEW_REQUIRED']);
});

test('three levels: the same bundle with a valid independent review closes', function (): void {
    $directory = conformanceTestQualified();
    $before = md5_file($directory.'/receipts.json').md5_file($directory.'/invariants.json').md5_file($directory.'/review.json');

    foreach ([['--check'], ['--check', '--qualification'], ['--check', '--closure']] as $arguments) {
        [$code, $report] = conformanceTestRun($directory, $arguments);
        expect($code)->toBe(0, $report);
    }

    // The tool writes no result of its own, so no run can become an input of a digest.
    expect(md5_file($directory.'/receipts.json').md5_file($directory.'/invariants.json').md5_file($directory.'/review.json'))->toBe($before);
});

test('three levels: a bad receipt fails qualification and closure whatever the reviewer says', function (string $case, string $expected): void {
    $directory = conformanceTestWorkspace();
    $registry = conformanceTestRegistryOf($directory);
    $bundle = conformanceTestReceipts($directory);
    $sha = CONFORMANCE_TEST_SHA;
    $receipt = static fn (string $id, string $kind): int => array_keys(array_filter($bundle['receipts'], static fn (array $item): bool => $item['invariant'] === $id && $item['kind'] === $kind))[0];

    switch ($case) {
        case 'missing negative receipt':
            array_splice($bundle['receipts'], $receipt('A5', 'negative'), 1);

            break;
        case 'required skip':
            $bundle['receipts'][$receipt('T12', 'positive')]['skips'] = [['test' => 'database race', 'required' => true]];

            break;
        case 'failed receipt':
            $bundle['receipts'][$receipt('T12', 'negative')]['outcome'] = 'fail';

            break;
        case 'no assertions':
            $bundle['receipts'][$receipt('Q9', 'positive')]['assertions'] = 0;

            break;
        case 'receipt of another source':
            $bundle['receipts'][$receipt('A1', 'positive')]['source_sha'] = CONFORMANCE_TEST_OTHER_SHA;

            break;
        case 'bundle of another source':
            $sha = CONFORMANCE_TEST_OTHER_SHA;

            break;
        case 'stale bundle digest':
            $bundle['receipts'][$receipt('A1', 'positive')]['assertions'] = 9;
            $bundle['digest'] = conformanceBundleDigest([...$bundle, 'digest' => 'x']) === $bundle['digest'] ? 'y' : $bundle['digest'];

            break;
        case 'stale registry digest':
            $registry['invariants'][0]['title'] = 'Edited after the run';
            conformanceTestWriteRegistry($directory, $registry);

            break;
        case 'unproven exception':
            $bundle['exceptions'] = [['invariant' => 'A11', 'reason' => 'later', 'proven' => false]];

            break;
        case 'unsealed receipt for an unknown invariant':
            $bundle['receipts'][] = [...$bundle['receipts'][0], 'invariant' => 'T99'];

            break;
        default:
            throw new LogicException($case);
    }

    if ($case !== 'stale bundle digest') {
        $bundle = conformanceTestSealBundle($bundle);
    }

    conformanceTestWriteBundle($directory, $bundle);
    conformanceTestWriteReview($directory, conformanceTestReview($directory, $bundle));

    foreach (['--qualification', '--closure'] as $level) {
        [$code, , $codes] = conformanceTestRun($directory, ['--check', $level], $sha);

        expect($code)->toBe(1, $level)->and($codes)->toContain($expected);
    }
})->with([
    ['missing negative receipt', 'RECEIPT_MISSING'],
    ['required skip', 'REQUIRED_SKIP'],
    ['failed receipt', 'RECEIPT_FAILED'],
    ['no assertions', 'ASSERTIONS_EMPTY'],
    ['receipt of another source', 'WRONG_SOURCE'],
    ['bundle of another source', 'WRONG_SOURCE'],
    ['stale bundle digest', 'BUNDLE_DIGEST'],
    ['stale registry digest', 'REGISTRY_DIGEST_STALE'],
    ['unproven exception', 'UNPROVEN_EXCEPTION'],
    ['unsealed receipt for an unknown invariant', 'RECEIPT_UNKNOWN'],
]);

test('three levels: closure rejects a review that is not independent, not code, not bound or not complete', function (string $case, string $expected): void {
    $directory = conformanceTestWorkspace();
    $bundle = conformanceTestReceipts($directory);
    $review = conformanceTestReview($directory, $bundle);

    match ($case) {
        'executor session' => $review['reviewer']['session'] = 'executor-session',
        'executor model' => $review['reviewer'] = ['provider' => 'claude-code', 'model' => 'claude-sonnet-5-5', 'session' => 'fresh-session'],
        'design only' => $review['review_kind'] = 'design',
        'wrong bundle' => $review['bundle_digest'] = str_repeat('a', 64),
        'wrong source' => $review['source_sha'] = CONFORMANCE_TEST_OTHER_SHA,
        'open major finding' => $review['findings'] = [['id' => 'F2', 'severity' => 'Major', 'status' => 'open', 'confirmed' => true]],
        'open blocker finding' => $review['findings'] = [['id' => 'F3', 'severity' => 'blocker', 'status' => 'open']],
        'partial coverage' => $review['coverage'] = array_slice($review['coverage'], 0, 100),
        'changed disposition' => $review['dispositions']['T01'] = 'preserve_adapted',
        'rejected verdict' => $review['verdict'] = 'rejected',
        'malformed' => $review['schema'] = 'unknown',
        'no reviewer session' => $review['reviewer']['session'] = '',
        default => throw new LogicException($case),
    };

    conformanceTestWriteBundle($directory, $bundle);
    conformanceTestWriteReview($directory, $review);

    [$code] = conformanceTestRun($directory, ['--check', '--qualification']);
    [$closure, , $codes] = conformanceTestRun($directory, ['--check', '--closure']);

    expect($code)->toBe(0)->and($closure)->toBe(1)->and($codes)->toContain($expected);
})->with([
    ['executor session', 'REVIEW_NOT_INDEPENDENT'],
    ['executor model', 'REVIEW_NOT_INDEPENDENT'],
    ['design only', 'REVIEW_DESIGN_ONLY'],
    ['wrong bundle', 'REVIEW_WRONG_BUNDLE'],
    ['wrong source', 'REVIEW_WRONG_SOURCE'],
    ['open major finding', 'REVIEW_OPEN_FINDING'],
    ['open blocker finding', 'REVIEW_OPEN_FINDING'],
    ['partial coverage', 'REVIEW_COVERAGE'],
    ['changed disposition', 'REVIEW_COVERAGE'],
    ['rejected verdict', 'REVIEW_NOT_APPROVED'],
    ['malformed', 'REVIEW_MALFORMED'],
    ['no reviewer session', 'REVIEW_MALFORMED'],
]);

test('closure accepts closed Major findings, unconfirmed ones and open Minor ones', function (): void {
    $directory = conformanceTestWorkspace();
    $bundle = conformanceTestReceipts($directory);
    $review = conformanceTestReview($directory, $bundle);
    $review['findings'] = [
        ['id' => 'F1', 'severity' => 'major', 'status' => 'fixed', 'confirmed' => true],
        ['id' => 'F2', 'severity' => 'blocker', 'status' => 'open', 'confirmed' => false],
        ['id' => 'F3', 'severity' => 'minor', 'status' => 'open', 'confirmed' => true],
    ];
    conformanceTestWriteBundle($directory, $bundle);
    conformanceTestWriteReview($directory, $review);

    [$code, $report] = conformanceTestRun($directory, ['--check', '--closure']);

    expect($code)->toBe(0, $report);
});

test('the security matrix lists the security rows with both proofs and checks only them', function (): void {
    [$code, $report] = conformanceRun(['--security-matrix']);

    expect($code)->toBe(0)
        ->and($report)->toContain('T45')->toContain('A4')->toContain('A23')->toContain('A24')
        ->and($report)->toMatch('~A4 +planned +\+1 -1~');

    $directory = conformanceTestWorkspace();
    $registry = conformanceTestRegistryOf($directory);
    $registry['invariants'] = array_map(static fn (array $row): array => $row['id'] === 'A4' ? [...$row, 'proof' => ['positive' => ['proof.php::alpha'], 'negative' => []]] : $row, $registry['invariants']);
    conformanceTestWriteRegistry($directory, $registry);
    [$code, , $codes] = conformanceTestRun($directory, ['--security-matrix']);

    expect($code)->toBe(1)->and($codes)->toBe(['PROOF_MISSING']);
});

test('usage errors: unknown arguments, a level without --check and both upper levels together', function (): void {
    expect(conformanceRun(['--bogus'])[0])->toBe(2)
        ->and(conformanceRun(['--qualification'])[0])->toBe(2)
        ->and(conformanceRun(['--check', '--qualification', '--closure'])[0])->toBe(2);
});
