<?php

declare(strict_types=1);

require_once __DIR__.'/../Fixtures/Architecture/ConformanceWorkspace.php';

function correctionTestReview(string $directory, array $bundle): array
{
    $review = conformanceTestReview($directory, $bundle);
    $review['schema'] = 'chatom-final-review/v2';
    $review['reviewer'] = conformanceTestNative($directory, 'final-review-session', 'claude-code', 'claude-sonnet-5-5', 'high');
    $review['round'] = 1;
    $review['reviewed_sha'] = $bundle['source_sha'];
    $review['reviewed_bundle_digest'] = $bundle['digest'];
    $review['correction_cycles'] = 0;
    $review['acceptance'] = 'approved';
    $review['findings'] = [];
    correctionTestRaw($directory, $review);

    return $review;
}

function correctionTestRaw(string $directory, array &$review): void
{
    $raw = array_intersect_key($review, array_flip(['review_kind', 'reviewer', 'round', 'reviewed_sha', 'reviewed_bundle_digest', 'coverage', 'dispositions', 'verdict', 'findings']));
    $review['raw_review'] = [...conformanceTestArtifact($directory, 'raw-review.json', json_encode($raw, JSON_THROW_ON_ERROR)), 'verdict' => $raw['verdict']];
}

/** The raw verdict stays attention; only the coordinator accepts the corrected candidate. */
function correctionTestCandidate(): array
{
    $directory = conformanceTestWorkspace();
    $before = conformanceTestReceipts($directory);
    $review = correctionTestReview($directory, $before);
    $review['verdict'] = 'attention';
    $review['findings'] = [['id' => 'F1', 'severity' => 'Major', 'paths' => ['source.txt']]];
    correctionTestRaw($directory, $review);
    $reviewed = conformanceTestArtifact($directory, 'reviewed-bundle.json', json_encode($before, JSON_THROW_ON_ERROR));
    file_put_contents($directory.'/source.txt', "corrected source\n");
    $after = conformanceTestReceipts($directory);
    $after['implementation_sessions'][] = conformanceTestNative($directory, 'correction-writer', 'codex', 'gpt-6.1-sol', 'xhigh');
    $after = conformanceTestSealBundle($after);
    $review['source_sha'] = $after['source_sha'];
    $review['bundle_digest'] = $after['digest'];
    $review['correction_cycles'] = 1;
    $review['acceptance'] = 'corrected_after';
    $review['findings'][0] += ['confirmed' => true, 'status' => 'fixed', 'reason' => 'Confirmed by the bounded regression and corrected by the owner.'];
    $review['correction'] = [
        'reviewed_bundle' => $reviewed,
        'paths' => ['source.txt' => [
            'finding' => 'F1', 'before' => $before['source_files']['source.txt'], 'after' => $after['source_files']['source.txt'],
            'invariants' => ['T55'], 'checks' => ['T55/positive/proof.php::alpha', 'T55/negative/proof.php::omega'], 'authors' => ['correction-writer'],
        ]],
        'unchanged_dependency_digest' => conformanceHash(array_diff_key($before['source_files'], ['source.txt' => true])),
    ];
    conformanceTestWriteBundle($directory, $after);
    conformanceTestWriteReview($directory, $review);

    return [$directory, $after, $review];
}

test('v2 approved exact source permits the historical Sonnet model in a distinct native session', function (): void {
    $directory = conformanceTestWorkspace();
    $bundle = conformanceTestReceipts($directory);
    conformanceTestWriteBundle($directory, $bundle);
    conformanceTestWriteReview($directory, correctionTestReview($directory, $bundle));

    [$exit, $report] = conformanceTestRun($directory, ['--check', '--closure']);
    expect($exit)->toBe(0, $report);
});

test('v2 corrected_after preserves the raw verdict and requalifies every required proof on the accepted source', function (): void {
    [$directory, $bundle, $review] = correctionTestCandidate();
    $before = hash_file('sha256', $directory.'/'.$review['raw_review']['path']);
    [$exit, $report] = conformanceTestRun($directory, ['--check', '--closure']);

    expect($exit)->toBe(0, $report)
        ->and($review['verdict'])->toBe('attention')
        ->and($review['acceptance'])->toBe('corrected_after')
        ->and(hash_file('sha256', $directory.'/'.$review['raw_review']['path']))->toBe($before)
        ->and(array_unique(array_column($bundle['receipts'], 'source_sha')))->toBe([$bundle['source_sha']]);
});

test('v2 fails closed on broken correction evidence', function (string $case, string $diagnostic): void {
    [$directory, $bundle, $review] = correctionTestCandidate();
    switch ($case) {
        case 'second review': $review['round'] = 2;

            break;
        case 'second fix': $review['correction_cycles'] = 2;

            break;
        case 'raw hash': $review['raw_review']['sha256'] = str_repeat('0', 64);

            break;
        case 'raw verdict rewritten': $review['verdict'] = 'approved';

            break;
        case 'wrong reviewed source': $review['reviewed_sha'] = str_repeat('f', 40);

            break;
        case 'wrong accepted source': $review['source_sha'] = conformanceTestSha($directory);

            break;
        case 'wrong accepted bundle': $review['bundle_digest'] = str_repeat('a', 64);

            break;
        case 'unknown changed path':
            file_put_contents($directory.'/unreviewed.php', '<?php // unapproved scope');
            $bundle['source_files'] = conformanceSourceFiles($directory);

            break;
        case 'content drift': file_put_contents($directory.'/source.txt', 'changed after qualification');

            break;
        case 'unresolved Major': $review['findings'][0]['status'] = 'bounded';

            break;
        case 'unresolved Blocker':
            $review['findings'][0]['severity'] = 'Blocker';
            $review['findings'][0]['status'] = 'open';

            break;
        case 'old receipt': $bundle['receipts'][0]['source_sha'] = conformanceTestSha($directory);

            break;
        case 'missing negative':
            $bundle['receipts'] = array_values(array_filter($bundle['receipts'], static fn (array $r): bool => ! ($r['invariant'] === 'T55' && $r['kind'] === 'negative')));

            break;
        case 'required skip': $bundle['receipts'][0]['skips'] = [['required' => true]];

            break;
        case 'wrong before fingerprint': $review['correction']['paths']['source.txt']['before'] = str_repeat('f', 64);

            break;
        case 'missing affected check': $review['correction']['paths']['source.txt']['checks'] = ['T55/positive/proof.php::alpha'];

            break;
        case 'unchanged dependency': $review['correction']['unchanged_dependency_digest'] = str_repeat('f', 64);

            break;
        case 'correction author omitted': array_pop($bundle['implementation_sessions']);

            break;
        case 'historical writer omitted': array_shift($bundle['implementation_sessions']);

            break;
        case 'writer reviewer session': $bundle['implementation_sessions'][] = $review['reviewer'];

            break;
        case 'invented writer identity': $bundle['implementation_sessions'][0]['model'] = 'fiction';

            break;
        case 'missing native': unset($bundle['implementation_sessions'][0]['native']);

            break;
        case 'design only': $review['review_kind'] = 'design';

            break;
        case 'coverage duplicate': $review['coverage'][] = 'T01';

            break;
        case 'fake raw proof': $bundle['receipts'][0]['raw']['sha256'] = str_repeat('0', 64);

            break;
        case 'self dependent input': $bundle['qualification'] = ['path' => 'artifacts/architecture/receipts.json'];

            break;
        default: throw new LogicException($case);
    }
    $bundle = conformanceTestSealBundle($bundle);

    if (! in_array($case, ['wrong accepted bundle', 'wrong accepted source'], true)) {
        $review['bundle_digest'] = $bundle['digest'];
    }
    conformanceTestWriteBundle($directory, $bundle);
    conformanceTestWriteReview($directory, $review);
    [$exit, $report, $codes] = conformanceTestRun($directory, ['--check', '--closure']);
    expect($exit)->toBe(1, $report)->and($codes)->toContain($diagnostic);
})->with([
    ['second review', 'REVIEW_LIMIT'], ['second fix', 'REVIEW_LIMIT'], ['raw hash', 'REVIEW_RAW_INVALID'],
    ['raw verdict rewritten', 'REVIEW_RAW_MISMATCH'], ['wrong reviewed source', 'CORRECTION_BINDING'],
    ['wrong accepted source', 'REVIEW_WRONG_SOURCE'], ['wrong accepted bundle', 'REVIEW_WRONG_BUNDLE'],
    ['unknown changed path', 'CORRECTION_UNCOVERED_PATH'], ['content drift', 'SOURCE_DRIFT'],
    ['unresolved Major', 'REVIEW_OPEN_FINDING'], ['unresolved Blocker', 'REVIEW_OPEN_FINDING'],
    ['old receipt', 'WRONG_SOURCE'], ['missing negative', 'RECEIPT_MISSING'], ['required skip', 'REQUIRED_SKIP'],
    ['wrong before fingerprint', 'CORRECTION_UNCOVERED_PATH'], ['missing affected check', 'CORRECTION_CHECK_MISSING'],
    ['unchanged dependency', 'CORRECTION_DEPENDENCY'], ['correction author omitted', 'WRITER_PROVENANCE'],
    ['historical writer omitted', 'WRITER_PROVENANCE'], ['writer reviewer session', 'REVIEW_NOT_INDEPENDENT'],
    ['invented writer identity', 'WRITER_PROVENANCE'], ['missing native', 'WRITER_PROVENANCE'],
    ['design only', 'REVIEW_DESIGN_ONLY'], ['coverage duplicate', 'REVIEW_COVERAGE'],
    ['fake raw proof', 'RAW_PROOF_INVALID'], ['self dependent input', 'INPUT_SELF_DEPENDENCY'],
]);

test('raw proof counts cannot replace a fixture rejection or an assertion in actual output', function (string $case, string $diagnostic): void {
    $directory = conformanceTestWorkspace();
    $bundle = conformanceTestReceipts($directory);
    $receipt = &$bundle['receipts'][1];
    $run = json_decode((string) conformanceArtifact($directory, $receipt['raw']), true, flags: JSON_THROW_ON_ERROR);
    match ($case) {
        'missing assertion' => $run['observations'][0]['contains'] = 'fictional assertion',
        'invalid accepted' => $run['invalid_rejected'] = false,
        'missing class' => $run['output'] = conformanceTestArtifact($directory, 'fatal.log', 'Class Missing not found EXPECTED_REJECTION'),
        'stale fixture' => $run['fixture']['sha256'] = str_repeat('a', 64),
        'old observed source' => $run['source_sha'] = CONFORMANCE_TEST_OTHER_SHA,
        default => throw new LogicException($case),
    };
    $receipt['raw'] = conformanceTestArtifact($directory, 'mutated-run.json', json_encode($run, JSON_THROW_ON_ERROR));
    conformanceTestWriteBundle($directory, conformanceTestSealBundle($bundle));
    [$exit, $report, $codes] = conformanceTestRun($directory, ['--check', '--qualification']);
    expect($exit)->toBe(1, $report)->and($codes)->toContain($diagnostic);
})->with([
    ['missing assertion', 'RAW_ASSERTION_MISSING'], ['invalid accepted', 'NEGATIVE_NOT_PROVEN'],
    ['missing class', 'NEGATIVE_NOT_PROVEN'], ['stale fixture', 'PROOF_BINDING_INVALID'], ['old observed source', 'RAW_PROOF_MISMATCH'],
]);

test('qualification requires fresh environment receipts and preserves historical phase SHAs', function (): void {
    $directory = conformanceTestWorkspace();
    file_put_contents($directory.'/source.txt', "a new qualified candidate\n");
    $bundle = conformanceTestReceipts($directory);
    conformanceTestWriteBundle($directory, $bundle);
    [$exit, $report] = conformanceTestRun($directory, ['--check', '--qualification']);
    expect($exit)->toBe(0, $report)->and($bundle['phase_reviews']['P1.5']['source_sha'])->toBe(conformanceTestSha($directory));

    $bundle['checks']['mysql-semantics']['source_sha'] = conformanceTestSha($directory);
    unset($bundle['checks']['npm-consumers']);
    $bundle['phase_reviews']['P2.6']['raw']['sha256'] = str_repeat('a', 64);
    conformanceTestWriteBundle($directory, conformanceTestSealBundle($bundle));
    [$exit, , $codes] = conformanceTestRun($directory, ['--check', '--qualification']);
    expect($exit)->toBe(1)->and($codes)->toContain('REQUIRED_CHECK', 'PHASE_REVIEW_REQUIRED');
});

test('collector binds shared real observations without reattributing their observed source SHA', function (): void {
    $directory = conformanceTestWorkspace();
    $registry = conformanceTestRegistryOf($directory);
    $bundle = conformanceTestReceipts($directory);
    [$receipts, $errors] = conformanceCollectProofs($registry, $directory, [['raw' => $bundle['receipts'][1]['raw'],
        'bindings' => [['invariant' => 'T54', 'kind' => 'negative'], ['invariant' => 'T55', 'kind' => 'negative']]]]);
    expect($errors)->toBe([])->and($receipts)->toHaveCount(2)
        ->and(array_column($receipts, 'source_sha'))->toBe([conformanceTestSha($directory), conformanceTestSha($directory)]);
    [$receipts, $errors] = conformanceCollectProofs($registry, $directory, [['raw' => $bundle['receipts'][1]['raw'],
        'bindings' => [['invariant' => 'T55', 'kind' => 'positive']]]]);
    expect($receipts)->toBe([])->and(array_column($errors, 0))->toContain('PROOF_BINDING_INVALID');
});

test('source override cannot identify a dirty checkout as its committed HEAD', function (): void {
    $directory = conformanceTestQualified();
    $sha = conformanceHead($directory);
    [$exit, $report] = conformanceTestRun($directory, ['--check', '--qualification'], $sha);
    expect($exit)->toBe(0, $report);
    [$exit, , $codes] = conformanceTestRun($directory, ['--check', '--qualification'], CONFORMANCE_TEST_OTHER_SHA);
    expect($exit)->toBe(1)->and($codes)->toContain('SOURCE_DRIFT');
    file_put_contents($directory.'/source.txt', 'dirty source');
    [$exit, , $codes] = conformanceTestRun($directory, ['--check', '--qualification'], $sha);
    expect($exit)->toBe(1)->and($codes)->toContain('SOURCE_DRIFT');
    conformanceTestRemove($directory.'/.git');
    expect(conformanceHead($directory))->toBeNull()->and(conformanceSourceDirty($directory))->toBeTrue();
    $bundle = conformanceReadJson($directory.'/artifacts/architecture/receipts.json');
    $bundle['source_files'] = conformanceSourceFiles($directory);
    $bundle = conformanceTestSealBundle($bundle);
    conformanceTestWriteBundle($directory, $bundle);
    [$exit, , $codes] = conformanceTestRun($directory, ['--check', '--qualification'], $sha);
    expect($exit)->toBe(1)->and($codes)->toContain('SOURCE_DRIFT', 'WRONG_SOURCE');
});

test('generic green output cannot replace an executed valid invalid twin', function (string $mutation): void {
    $directory = conformanceTestQualified();
    [$exit, $report] = conformanceTestRun($directory, ['--check', '--qualification']);
    expect($exit)->toBe(0, $report);
    $bundle = conformanceReadJson($directory.'/artifacts/architecture/receipts.json');
    $receipt = &$bundle['receipts'][1];
    $run = json_decode(conformanceArtifact($directory, $receipt['raw']), true, flags: JSON_THROW_ON_ERROR);

    if ($mutation === 'green wrapper') {
        $run['output'] = conformanceTestArtifact($directory, 'generic-pass.log', 'PASS unrelated-wrapper');
        $run['observations'] = [['contains' => 'PASS', 'passed' => true]];
        $run['diagnostic'] = 'PASS';
        $run['invalid_rejected'] = true;
    } elseif ($mutation === 'wrong executed case') {
        $run['reports'] = [conformanceTestJUnit($directory, 'unrelated-case', [['file' => 'proof.php', 'name' => 'unrelated wrapper', 'assertions' => 2]])];
    } else {
        $result = json_decode(conformanceArtifact($directory, $run['output']), true, flags: JSON_THROW_ON_ERROR);
        $result['cases'][0]['assertions']['fictional'] = ['actual' => true, 'passed' => true];
        $run['output'] = conformanceTestArtifact($directory, 'invented-assertion.json', json_encode($result, JSON_THROW_ON_ERROR));
    }
    $receipt['raw'] = conformanceTestArtifact($directory, 'generic-run.json', json_encode($run, JSON_THROW_ON_ERROR));
    conformanceTestWriteBundle($directory, conformanceTestSealBundle($bundle));
    [$exit, , $codes] = conformanceTestRun($directory, ['--check', '--qualification']);
    expect($exit)->toBe(1)->and($codes)->toContain('CASE_NOT_PROVEN');
})->with(['green wrapper', 'wrong executed case', 'invented assertions']);

test('required jobs reject focused tests and require actual suite static and server reports', function (string $mutation): void {
    $directory = conformanceTestQualified();
    $bundle = conformanceReadJson($directory.'/artifacts/architecture/receipts.json');
    [$exit, $report] = conformanceTestRun($directory, ['--check', '--qualification']);
    expect($exit)->toBe(0, $report);
    $id = match ($mutation) {
        'ApiManifest instead of PHPStan' => 'phpstan',
        'case presence instead of server run', 'missing server scenario' => 'mysql-semantics',
        default => 'php-suite',
    };
    $check = &$bundle['checks'][$id];
    $run = json_decode(conformanceArtifact($directory, $check['raw']), true, flags: JSON_THROW_ON_ERROR);

    if ($mutation === 'focused Pest') {
        $check['command'] = $run['command'] = 'php vendor/bin/pest tests/Arch/ArchitectureConformanceTest.php --filter "positive selected contract"';
    } elseif ($mutation === 'ApiManifest instead of PHPStan') {
        $check['command'] = $run['command'] = 'php vendor/bin/pest tests/Arch/ApiManifestTest.php';
    } elseif ($mutation === 'case presence instead of server run') {
        $check['command'] = $run['command'] = 'php vendor/bin/pest tests/Arch/ProjectionRecoveryCoverageTest.php';
    } elseif ($mutation === 'missing discovered case') {
        $bytes = conformanceArtifact($directory, $run['test_inventory']);
        $bytes = str_replace('</testSuite>', '<testMethod id="another_class::not executed"/></testSuite>', $bytes);
        $run['test_inventory'] = conformanceTestArtifact($directory, 'more-discovered.xml', $bytes);
    } else {
        // Even the correct mandatory command cannot cover a suite or server scenario with one unrelated case.
        $run['reports'] = [conformanceTestJUnit($directory, 'focused', [['file' => 'tests/Unit/ExampleTest.php', 'name' => 'single focused case', 'assertions' => 2]])];
        $run['assertions'] = 2;
    }
    $check['raw'] = conformanceTestArtifact($directory, 'focused-job.json', json_encode($run, JSON_THROW_ON_ERROR));
    conformanceTestWriteBundle($directory, conformanceTestSealBundle($bundle));
    [$exit, , $codes] = conformanceTestRun($directory, ['--check', '--qualification']);
    expect($exit)->toBe(1)->and($codes)->toContain('REQUIRED_CHECK');
})->with(['focused Pest', 'missing suite files', 'missing discovered case', 'ApiManifest instead of PHPStan', 'case presence instead of server run', 'missing server scenario']);

test('historical rejected phase requires a resolved bounded correction chain', function (string $mutation): void {
    [$directory, $bundle, $review] = correctionTestCandidate();
    $raw = ['source_sha' => $review['reviewed_sha'], 'bundle_digest' => $review['reviewed_bundle_digest'],
        'review_kind' => 'code', 'round' => 1, 'verdict' => 'rejected',
        'findings' => [['id' => 'F1', 'severity' => 'Blocker', 'status' => 'open', 'confirmed' => true, 'paths' => ['source.txt']]]];
    $phaseRaw = conformanceTestArtifact($directory, 'historical-rejected.json', json_encode($raw, JSON_THROW_ON_ERROR));
    $receipt = $review;
    $receipt['schema'] = 'chatom-phase-correction/v1';
    $receipt['raw_review'] = $phaseRaw;
    $receipt['findings'][0]['severity'] = 'Blocker';
    $receipt['accepted_bundle'] = conformanceTestArtifact($directory, 'phase-accepted.json', json_encode($bundle, JSON_THROW_ON_ERROR));

    if ($mutation === 'open Blocker') {
        $receipt['findings'][0]['status'] = 'open';
    } elseif ($mutation === 'uncovered diff') {
        $receipt['correction']['paths'] = [];
    } elseif ($mutation === 'wrong accepted SHA') {
        $receipt['source_sha'] = CONFORMANCE_TEST_OTHER_SHA;
    } elseif ($mutation === 'second cycle') {
        $receipt['correction_cycles'] = 2;
    } elseif ($mutation === 'stale affected check') {
        $accepted = $bundle;
        foreach ($accepted['receipts'] as &$check) {
            if ($check['invariant'] === 'T55') {
                $check['source_sha'] = $review['reviewed_sha'];
            }
        }
        unset($check);
        $accepted = conformanceTestSealBundle($accepted);
        $receipt['bundle_digest'] = $accepted['digest'];
        $receipt['accepted_bundle'] = conformanceTestArtifact($directory, 'phase-accepted-stale.json', json_encode($accepted, JSON_THROW_ON_ERROR));
    }
    $bundle['phase_reviews']['P2.6'] = ['source_sha' => $raw['source_sha'], 'raw' => $phaseRaw, 'acceptance' => 'corrected_after'];

    if ($mutation !== 'missing correction') {
        $bundle['phase_reviews']['P2.6']['correction_receipt'] = conformanceTestArtifact($directory, 'historical-correction.json', json_encode($receipt, JSON_THROW_ON_ERROR));
    }
    conformanceTestWriteBundle($directory, conformanceTestSealBundle($bundle));
    [$exit, $report, $codes] = conformanceTestRun($directory, ['--check', '--qualification']);
    expect($exit)->toBe($mutation === 'valid chain' ? 0 : 1, $report);

    if ($mutation !== 'valid chain') {
        expect($codes)->toContain('PHASE_REVIEW_REQUIRED');
    }
    expect(json_decode(conformanceArtifact($directory, $phaseRaw), true)['verdict'])->toBe('rejected');
})->with(['valid chain', 'missing correction', 'open Blocker', 'uncovered diff', 'wrong accepted SHA', 'second cycle', 'stale affected check']);

test('P6 qualification proof owners do not depend on the future final assurance session', function (): void {
    $directory = conformanceTestWorkspace();
    $registry = conformanceTestRegistryOf($directory);
    $production = array_column(conformanceTestRealRegistry()['invariants'], null, 'id');
    foreach ($registry['invariants'] as &$row) {
        if (in_array($row['id'], ['T54', 'T55', 'T56'], true)) {
            $actual = $production[$row['id']];
            expect($actual['status'])->toBe('planned')->and($actual['remaining_owners'])->toBe(['P6.2'])
                ->and($actual['phase_gate'])->toBe('P6.4')->and($actual['final_assurance_owner'])->toBe('P6.4');
            $row['remaining_owners'] = array_values(array_diff($actual['remaining_owners'], ['P6.2']));
            $row['phase_gate'] = $actual['phase_gate'];
            $row['final_assurance_owner'] = $actual['final_assurance_owner'];
        }
    }
    unset($row);
    conformanceTestWriteRegistry($directory, $registry);
    conformanceTestWriteBundle($directory, conformanceTestReceipts($directory));
    [$exit, $report] = conformanceTestRun($directory, ['--check', '--qualification']);
    expect($exit)->toBe(0, $report);
    [$exit, , $codes] = conformanceTestRun($directory, ['--check', '--closure']);
    expect($exit)->toBe(1)->and($codes)->toBe(['FINAL_REVIEW_REQUIRED']);
});

test('final phase review is a gate and cannot become an implementation prerequisite', function (string $field): void {
    $actual = array_column(conformanceTestRealRegistry()['invariants'], null, 'id')['T38'];
    expect($actual['phase_gate'])->toBe('P6.4')
        ->and($actual['remaining_owners'])->toBe([])
        ->and($actual['status'])->toBe('verified');
    $directory = conformanceTestWorkspace();
    $registry = conformanceTestRegistryOf($directory);
    conformanceTestWriteRegistry($directory, $registry);
    [$exit, $report] = conformanceTestRun($directory, ['--check']);
    expect($exit)->toBe(0, $report);
    foreach ($registry['invariants'] as &$row) {
        if ($row['id'] === 'T38') {
            $row['status'] = 'planned';
            $row[$field] = $field === 'proof_owner' ? 'P6.4' : ['P6.4'];
        }
    }
    unset($row);
    conformanceTestWriteRegistry($directory, $registry);
    [$exit, , $codes] = conformanceTestRun($directory, ['--check']);
    expect($exit)->toBe(1)->and($codes)->toContain('PHASE_GATE_AS_OWNER');
})->with(['implementation_owners', 'proof_owner', 'remaining_owners']);

test('native Pest JUnit descriptions map to discovery IDs including datasets', function (): void {
    $directory = conformanceTestWorkspace();
    $junit = '<testsuite><testcase name="rejects a fixture with data set &quot;(\'invalid\')&quot;" file="tests/Unit/ExampleTest.php::rejects a fixture with data set &quot;(\'invalid\')&quot;" class="Tests\Unit\ExampleTest" classname="Tests.Unit.ExampleTest" assertions="3"/></testsuite>';
    $cases = conformanceJUnitCases($directory, [conformanceTestArtifact($directory, 'native-junit.xml', $junit)]);
    expect($cases)->toHaveCount(1)->and($cases[0]['runner_id'])->toBe("P\\Tests\\Unit\\ExampleTest::__pest_evaluable_rejects_a_fixture#('invalid')")
        ->and(conformanceCaseMatches($cases[0], 'tests/Unit/ExampleTest.php::rejects a fixture'))->toBeTrue();
});
