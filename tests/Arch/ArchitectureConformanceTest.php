<?php

declare(strict_types=1);
use Chatom\Capabilities\Data\CapabilityDefinition;
use Chatom\Operations\Pipeline\OperationDefinition;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Outbox\Data\DeliveryDefinition;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Tests\Arch\Support\ConformanceIdentityControl;
use Chatom\Tests\Arch\Support\ConformanceProofControl;

require_once __DIR__.'/../Fixtures/Architecture/ConformanceWorkspace.php';
require_once __DIR__.'/Support/ConformanceProofControl.php';
require_once __DIR__.'/Support/ConformanceIdentityControl.php';

test('canonical core manifest retains Composer identity without a replacement package', function (): void {
    $sources = ConformanceIdentityControl::sources(dirname(__DIR__, 2));
    $findings = ConformanceIdentityControl::core($sources);
    ConformanceProofControl::verify('tests/Arch/ArchitectureConformanceTest.php::canonical core manifest retains Composer identity without a replacement package',
        ConformanceIdentityControl::VERSION, ['findings' => $findings, 'outcome' => $findings === [] ? 'accepted' : 'rejected', 'diagnostic' => $findings[0] ?? '']);
});

test('canonical distribution retains vendor npm scope PHP namespaces and GitHub identities', function (): void {
    $sources = ConformanceIdentityControl::sources(dirname(__DIR__, 2));
    $findings = ConformanceIdentityControl::distribution($sources);
    ConformanceProofControl::verify('tests/Arch/ArchitectureConformanceTest.php::canonical distribution retains vendor npm scope PHP namespaces and GitHub identities',
        ConformanceIdentityControl::VERSION, ['findings' => $findings, 'outcome' => $findings === [] ? 'accepted' : 'rejected', 'diagnostic' => $findings[0] ?? '']);
});

test('canonical distribution rejects renames replacement packages and foreign repository identities', function (): void {
    $proof = 'tests/Arch/ArchitectureConformanceTest.php::canonical distribution rejects renames replacement packages and foreign repository identities';
    $sources = ConformanceIdentityControl::sources(dirname(__DIR__, 2));
    $observations = [];
    foreach (ConformanceProofControl::control($proof)['input']['overrides'] as $name => $overrides) {
        $mutated = $sources;
        foreach ($overrides as $path => $fields) {
            $mutated[$path] = array_replace($mutated[$path], $fields);
        }
        $observations[$name] = ConformanceIdentityControl::distribution($mutated);
    }
    $flat = array_merge(...array_values($observations));
    ConformanceProofControl::verify($proof, ConformanceIdentityControl::VERSION, [...$observations,
        'outcome' => $flat === [] ? 'accepted' : 'rejected', 'diagnostic' => implode("\n", $flat)]);
});

test('positive selected contract keeps the base chat domain and typed availability separate from implementations', function (): void {
    $root = dirname(__DIR__, 2);
    $manifest = conformanceReadJson($root.'/packages/core/composer.json');
    expect($manifest['name'])->toBe('axiomasoft/chatom')
        ->and(conformanceRatchetFindings(CONFORMANCE_PACKAGE_GRAPH_BASELINE, []))->toBe([])
        ->and($manifest['autoload']['psr-4']['Chatom\\'])->toBe('src/')
        ->and($manifest['extra']['chatom']['owns']['tables'])->toContain('chatom_reactions', 'chatom_pins', 'chatom_mentions');
    foreach (['Actors', 'Channels', 'Members', 'Messages', 'Documents', 'ReadState', 'Reactions', 'Pins', 'Mentions'] as $module) {
        expect(is_dir($root.'/packages/core/src/'.$module))->toBeTrue($module);
    }
    $registrar = new ReflectionClass(PluginRegistrar::class);
    foreach (['capability' => CapabilityDefinition::class, 'operation' => OperationDefinition::class,
        'delivery' => DeliveryDefinition::class, 'stage' => StageDefinition::class] as $method => $type) {
        expect((string) $registrar->getMethod($method)->getParameters()[0]->getType())->toBe($type);
    }
    $directory = conformanceTestWorkspace();
    conformanceTestWriteBundle($directory, conformanceTestReceipts($directory));
    [$exit, $report] = conformanceTestRun($directory, ['--check', '--qualification']);
    expect($exit)->toBe(0, $report)->and(file_exists($directory.'/artifacts/architecture/review.json'))->toBeFalse();
    ConformanceProofControl::verify('tests/Arch/ArchitectureConformanceTest.php::positive selected contract keeps the base chat domain and typed availability separate from implementations', 'selected-contract/v1', ['core' => $manifest['name'], 'namespace' => $manifest['autoload']['psr-4']['Chatom\\'], 'tables' => $manifest['extra']['chatom']['owns']['tables'], 'qualification_exit' => $exit, 'review_exists' => file_exists($directory.'/artifacts/architecture/review.json'), 'outcome' => $exit === 0 ? 'accepted' : 'rejected', 'diagnostic' => '']);

});

test('negative selected contract refuses missing question answers unowned proofs and weakened dispositions', function (): void {
    $directory = conformanceTestWorkspace();
    $registry = conformanceTestRegistryOf($directory);
    foreach ($registry['invariants'] as &$row) {
        if ($row['id'] === 'Q57') {
            $row['answer_anchor'] = '**Q57 absent answer**';
        }

        if ($row['id'] === 'T55') {
            $row['remaining_owners'] = ['P6.2'];
        }

        if ($row['id'] === 'T56') {
            $row['disposition'] = 'ignored';
        }

        if ($row['id'] === 'T54') {
            $row['proof']['negative'] = [];
        }
    }
    unset($row);
    conformanceTestWriteRegistry($directory, $registry);
    [$exit, , $codes] = conformanceTestRun($directory, ['--check']);
    $ratchet = conformanceRatchetFindings(CONFORMANCE_PACKAGE_GRAPH_BASELINE, [['source_file' => 'unapproved.php', 'occurrences' => 1]]);
    ConformanceProofControl::verify('tests/Arch/ArchitectureConformanceTest.php::negative selected contract refuses missing question answers unowned proofs and weakened dispositions',
        'registry-structure/v1', ['exit_code' => $exit, 'codes' => $codes, 'ratchet_codes' => array_column($ratchet, 0),
            'outcome' => $exit === 1 && $ratchet !== [] ? 'rejected' : 'accepted', 'diagnostic' => implode("\n", $codes)]);
});

test('the real registry holds exactly T01-T56, A1-A25 and Q1-Q57', function (): void {
    $registry = conformanceTestRealRegistry();
    $ids = array_column($registry['invariants'], 'id');

    expect($ids)->toHaveCount(138)
        ->and(array_unique($ids))->toHaveCount(138)
        ->and($ids)->toEqualCanonicalizing(conformanceFixedIds())
        ->and(conformanceFixedIds())->toContain('T01', 'T56', 'A1', 'A25', 'Q1', 'Q57');
});

test('the real registry passes the structural check and reports zero migration debt', function (): void {
    [$code, $report] = conformanceRun([]);
    expect($code)->toBe(2);

    [$code, $report] = conformanceRun(['--check']);

    expect($report)->toContain('PASS check: 138 invariants')
        ->and($report)->toContain('migration_pending 0')
        ->and($code)->toBe(0);
});

test('the real registry records completed P2 obligations with zero migration debt', function (): void {
    $rows = array_column(conformanceTestRealRegistry()['invariants'], null, 'id');

    foreach (['T03', 'T14', 'T15', 'A4', 'A8', 'A23', 'Q19', 'Q20', 'Q21', 'Q22', 'Q23', 'Q45', 'Q46'] as $id) {
        expect($rows[$id]['status'])->toBe('verified', $id);
    }
    expect($rows['A4']['migration_gated'])->toBeTrue()
        ->and($rows['A23']['migration_gated'])->toBeTrue();

    [$code, $report] = conformanceRun(['--check']);
    expect($code)->toBe(0)->and($report)->toContain('migration_pending 0')
        ->and($report)->not->toContain('MIGRATION_PENDING');
    // Synthetic workspaces below still reject nonempty debt and falsely verified rows at every level.
});

test('the real registry is cross-checked: every row has an owner, both proofs, a disposition and an ADR answer', function (): void {
    $registry = conformanceTestRealRegistry();
    [$findings, $pending] = conformanceCheckRegistry($registry, dirname(__DIR__, 2));
    ConformanceProofControl::verify('tests/Arch/ArchitectureConformanceTest.php::the real registry is cross-checked: every row has an owner, both proofs, a disposition and an ADR answer',
        'registry-structure/v1', ['rows' => count($registry['invariants']), 'findings' => $findings,
            'migration_pending' => $pending, 'outcome' => $findings === [] ? 'accepted' : 'rejected', 'diagnostic' => $findings[0][0] ?? '']);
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

    $observations = [];
    foreach ([['--check'], ['--check', '--qualification'], ['--check', '--closure'], ['--security-matrix']] as $arguments) {
        [$code, , $codes] = conformanceTestRun($directory, $arguments);

        expect($code)->toBe(1, implode(' ', $arguments))->and($codes)->toContain('ID_MISSING');
        $observations[implode(' ', $arguments)] = ['exit' => $code, 'codes' => $codes];
    }

    // An unsealed deletion is caught as well, and an extra or duplicated row is not part of the fixed set.
    $registry = conformanceTestRegistryOf(conformanceTestWorkspace());
    $registry['invariants'] = array_values(array_filter($registry['invariants'], static fn (array $row): bool => $row['id'] !== 'T20'));
    $unsealed = conformanceTestWorkspace();
    conformanceTestWriteRegistry($unsealed, $registry, seal: false);
    [, , $codes] = conformanceTestRun($unsealed, ['--check']);
    expect($codes)->toContain('ID_MISSING', 'DIGEST_MISMATCH');
    $observations['unsealed deletion'] = $codes;

    $extra = conformanceTestRegistryOf(conformanceTestWorkspace());
    $extra['invariants'][] = [...$extra['invariants'][0], 'id' => 'T57'];
    $extra['invariants'][] = $extra['invariants'][1];
    $directory = conformanceTestWorkspace();
    conformanceTestWriteRegistry($directory, $extra);
    [, , $codes] = conformanceTestRun($directory, ['--check']);
    expect($codes)->toContain('ID_UNEXPECTED', 'ID_DUPLICATE');
    ConformanceProofControl::verify('tests/Arch/ArchitectureConformanceTest.php::rejects a removed invariant row at every level', 'registry-membership/v1', [...$observations, 'extra_and_duplicate' => $codes, 'outcome' => in_array('ID_UNEXPECTED', $codes, true) ? 'rejected' : 'accepted', 'diagnostic' => implode("\n", $codes)]);

});

test('rejects a Q answer missing from the ADR', function (): void {
    $proof = 'tests/Arch/ArchitectureConformanceTest.php::rejects a Q answer missing from the ADR';
    $input = ConformanceProofControl::control($proof)['input'];
    $directory = conformanceTestWorkspace();
    $registry = conformanceTestRegistryOf($directory);
    $registry['invariants'] = array_map(static fn (array $row): array => $row['id'] === $input['invariant'] ? [...$row, 'answer_anchor' => $input['missing_answer']] : $row, $registry['invariants']);
    conformanceTestWriteRegistry($directory, $registry);

    [$findings, $pending] = conformanceCheckRegistry(conformanceTestRegistryOf($directory), $directory);
    ConformanceProofControl::verify($proof,
        'registry-structure/v1', ['findings' => array_map(static fn (array $finding): array => array_slice($finding, 0, 2), $findings),
            'migration_pending' => $pending, 'outcome' => $findings === [] ? 'accepted' : 'rejected', 'diagnostic' => $findings[0][0] ?? '']);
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
    ConformanceProofControl::verify('tests/Arch/ArchitectureConformanceTest.php::rejects stale and missing proof, sources, owners and dispositions', 'registry-structure/v1', ['exit' => $code, 'codes' => $codes, 'outcome' => $code === 1 ? 'rejected' : 'accepted', 'diagnostic' => implode("\n", $codes)], $this->dataName());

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
    $before = md5_file($directory.'/artifacts/architecture/receipts.json').md5_file($directory.'/invariants.json').md5_file($directory.'/artifacts/architecture/review.json');

    foreach ([['--check'], ['--check', '--qualification'], ['--check', '--closure']] as $arguments) {
        [$code, $report] = conformanceTestRun($directory, $arguments);
        expect($code)->toBe(0, $report);
    }

    // The tool writes no result of its own, so no run can become an input of a digest.
    expect(md5_file($directory.'/artifacts/architecture/receipts.json').md5_file($directory.'/invariants.json').md5_file($directory.'/artifacts/architecture/review.json'))->toBe($before);
});

test('three levels: a bad receipt fails qualification and closure whatever the reviewer says', function (string $case, string $expected): void {
    $directory = conformanceTestWorkspace();
    $registry = conformanceTestRegistryOf($directory);
    $bundle = conformanceTestReceipts($directory);
    $sha = conformanceTestSha($directory);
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
        ->and($report)->toMatch('~A4 +verified +\+1 -2~');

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
