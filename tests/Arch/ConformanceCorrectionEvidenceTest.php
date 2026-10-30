<?php

declare(strict_types=1);
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Illuminate\Foundation\Auth\User;
use PHPUnit\Framework\ExpectationFailedException;

require_once __DIR__.'/../Fixtures/Architecture/ConformanceWorkspace.php';
require_once dirname(__DIR__, 2).'/scripts/collect-conformance-proofs.php';
require_once __DIR__.'/Support/ConformanceProofControl.php';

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
    [$exit, $report, $codes] = conformanceTestRun($directory, ['--check', '--closure']);

    expect($exit)->toBe(0, $report)
        ->and($review['verdict'])->toBe('attention')
        ->and($review['acceptance'])->toBe('corrected_after')
        ->and(hash_file('sha256', $directory.'/'.$review['raw_review']['path']))->toBe($before)
        ->and(array_unique(array_column($bundle['receipts'], 'source_sha')))->toBe([$bundle['source_sha']]);
    ConformanceProofControl::verify('tests/Arch/ConformanceCorrectionEvidenceTest.php::v2 corrected_after preserves the raw verdict and requalifies every required proof on the accepted source', 'conformance-correction/v1',
        ['exit' => $exit, 'codes' => $codes, 'outcome' => $exit === 0 ? 'accepted' : 'rejected', 'diagnostic' => implode("\n", $codes)], $this->dataName() === '' ? null : $this->dataName());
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
    ConformanceProofControl::verify('tests/Arch/ConformanceCorrectionEvidenceTest.php::v2 fails closed on broken correction evidence', 'conformance-correction/v1',
        ['exit' => $exit, 'codes' => $codes, 'outcome' => $exit === 0 ? 'accepted' : 'rejected', 'diagnostic' => implode("\n", $codes)], $this->dataName() === '' ? null : $this->dataName());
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
            expect($actual['status'])->toBeIn(['planned', 'verified'])->and($actual['remaining_owners'])->toBe($actual['status'] === 'planned' ? ['P6.2'] : [])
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
    ConformanceProofControl::verify('tests/Arch/ConformanceCorrectionEvidenceTest.php::P6 qualification proof owners do not depend on the future final assurance session', 'qualification-before-review/v1', ['closure_exit' => $exit, 'codes' => $codes, 'outcome' => 'accepted', 'diagnostic' => '']);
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
    ConformanceProofControl::verify('tests/Arch/ConformanceCorrectionEvidenceTest.php::final phase review is a gate and cannot become an implementation prerequisite', 'phase-gate-owner/v1', ['exit' => $exit, 'codes' => $codes, 'outcome' => $exit === 1 ? 'rejected' : 'accepted', 'diagnostic' => implode("\n", $codes)], $this->dataName());
})->with(['implementation_owners', 'proof_owner', 'remaining_owners']);

test('native Pest JUnit descriptions map to discovery IDs including datasets', function (): void {
    $directory = conformanceTestWorkspace();
    $junit = '<testsuite><testcase name="rejects a fixture with data set &quot;(\'invalid\')&quot;" file="tests/Unit/ExampleTest.php::rejects a fixture with data set &quot;(\'invalid\')&quot;" class="Tests\Unit\ExampleTest" classname="Tests.Unit.ExampleTest" assertions="3"/></testsuite>';
    $cases = conformanceJUnitCases($directory, [conformanceTestArtifact($directory, 'native-junit.xml', $junit)]);
    expect($cases)->toHaveCount(1)->and($cases[0]['runner_id'])->toBe("P\\Tests\\Unit\\ExampleTest::__pest_evaluable_rejects_a_fixture#('invalid')")
        ->and(conformanceCaseMatches($cases[0], 'tests/Unit/ExampleTest.php::rejects a fixture'))->toBeTrue();
});

test('proof selectors reject invented suffixes and unrelated datasets', function (): void {
    $case = ['file' => 'tests/Arch/ExampleTest.php', 'name' => 'canonical with invented result'];
    expect(conformanceCaseMatches($case, 'tests/Arch/ExampleTest.php::canonical'))->toBeFalse();
    $case['name'] = 'it canonical with data set "invalid"';
    expect(conformanceCaseMatches($case, 'tests/Arch/ExampleTest.php::canonical'))->toBeTrue()
        ->and(conformanceCaseMatches($case, 'tests/Arch/ExampleTest.php::invalid'))->toBeFalse()
        ->and(conformanceCaseMatches($case, 'tests/Arch/OtherTest.php::canonical'))->toBeFalse();
});

test('collector selectors include ordinary dataset letters and reject line breaks and unrelated suffixes', function (): void {
    $command = conformanceProofRunner('tests/Arch/ExampleTest.php::canonical', 'artifacts/architecture/example');
    $filter = $command[array_search('--filter', $command, true) + 1];
    foreach (['canonical', 'it canonical', 'Tests\\Arch\\ExampleTest::canonical with data set "runner"', 'it canonical with (\'invalid\') with data set "runner"', 'canonical with data set #0'] as $name) {
        expect(preg_match($filter, $name))->toBe(1, $name);
    }
    foreach (["canonical with data set \"run\nner\"", 'canonical with unrelated suffix', 'different with data set "runner"'] as $name) {
        expect(preg_match($filter, $name))->toBe(0, $name);
    }
});

test('exception observations preserve repeated attempts and propagate the same actual exception once', function (): void {
    $observations = [];
    $calls = 0;
    $error = new LogicException('controlled invalid input');
    $attempt = ConformanceProofControl::observeException(function () use (&$calls, $error): never {
        $calls++;

        throw $error;
    }, $observations, 'rejection');
    foreach ([1, 2] as $expectedCalls) {
        try {
            $attempt();
            test()->fail('The detector exception was swallowed.');
        } catch (LogicException $caught) {
            expect($caught)->toBe($error)->and($calls)->toBe($expectedCalls);
        }
    }
    $accepted = ConformanceProofControl::observeException(static fn (): string => 'accepted', $observations, 'rejection');
    expect($accepted())->toBe('accepted')
        ->and(array_keys($observations))->toBe(['rejection', 'rejection#2', 'rejection#3'])
        ->and($observations['rejection'])->toBe(['class' => LogicException::class, 'message' => $error->getMessage()])
        ->and($observations['rejection#2'])->toBe($observations['rejection'])
        ->and($observations['rejection#3'])->toBeNull();
});

/** Execute actual test cases once; mutation tests only replace their evidence in the throwaway evidence directory. */
function conformanceCollectorObserved(): array
{
    static $observed;

    if ($observed !== null) {
        return $observed;
    }
    $directory = conformanceTestCollectorWorkspace();
    $proofs = array_keys(conformanceReadJson($directory.'/'.CONFORMANCE_PROOF_CONTROLS)['cases']);
    [$exit, $output] = conformanceProofCollectorRun(['--root='.$directory, '--collect', '--proof='.$proofs[0], '--proof='.$proofs[1],
        '--output=artifacts/architecture/real-controls']);

    if ($exit !== 0) {
        throw new RuntimeException($output);
    }

    return $observed = [$directory, conformanceReadJson($directory.'/'.CONFORMANCE_REGISTRY), json_decode($output, true, flags: JSON_THROW_ON_ERROR)];
}

test('production proof collector executes valid invalid controls and binds actual JUnit counts without approvals', function (): void {
    [$directory, $registry, $result] = conformanceCollectorObserved();
    expect($result['receipts'])->toHaveCount(4)->and($result['inputs'])->toHaveCount(2)
        ->and($result['required_bindings'])->toBe(276)->and($result['unproven'])->toHaveCount(272)
        ->and($result['complete'])->toBeFalse()->and($result['failures'])->toBe([])
        ->and(array_intersect(['checks', 'phase_reviews', 'implementation_sessions', 'executor'], array_keys($result)))->toBe([]);
    foreach ($result['receipts'] as $receipt) {
        $run = json_decode(conformanceArtifact($directory, $receipt['raw']), true, flags: JSON_THROW_ON_ERROR);
        $junit = conformanceJUnitCases($directory, $run['reports']);
        expect($receipt['source_sha'])->toBe(conformanceHead($directory))
            ->and($receipt['assertions'])->toBe($junit[0]['assertions'])->toBe(3)
            ->and($receipt['environment']['database'])->toBe('sqlite')
            ->and($receipt['environment']['database_name'])->toBe(':memory:')
            ->and($receipt['environment']['auth_model'])->toBe(User::class)
            ->and($receipt['skips'])->toBe([])
            ->and(conformanceArtifact($directory, $run['runner_output']))->toContain('PASS')
            ->and(conformanceProofFindings($receipt, array_column($registry['invariants'], null, 'id')[$receipt['invariant']], $directory))->toBe([]);
    }
    expect(conformanceReadJson($directory.'/artifacts/architecture/real-controls/collection.json'))->toBe($result);
});

test('dataset proofs bind every real invocation and refuse a selected subset or invented per-case count', function (): void {
    $directory = conformanceTestCollectorWorkspace();
    $proof = 'tests/Arch/DocumentationBoundaryTest.php::documentation datasets reject each unpublished reference with its actual source diagnostic';
    $registry = conformanceReadJson($directory.'/'.CONFORMANCE_REGISTRY);
    foreach ($registry['invariants'] as &$row) {
        if ($row['id'] === 'T02') {
            $row['proof']['negative'] = [$proof];
        }
    }
    unset($row);
    $registry = conformanceTestSeal($registry);
    file_put_contents($directory.'/'.CONFORMANCE_REGISTRY, json_encode($registry, JSON_THROW_ON_ERROR));
    // This is an actual throwaway source commit, never an override of the work checkout's identity.
    conformanceTestCommit($directory);
    [$exit, $result] = conformanceProofCollection($directory, $registry, [$proof], 'artifacts/architecture/datasets');
    expect($exit)->toBe(0, json_encode($result['failures']))->and($result['receipts'])->toHaveCount(1);
    $receipt = $result['receipts'][0];
    $run = json_decode(conformanceArtifact($directory, $receipt['raw']), true, flags: JSON_THROW_ON_ERROR);
    $report = json_decode(conformanceArtifact($directory, $run['output']), true, flags: JSON_THROW_ON_ERROR);
    $actual = $report['cases'][0];
    $cases = conformanceJUnitCases($directory, $run['reports']);
    $control = conformanceReadJson($directory.'/'.CONFORMANCE_PROOF_CONTROLS)['cases'][$proof];
    expect($cases)->toHaveCount(2)
        ->and($run['assertions'])->toBe(array_sum(array_column($cases, 'assertions')))
        ->and(conformanceProofDatasetsMatch($actual, $cases, $control))->toBeTrue()
        ->and(conformanceProofFindings($receipt, array_column($registry['invariants'], null, 'id')['T02'], $directory))->toBe([]);

    $subset = $actual;
    unset($subset['datasets'][array_key_last($subset['datasets'])]);
    $subsetCases = array_values(array_filter($cases, static fn (array $case): bool => str_contains($case['name'], '"'.array_key_first($subset['datasets']).'"')));
    expect($subsetCases)->toHaveCount(1)
        ->and(conformanceProofDatasetsMatch($subset, $subsetCases, $control))->toBeFalse();
    $wrongCount = $actual;
    $wrongCount['datasets'][array_key_first($wrongCount['datasets'])]++;
    expect(conformanceProofDatasetsMatch($wrongCount, $cases, $control))->toBeFalse();
    $unreported = $actual;
    unset($unreported['datasets']);
    expect(conformanceProofDatasetsMatch($unreported, $subsetCases, $control))->toBeFalse();

    // Even retaining all canonical observations cannot turn a one-dataset JUnit run into complete evidence.
    $report['cases'][0] = $subset;
    $run['output'] = conformanceTestArtifact($directory, 'dataset-subset.json', json_encode($report, JSON_THROW_ON_ERROR));
    $xml = new DOMDocument;
    $xml->loadXML(conformanceArtifact($directory, $run['reports'][0]));
    foreach (iterator_to_array($xml->getElementsByTagName('testcase')) as $case) {
        if (! str_contains($case->getAttribute('name'), '"'.array_key_first($subset['datasets']).'"')) {
            $case->parentNode->removeChild($case);
        }
    }
    $run['reports'] = [conformanceTestArtifact($directory, 'dataset-subset.xml', $xml->saveXML())];
    $run['assertions'] = $report['cases'][0]['assertion_count'] = array_sum($subset['datasets']);
    $run['output'] = conformanceTestArtifact($directory, 'dataset-subset-counted.json', json_encode($report, JSON_THROW_ON_ERROR));
    $receipt['raw'] = conformanceTestArtifact($directory, 'dataset-subset-run.json', json_encode($run, JSON_THROW_ON_ERROR));
    $errors = conformanceProofFindings($receipt, array_column($registry['invariants'], null, 'id')['T02'], $directory);
    expect(array_column($errors, 0))->toContain('CASE_NOT_PROVEN');
});

test('production proof inventory accounts for every canonical binding without turning references into receipts', function (): void {
    $registry = conformanceTestRealRegistry();
    $root = dirname(__DIR__, 2);
    [$exit, $result] = conformanceProofCollection($root, $registry);
    $expected = [];
    foreach ($registry['invariants'] as $row) {
        foreach ($row['proof'] as $kind => $proofs) {
            foreach ($proofs as $proof) {
                $expected[] = [$row['id'], $kind, $proof];
            }
        }
    }
    $controls = conformanceReadJson($root.'/'.CONFORMANCE_PROOF_CONTROLS)['cases'];
    $ready = count(array_filter($expected, static fn (array $binding): bool => isset($controls[$binding[2]])));
    expect($exit)->toBe(0)->and($result['receipts'])->toBe([])->and($result['required_bindings'])->toBe(count($expected))
        ->and(array_map(static fn (array $binding): array => [$binding['invariant'], $binding['kind'], $binding['proof_ref']], $result['unproven']))->toBe($expected)
        ->and(array_count_values(array_column($result['unproven'], 'reason'))['CONTROL_READY_NOT_RUN'])->toBe($ready)
        ->and(array_values(array_unique(array_column($result['unproven'], 'reason'))))->toBe(['CONTROL_READY_NOT_RUN']);
});

test('production proof collection rejects forged absent stale and wrongly selected evidence', function (string $mutation, string $diagnostic): void {
    [$directory, $registry, $result] = conformanceCollectorObserved();
    $input = $result['inputs'][1];
    $run = json_decode(conformanceArtifact($directory, $input['raw']), true, flags: JSON_THROW_ON_ERROR);
    $report = json_decode(conformanceArtifact($directory, $run['output']), true, flags: JSON_THROW_ON_ERROR);
    switch ($mutation) {
        case 'missing raw': $input['raw']['path'] .= '.absent';

            break;
        case 'stale source': $run['source_sha'] = CONFORMANCE_TEST_OTHER_SHA;

            break;
        case 'detector source': $report['source_sha'] = CONFORMANCE_TEST_OTHER_SHA;

            break;
        case 'detector dirty': $report['source_dirty'] = true;

            break;
        case 'detector missing clean flag': unset($report['source_dirty']);

            break;
        case 'detector environment': $report['environment']['database'] = 'unobserved';

            break;
        case 'stale fixture': $run['fixture']['sha256'] = str_repeat('a', 64);

            break;
        case 'missing output': $run['output']['path'] .= '.absent';

            break;
        case 'missing JUnit': $run['reports'][0]['path'] .= '.absent';

            break;
        case 'forged count': $run['assertions'] = 99;

            break;
        case 'invented diagnostic': $run['diagnostic'] = 'INVENTED_REJECTION';

            break;
        case 'forged assertion':
            $report['cases'][0]['assertions']['findings'] = ['actual' => [], 'passed' => true];
            $run['output'] = conformanceTestArtifact($directory, 'forged-detector.json', json_encode($report, JSON_THROW_ON_ERROR));

            break;
        case 'wrong selector':
            $xml = str_replace('name="documentation boundary rejects an unpublished class instead of blessing a plausible name"',
                'name="documentation boundary rejects an unpublished class instead of blessing a plausible name with forged suffix"', conformanceArtifact($directory, $run['reports'][0]));
            $run['reports'] = [conformanceTestArtifact($directory, 'wrong-selector.xml', $xml)];

            break;
        case 'skipped case':
            $xml = new DOMDocument;
            $xml->loadXML(conformanceArtifact($directory, $run['reports'][0]));
            $xml->getElementsByTagName('testcase')->item(0)->appendChild($xml->createElement('skipped'));
            $run['reports'] = [conformanceTestArtifact($directory, 'skipped-case.xml', $xml->saveXML())];

            break;
        default: throw new LogicException($mutation);
    }

    if (str_starts_with($mutation, 'detector ')) {
        $run['output'] = conformanceTestArtifact($directory, 'contradictory-detector.json', json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    if ($mutation !== 'missing raw') {
        $input['raw'] = conformanceTestArtifact($directory, 'mutated-'.str_replace(' ', '-', $mutation).'.json', json_encode($run, JSON_THROW_ON_ERROR));
    }
    [$receipts, $errors] = conformanceCollectProofs($registry, $directory, [$input]);
    expect($receipts)->toBe([])->and(array_column($errors, 0))->toContain($diagnostic);
})->with([
    ['missing raw', 'RAW_PROOF_INVALID'], ['stale source', 'SOURCE_DRIFT'], ['stale fixture', 'PROOF_BINDING_INVALID'],
    ['missing output', 'RAW_ASSERTION_MISSING'], ['missing JUnit', 'CASE_NOT_PROVEN'], ['forged count', 'CASE_NOT_PROVEN'],
    ['invented diagnostic', 'NEGATIVE_NOT_PROVEN'], ['forged assertion', 'RAW_ASSERTION_MISSING'],
    ['wrong selector', 'CASE_NOT_PROVEN'], ['skipped case', 'CASE_NOT_PROVEN'],
    ['detector source', 'DETECTOR_PROVENANCE'], ['detector dirty', 'DETECTOR_PROVENANCE'],
    ['detector missing clean flag', 'DETECTOR_PROVENANCE'], ['detector environment', 'DETECTOR_PROVENANCE'],
]);

test('production proof collector refuses dirty sources and unknown or missing selections without creating evidence', function (): void {
    $directory = conformanceTestCollectorWorkspace();
    $registry = conformanceReadJson($directory.'/'.CONFORMANCE_REGISTRY);
    [$exit, $result] = conformanceProofCollection($directory, $registry, [], 'artifacts/architecture/no-selection');
    expect($exit)->toBe(2)->and($result['failures'][0]['reason'])->toBe('EXPLICIT_PROOF_SELECTION_REQUIRED');
    [$exit, $result] = conformanceProofCollection($directory, $registry, ['tests/Arch/UnknownTest.php::absent'], 'artifacts/architecture/unknown');
    expect($exit)->toBe(1)->and($result['receipts'])->toBe([])->and($result['failures'][0]['reason'])->toBe('UNKNOWN_PROOF_REFERENCE');
    file_put_contents($directory.'/source.txt', 'not frozen');
    [$exit, $result] = conformanceProofCollection($directory, $registry, ['anything'], 'artifacts/architecture/dirty');
    expect($exit)->toBe(1)->and($result['receipts'])->toBe([])->and($result['failures'][0]['reason'])->toBe('SOURCE_DRIFT')
        ->and($result['source_sha'])->toBeNull()->and($result['source_dirty'])->toBeTrue()
        ->and(file_exists($directory.'/artifacts/architecture/dirty'))->toBeFalse();
});

test('production proof runner cannot green an absent selector or a missing detector report', function (string $mutation): void {
    $directory = conformanceTestCollectorWorkspace();
    $registry = conformanceReadJson($directory.'/'.CONFORMANCE_REGISTRY);
    $proof = array_keys(conformanceReadJson($directory.'/'.CONFORMANCE_PROOF_CONTROLS)['cases'])[0];

    if ($mutation === 'absent selector') {
        $path = $directory.'/tests/Arch/DocumentationBoundaryTest.php';
        $source = file_get_contents($path);
        file_put_contents($path, str_replace("test('documentation boundary accepts classified API SPI and package owned examples'",
            "test('a different test case'", $source));
    } else {
        $path = $directory.'/tests/Arch/Support/ConformanceProofControl.php';
        $source = file_get_contents($path);
        file_put_contents($path, str_replace("        \$destination = getenv('CHATOM_PROOF_REPORT');", '        return;', $source));
    }
    conformanceTestCommit($directory);
    [$exit, $result] = conformanceProofCollection($directory, $registry, [$proof], 'artifacts/architecture/absent');
    expect($exit)->toBe(1)->and($result['receipts'])->toBe([])->and($result['unproven'])->toHaveCount(276)
        ->and($result['failures'][0]['reason'])->toBe($mutation === 'absent selector' ? 'RUNNER_FAILED' : 'RUNNER_PROOF_ABSENT');
})->with(['absent selector', 'absent detector']);

test('production proof evidence cannot overwrite a run or escape its evidence directory through a symlink', function (): void {
    [$directory, $registry, $result] = conformanceCollectorObserved();
    $proof = $result['receipts'][0]['proof_ref'];
    $digest = hash_file('sha256', $directory.'/artifacts/architecture/real-controls/collection.json');
    expect(fn () => conformanceProofCollection($directory, $registry, [$proof], 'artifacts/architecture/real-controls'))->toThrow(RuntimeException::class)
        ->and(hash_file('sha256', $directory.'/artifacts/architecture/real-controls/collection.json'))->toBe($digest);
    symlink($directory.'/tests', $directory.'/artifacts/architecture/escape');
    expect(fn () => conformanceProofCollection($directory, $registry, [$proof], 'artifacts/architecture/escape/forbidden'))->toThrow(RuntimeException::class)
        ->and(file_exists($directory.'/tests/forbidden'))->toBeFalse();
    unlink($directory.'/artifacts/architecture/escape');
});

test('production proof fixture cleanup unlinks shared dependencies without traversing them', function (): void {
    $directory = conformanceTestWorkspace();
    mkdir($directory.'/retained');
    file_put_contents($directory.'/retained/source.txt', 'retained dependency');
    symlink($directory.'/retained', $directory.'/dependency');
    conformanceTestRemove($directory.'/dependency');
    expect(is_link($directory.'/dependency'))->toBeFalse()
        ->and(file_get_contents($directory.'/retained/source.txt'))->toBe('retained dependency');
});

test('production proof collector preserves multiline diagnostics from executed detector inputs', function (): void {
    $directory = conformanceTestCollectorWorkspace();
    $proof = 'tests/Arch/DocumentationBoundaryTest.php::documentation boundary rejects multiline core and sibling Internal grouped imports at their source line';
    $registry = conformanceReadJson($directory.'/'.CONFORMANCE_REGISTRY);
    $registry['invariants'][0]['proof']['negative'] = [$proof];
    $registry['digest'] = conformanceRegistryDigest($registry);
    file_put_contents($directory.'/'.CONFORMANCE_REGISTRY, json_encode($registry, JSON_THROW_ON_ERROR));
    conformanceTestCommit($directory);
    [$exit, $result] = conformanceProofCollection($directory, $registry, [$proof], 'artifacts/architecture/multiline');
    expect($exit)->toBe(0)->and($result['failures'])->toBe([])->and($result['receipts'])->toHaveCount(1);
    $run = json_decode(conformanceArtifact($directory, $result['receipts'][0]['raw']), true, flags: JSON_THROW_ON_ERROR);
    $control = conformanceReadJson($directory.'/'.CONFORMANCE_PROOF_CONTROLS)['cases'][$proof];
    expect($run['diagnostic'])->toBe($control['diagnostic'])->toContain("\n")
        ->and(str_contains(conformanceArtifact($directory, $run['output']), $run['diagnostic']))->toBeFalse()
        ->and($run['assertions'])->toBe(count($control['assertions']))
        ->and(conformanceProofFindings($result['receipts'][0], $registry['invariants'][0], $directory))->toBe([]);
});

test('proof producer refuses missing observations extra observations and an unbound detector version', function (): void {
    $proof = 'tests/Arch/DocumentationBoundaryTest.php::documentation boundary accepts classified API SPI and package owned examples';
    $valid = ['findings' => [], 'outcome' => 'accepted', 'diagnostic' => ''];
    foreach ([
        ['documentation-boundary/v1', ['outcome' => 'accepted', 'diagnostic' => '']],
        ['documentation-boundary/v1', [...$valid, 'invented' => true]],
        ['invented/v1', $valid],
    ] as [$version, $observations]) {
        expect(fn () => ConformanceProofControl::verify($proof, $version, $observations))
            ->toThrow(RuntimeException::class, 'Unbound detector observations');
    }
});

test('proof producer does not label a successful invalid input as a rejection', function (): void {
    $proof = 'tests/Unit/Operations/UnconditionalPersistTest.php::rejects a sole foreign Persist despite valid owner authorization';
    expect(fn () => ConformanceProofControl::rejections($proof, 'unconditional-persist/v1',
        ['foreign' => static fn (): int => 42]))->toThrow(ExpectationFailedException::class);
});

test('runtime applicability never converts a required skip or an unexecuted server case into a pass', function (): void {
    $directory = conformanceTestWorkspace();
    $proof = 'tests/Unit/ExampleTest.php::server lock';
    $rule = ['proof' => $proof, 'engines' => ['pgsql', 'mysql'], 'skip_messages' => ['server row locks required'], 'reason' => 'SQLite cannot supply row locks.'];
    $xml = '<testsuite><testcase name="server lock" file="tests/Unit/ExampleTest.php" class="ExampleTest" assertions="0"><skipped/></testcase></testsuite>';
    $raw = conformanceTestArtifact($directory, 'runtime-scope.xml', $xml);
    expect(conformanceJUnitCases($directory, [$raw]))->toBeNull();
    $cases = conformanceJUnitCases($directory, [$raw], [$rule]);
    expect($cases)->toHaveCount(1)->and($cases[0]['skipped'])->toBe('');
    $without = conformanceRuntimeCoverageFindings([['database' => 'sqlite', 'cases' => $cases]]);
    expect(array_column($without, 0))->toBe(['APPLICABLE_CASE_NOT_PROVEN']);
    $passing = $cases[0];
    unset($passing['skipped'], $passing['applicability']);
    $passing['assertions'] = 7;
    $with = conformanceRuntimeCoverageFindings([['database' => 'sqlite', 'cases' => $cases], ['database' => 'pgsql', 'cases' => [$passing]]]);
    expect($with)->toBe([]);
    $unknown = str_replace('server lock', 'unknown skip', $xml);
    expect(conformanceJUnitCases($directory, [conformanceTestArtifact($directory, 'unknown-scope.xml', $unknown)], [$rule]))->toBeNull();
    file_put_contents($directory.'/tests/Fixtures/Architecture/runtime-applicability.json', json_encode(['schema' => 'chatom-runtime-applicability/v1', 'cases' => [$rule]], JSON_THROW_ON_ERROR));
    expect(conformanceRuntimeSkipScope($directory, 'pgsql'))->toBe([])
        ->and(conformanceJUnitCases($directory, [$raw], conformanceRuntimeSkipScope($directory, 'pgsql')))->toBeNull();
    ConformanceProofControl::verify('tests/Arch/ConformanceCorrectionEvidenceTest.php::runtime applicability never converts a required skip or an unexecuted server case into a pass', 'runtime-applicability/v1', ['missing_counterpart' => array_column($without, 0), 'real_counterpart' => $with, 'outcome' => 'rejected', 'diagnostic' => 'APPLICABLE_CASE_NOT_PROVEN']);
});

test('whole-suite receipts permit execution options while preserving every scope selector', function (): void {
    expect(conformanceNormalizeCheckCommand('/usr/bin/php8.4 -d memory_limit=1G vendor/bin/pest --parallel --processes=4 --colors=never --log-junit=artifacts/architecture/run.xml'))->toBe('php vendor/bin/pest')
        ->and(conformanceNormalizeCheckCommand('php vendor/bin/pest --parallel --passthru-php="\'-d\' \'memory_limit=1G\'"'))->toBe('php vendor/bin/pest')
        ->and(conformanceNormalizeCheckCommand('php vendor/bin/phpstan analyse --memory-limit=1G --error-format=json --no-progress'))->toBe('php vendor/bin/phpstan analyse --error-format=json --no-progress');
    foreach (['--filter=one', '--group=unit', '--testsuite=Unit', '--configuration=other.xml', 'tests/Unit/OneTest.php'] as $selector) {
        expect(conformanceNormalizeCheckCommand('php vendor/bin/pest --parallel '.$selector))->toBe('php vendor/bin/pest '.$selector);
    }
    expect(conformanceNormalizeCheckCommand('php -d auto_prepend_file=other.php vendor/bin/pest'))->toBe('php -d auto_prepend_file=other.php vendor/bin/pest')
        ->and(conformanceNormalizeCheckCommand('php vendor/bin/pest --passthru-php="\'-d\' \'auto_prepend_file=other.php\'"'))->toBe('php vendor/bin/pest --passthru-php="\'-d\' \'auto_prepend_file=other.php\'"');
});

test('whole-suite file coverage distinguishes helper classes and executable tests without excluding fixture directories', function (): void {
    $directory = conformanceTestCollectorWorkspace();
    file_put_contents($directory.'/phpunit.xml', '<phpunit><testsuites><testsuite name="all"><directory>tests</directory></testsuite></testsuites></phpunit>');
    file_put_contents($directory.'/tests/Fixtures/HelperTest.php', '<?php final class HelperTest { public function handle(): void {} } // it("not a test", fn () => null);');
    file_put_contents($directory.'/tests/Fixtures/RealTest.php', '<?php it("is executable", fn () => expect(true)->toBeTrue());');
    file_put_contents($directory.'/tests/NativeTest.php', '<?php final class NativeTest extends TestCase { public function testSomething(): void {} }');
    file_put_contents($directory.'/tests/AttributeTest.php', '<?php final class AttributeTest extends TestCase { #[Test] public function something(): void {} }');
    $files = conformanceSuiteFiles($directory, 'phpunit.xml');
    sort($files);
    expect($files)->toBe(['tests/Arch/DocumentationBoundaryTest.php', 'tests/AttributeTest.php', 'tests/Feature/ExampleTest.php', 'tests/Fixtures/RealTest.php', 'tests/NativeTest.php', 'tests/Unit/ExampleTest.php']);
});

test('native PHPUnit TestDox labels require discovery bindings for their actual file method and datasets', function (): void {
    $directory = conformanceTestCollectorWorkspace();
    $proof = 'tests/Arch/NativePhpunitProofTest.php::test_rejects_an_unpublished_reference';
    $source = <<<'SOURCE'
<?php
require_once __DIR__.'/../../scripts/architecture-conformance.php';
require_once __DIR__.'/Support/ConformanceProofControl.php';
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
final class NativePhpunitProofTest extends TestCase
{
    public static function invalidReferences(): array
    {
        return ['first' => ['ImaginaryOne'], 'second' => ['ImaginaryTwo']];
    }
    #[DataProvider('invalidReferences')]
    public function test_rejects_an_unpublished_reference(string $class): void
    {
        $findings = conformanceDocumentationBoundary('`Chatom\\Events\\'.$class.'`', 'guide.md', []);
        self::assertSame(['DOC_UNCLASSIFIED_TYPE guide.md:1 Chatom\\Events\\'.$class], $findings);
        ConformanceProofControl::verify('tests/Arch/NativePhpunitProofTest.php::test_rejects_an_unpublished_reference', 'native-phpunit/v1', ['findings' => $findings, 'outcome' => 'rejected', 'diagnostic' => 'DOC_UNCLASSIFIED_TYPE'], $this->dataName());
    }
}
SOURCE;
    file_put_contents($directory.'/tests/Arch/NativePhpunitProofTest.php', $source);
    $controls = conformanceReadJson($directory.'/'.CONFORMANCE_PROOF_CONTROLS);
    $assertions = [];
    foreach (['first' => 'ImaginaryOne', 'second' => 'ImaginaryTwo'] as $dataset => $class) {
        $assertions[$dataset] = ['findings' => ['DOC_UNCLASSIFIED_TYPE guide.md:1 Chatom\\Events\\'.$class], 'outcome' => 'rejected', 'diagnostic' => 'DOC_UNCLASSIFIED_TYPE'];
    }
    $controls['cases'][$proof] = ['kind' => 'negative', 'detector_version' => 'native-phpunit/v1', 'input' => ['datasets' => ['first', 'second']], 'outcome' => 'rejected', 'diagnostic' => 'DOC_UNCLASSIFIED_TYPE', 'assertions' => $assertions];
    file_put_contents($directory.'/'.CONFORMANCE_PROOF_CONTROLS, json_encode($controls, JSON_THROW_ON_ERROR));
    $registry = conformanceReadJson($directory.'/'.CONFORMANCE_REGISTRY);
    foreach ($registry['invariants'] as &$row) {
        if ($row['id'] === 'T02') {
            $row['proof']['negative'] = [$proof];
        }
    }
    unset($row);
    $registry = conformanceTestSeal($registry);
    file_put_contents($directory.'/'.CONFORMANCE_REGISTRY, json_encode($registry, JSON_THROW_ON_ERROR));
    conformanceTestCommit($directory);
    [$exit, $result] = conformanceProofCollection($directory, $registry, [$proof], 'artifacts/architecture/native-phpunit');
    expect($exit)->toBe(0, json_encode($result['failures']))->and($result['receipts'])->toHaveCount(1);
    $receipt = $result['receipts'][0];
    $run = json_decode(conformanceArtifact($directory, $receipt['raw']), true, flags: JSON_THROW_ON_ERROR);
    expect(conformanceJUnitCases($directory, $run['reports']))->toBeNull();
    $cases = conformanceJUnitCases($directory, $run['reports'], [], [$run['test_inventory']]);
    expect($cases)->toHaveCount(2)
        ->and(array_unique(array_column($cases, 'file')))->toBe(['tests/Arch/NativePhpunitProofTest.php'])
        ->and(array_column($cases, 'runner_id'))->toEqualCanonicalizing(['NativePhpunitProofTest::test_rejects_an_unpublished_reference#first', 'NativePhpunitProofTest::test_rejects_an_unpublished_reference#second'])
        ->and(conformanceProofFindings($receipt, array_column($registry['invariants'], null, 'id')['T02'], $directory))->toBe([]);
});

test('accepted native phase history preserves original verdicts sources and owner exceptions', function (): void {
    $root = conformanceTestWorkspace();
    $source = trim((string) shell_exec('git -C '.escapeshellarg($root).' rev-parse HEAD'));
    $identity = ['provider' => 'claude-code', 'model' => 'claude-sonnet-5-5', 'effort' => 'high', 'session' => 'historical-review'];
    $raw = ['$schema' => 'urn:swissknifeman:task:plan:phase-review:v1', 'gate' => 'P1.5', 'reviewer' => $identity,
        'reviewed_sha' => $source, 'accepted_sha' => $source, 'round' => 1, 'correction_cycles' => 2,
        'verdict' => 'changes_requested', 'open' => ['major' => 0, 'blocker' => 0], 'acceptance' => ['status' => 'corrected_after'],
        'findings' => [['severity' => 'Major', 'status' => 'corrected_after']]];
    $assets = [
        'raw_model_review' => conformanceTestArtifact($root, 'original-review.txt', 'changes requested: the original finding'),
        'owner_authorization' => conformanceTestArtifact($root, 'original-owner.txt', 'One additional historical correction, no new model review.'),
        'native_acceptance' => conformanceTestArtifact($root, 'original-acceptance.json', json_encode([
            'accepted_sha' => $source, 'reviewed_sha' => $source, 'review_count' => 1, 'phase_correction_packages' => 2,
            'phase_correction_max' => 2, 'checks' => ['V1' => 0, 'V2' => 0],
        ], JSON_THROW_ON_ERROR)),
    ];
    $phase = ['source_sha' => $source, 'accepted_sha' => $source, 'acceptance' => 'corrected_after',
        'raw' => conformanceTestArtifact($root, 'original-record.json', json_encode($raw, JSON_THROW_ON_ERROR)), 'assets' => $assets];
    $expected = ['reviewed_sha' => $source, 'accepted_sha' => $source, 'record_sha256' => $phase['raw']['sha256'],
        'raw_verdict' => 'changes_requested', 'reviewer' => $identity, 'correction_cycles' => 2,
        'assets' => array_map(static fn (array $asset): string => $asset['sha256'], $assets)];

    if (! is_dir($root.'/tests/Fixtures/Architecture')) {
        mkdir($root.'/tests/Fixtures/Architecture', 0777, true);
    }
    file_put_contents($root.'/tests/Fixtures/Architecture/historical-phase-reviews.json', json_encode(['phases' => ['P1.5' => $expected]], JSON_THROW_ON_ERROR));
    expect(conformanceHistoricalPhaseFindings($phase, $raw, $root, 'P1.5', $source))->toBe([]);
    $wrong = $phase;
    $wrong['source_sha'] = str_repeat('a', 40);
    expect(conformanceHistoricalPhaseFindings($wrong, $raw, $root, 'P1.5', $source))->not->toBe([]);
    $wrong = $phase;
    unset($wrong['assets']['owner_authorization']);
    expect(conformanceHistoricalPhaseFindings($wrong, $raw, $root, 'P1.5', $source))->not->toBe([]);
    $raw['verdict'] = 'approved';
    expect(conformanceHistoricalPhaseFindings($phase, $raw, $root, 'P1.5', $source))->not->toBe([])
        ->and(conformanceHistoricalPhaseFindings($phase, $raw, $root, 'P6.4', $source))->not->toBe([]);
});

test('native completed lifecycle provenance rejects unfinished records and substituted identity', function (): void {
    $directory = conformanceTestWorkspace();
    $identity = ['provider' => 'codex', 'model' => 'gpt-6.1-sol', 'effort' => 'xhigh', 'session' => 'retained-native-session'];
    $record = ['$schema' => 'urn:swissknifeman:task:plan:item:v1', 'id' => 'P1.1', 'status' => 'done', 'result' => ['started_at' => '2026-10-25T10:00:00Z', 'finished_at' => '2026-10-25T10:10:00Z', 'executor' => $identity]];
    $session = [...$identity, 'items' => ['P1.1'], 'native' => conformanceTestArtifact($directory, 'completed-native.json', json_encode($record, JSON_THROW_ON_ERROR))];
    expect(conformanceNativeSession($directory, $session))->toBeTrue();
    $session['effort'] = 'high';
    expect(conformanceNativeSession($directory, $session))->toBeFalse();
    $session['effort'] = 'xhigh';
    $record['status'] = 'in_progress';
    $session['native'] = conformanceTestArtifact($directory, 'unfinished-native.json', json_encode($record, JSON_THROW_ON_ERROR));
    expect(conformanceNativeSession($directory, $session))->toBeFalse();
});

test('own-package native inventories retain directory identity without rewriting their XML', function (): void {
    $root = conformanceTestWorkspace();
    $reports = $inventories = [];
    foreach (['alpha', 'beta'] as $package) {
        $scope = 'packages/'.$package;
        mkdir($root.'/'.$scope.'/tests', 0777, true);
        file_put_contents($root.'/'.$scope.'/phpunit.xml', '<phpunit/>');
        $file = $root.'/'.$scope.'/tests/BootTest.php';
        file_put_contents($file, '<?php');
        $inventory = '<testSuite><testClass name="Tests\\BootTest" file="'.$file.'"><testMethod id="Tests\\BootTest::testBoot" name="testBoot"/></testClass></testSuite>';
        $junit = '<testsuite><testcase class="Tests\\BootTest" name="Boot" file="Boot (Tests\\BootTest)" assertions="1"/></testsuite>';
        $inventories[] = [...conformanceTestArtifact($root, $package.'-discovery.xml', $inventory), 'working_directory' => $scope];
        $reports[] = [...conformanceTestArtifact($root, $package.'-junit.xml', $junit), 'working_directory' => $scope];
    }
    $cases = conformanceJUnitCases($root, $reports, [], $inventories);
    expect(array_column($cases, 'file'))->toBe(['packages/alpha/tests/BootTest.php', 'packages/beta/tests/BootTest.php'])
        ->and(array_unique(array_column($cases, 'runner_id')))->toHaveCount(2);
    $inventories[0]['working_directory'] = 'packages/beta';
    expect(conformanceJUnitCases($root, $reports, [], $inventories))->toBeNull();
});
