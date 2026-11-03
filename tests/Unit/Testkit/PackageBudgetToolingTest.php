<?php

declare(strict_types=1);
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Illuminate\Filesystem\Filesystem;

require_once dirname(__DIR__, 3).'/scripts/measure-package-budgets.php';

function toolingBudgetBase(): array
{
    return ['source_tree' => 'immutable-base', 'profiles' => array_combine(['core-only', 'forum'], array_map(static fn ($profile): array => ['profile' => $profile, 'packages' => $profile === 'forum' ? ['core', 'forum'] : ['core'], 'deterministic' => ['bytes' => 27, 'files' => 3, 'routes' => ['owner.route'], 'providers' => ['OwnerProvider'], 'contributions' => ['owner' => 1]]], ['core-only', 'forum']))];
}

it('rejects each increased count or changed semantic set and accepts only the named reviewed source pair', function (string $axis, mixed $value): void {
    $base = toolingBudgetBase();
    $candidate = $base;
    $candidate['source_tree'] = 'candidate';
    $candidate['profiles']['forum']['deterministic'][$axis] = $value;
    expect(packageBudgetCompare($base, $candidate, []))->toBe(['forum: unreviewed delta '.$axis]);
    $change = ['base' => 'immutable-base', 'candidate' => 'candidate', 'profile' => 'forum', 'axis' => $axis, 'before' => $base['profiles']['forum']['deterministic'][$axis], 'after' => $value, 'rationale' => 'A concrete new Forum contribution.', 'review_evidence' => 'reviewed-source-pair-receipt'];
    expect(packageBudgetCompare($base, $candidate, [$change]))->toBe([]);
    foreach (['base', 'candidate', 'profile', 'axis', 'review_evidence'] as $field) {
        $wrong = $change;
        $wrong[$field] = $field === 'review_evidence' ? '' : 'unrelated';
        expect(packageBudgetCompare($base, $candidate, [$wrong]))->not->toBeEmpty();
    }
})->with([['bytes', 28], ['files', 4], ['routes', ['owner.route', 'extra.route']], ['providers', ['OwnerProvider', 'ExtraProvider']], ['contributions', ['owner' => 2]]]);

it('normalizes only known absolute prefixes and key order while retaining owners types values and list order', function (): void {
    $a = ['owner' => 'forum', 'path' => '/first/packages/forum/routes/api.php', 'values' => ['b' => 2, 'a' => 1]];
    $b = ['values' => ['a' => 1, 'b' => 2], 'path' => '/second/packages/forum/routes/api.php', 'owner' => 'forum'];
    $canonical = packageBudgetJson(packageBudgetCanonical($a, ['/first/packages/forum' => '@forum']));
    expect(packageBudgetJson(packageBudgetCanonical($b, ['/second/packages/forum' => '@forum'])))->toBe($canonical);
    $b['owner'] = 'other';
    expect(packageBudgetJson(packageBudgetCanonical($b, ['/second/packages/forum' => '@forum'])))->not->toBe($canonical)
        ->and(packageBudgetJson([2, 1]))->not->toBe(packageBudgetJson([1, 2]));
});

it('rejects fabricated source archive digests extra bytes and swapped profiles', function (): void {
    $directory = sys_get_temp_dir().'/chatom-budget-'.bin2hex(random_bytes(6));
    mkdir($directory);
    $path = $directory.'/probe.zip';

    try {
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('real.php', '<?php return 1;');
        $zip->close();
        $sources = ['core' => 'real-source'];
        $receipt = ['source_tree' => hash('sha256', packageBudgetJson($sources)), 'package_sources' => $sources, 'artifacts' => ['probe.zip' => packageBudgetArchive($path)]];
        expect(packageBudgetVerifyArtifacts($receipt, $directory, $sources))->toBe([]);
        $bad = $receipt;
        $bad['source_tree'] = str_repeat('0', 64);
        expect(packageBudgetVerifyArtifacts($bad, $directory, $sources))->toContain('source digest mismatch');
        $bad = $receipt;
        $bad['artifacts']['probe.zip']['sha256'] = str_repeat('0', 64);
        expect(packageBudgetVerifyArtifacts($bad, $directory, $sources))->not->toBeEmpty();
        $zip->open($path);
        $zip->addFromString('extra.php', 'extra bytes');
        $zip->close();
        expect(packageBudgetVerifyArtifacts($receipt, $directory, $sources))->not->toBeEmpty();
        $base = toolingBudgetBase();
        $bad = $base;
        $bad['profiles']['core-only'] = $base['profiles']['forum'];
        expect(packageBudgetCompare($base, $bad, []))->toContain('core-only: profile identity mismatch');
        $base['artifacts'] = ['probe.zip' => ['sha256' => 'immutable-archive']];
        $bad = $base;
        $bad['artifacts']['probe.zip']['sha256'] = 'different-bytes-same-source';
        expect(packageBudgetCompare($base, $bad, []))->toContain('same source tree produced different archive: probe.zip');
    } finally {
        unlink($path);
        rmdir($directory);
    }
});

it('keeps boot and memory observational and marks missing noisy or mismatched pairs inconclusive', function (): void {
    $proofObservations = [];
    $sample = ['host' => 'same-host', 'php' => '8.4', 'dependencies' => 'same-lock', 'cache' => 'cold', 'profile' => 'forum', 'repeats' => 3, 'boot_ms' => [10, 10.1, 10.2], 'memory_bytes' => [1000, 1000, 1000]];
    expect($proofObservations['identical-pair'] = packageBudgetObservation($sample, $sample))->toHaveKey('verdict', 'OBSERVED')
        ->and($proofObservations['missing-base'] = packageBudgetObservation(null, $sample))->toHaveKey('verdict', 'INCONCLUSIVE');
    foreach (['host', 'php', 'dependencies', 'cache', 'profile', 'repeats'] as $field) {
        $bad = $sample;
        $bad[$field] = 'different';
        expect($proofObservations['mismatched-'.$field] = packageBudgetObservation($sample, $bad))->toHaveKey('verdict', 'INCONCLUSIVE');
    }
    $bad = $sample;
    $bad['boot_ms'] = [1, 10, 100];
    expect($proofObservations['noisy-boot'] = packageBudgetObservation($sample, $bad))->toHaveKey('verdict', 'INCONCLUSIVE');
    $slow = $sample;
    $slow['boot_ms'] = [1000, 1001, 1002];
    expect($proofObservations['slow-boot'] = packageBudgetObservation($sample, $slow))->toHaveKey('verdict', 'OBSERVED');
    $verdicts = array_column($proofObservations, 'verdict');
    ConformanceProofControl::verify('tests/Unit/Testkit/PackageBudgetToolingTest.php::keeps boot and memory observational and marks missing noisy or mismatched pairs inconclusive', 'package-budget-observation/v1', [...$proofObservations,
        'outcome' => in_array('INCONCLUSIVE', $verdicts, true) ? 'rejected' : 'accepted',
        'diagnostic' => implode("\n", array_unique($verdicts)),
    ], $this->dataName() === '' ? null : $this->dataName());
});

$forumPairProof = function (string $mutation): void {
    $proof = 'tests/Unit/Testkit/PackageBudgetToolingTest.php::'.($mutation === 'valid' ? 'binds bounded Forum observations to real raw samples and rejects missing stale or unsuccessful proof' : 'rejects missing stale or unsuccessful bounded Forum samples');
    $directory = dirname(__DIR__, 3).'/var/quality/forum-pair-control-'.bin2hex(random_bytes(6));
    mkdir($directory, 0755, true);
    $shas = ['base' => str_repeat('a', 40), 'candidate' => str_repeat('b', 40)];
    $ids = array_map(static fn ($i) => 'event-'.$i, range(1, 12));
    $sample = ['assertions' => 16, 'reads' => [1 => array_fill(0, 3, ['latency_ms' => 1.2, 'queries' => 8]), 4 => array_fill(0, 3, ['latency_ms' => 1.4, 'queries' => 8])],
        'rerank' => ['ms' => 2.5, 'before' => 4, 'after' => 0],
        'delivery' => ['drain_ms' => 5.0, 'creation_to_drain_ms' => 30.0, 'before' => 12, 'after' => 0, 'processed' => 12, 'event_ids' => $ids, 'delivered_ids' => $ids]];
    $bundle = ['schema' => 'chatom.forum-paired/v1', 'sources' => array_map(static fn ($sha) => ['source_sha' => $sha], $shas), 'receipts' => []];

    try {
        foreach (['base', 'candidate', 'candidate', 'base', 'base', 'candidate'] as $i => $side) {
            $raw = ['source_sha' => $shas[$side], 'sample' => $sample];

            if ($mutation === 'query regression' && $side === 'candidate') {
                $raw['sample']['reads'][4][0]['queries'] = 9;
            }

            if ($i === 0) {
                switch ($mutation) {
                    case 'observed SHA': $raw['source_sha'] = $shas['candidate'];

                        break;
                    case 'dirty rerank': $raw['sample']['rerank']['after'] = 1;

                        break;
                    case 'backlog': $raw['sample']['delivery']['after'] = 1;

                        break;
                    case 'identity': $raw['sample']['delivery']['delivered_ids'][0] = 'another-event';

                        break;
                    case 'empty assertions': $raw['sample']['assertions'] = 0;

                        break;
                    case 'missing timing': unset($raw['sample']['delivery']['drain_ms']);

                        break;
                    case 'missing reads': $raw['sample']['reads'][4] = [];

                        break;
                }
            }
            $path = $i.'.json';
            $content = json_encode($raw, JSON_THROW_ON_ERROR);
            file_put_contents($directory.'/'.$path, $content);
            file_put_contents($directory.'/'.$i.'.stderr', '');
            $bundle['receipts'][] = ['side' => $side, 'source_sha' => $shas[$side], 'exit' => 0, 'skips' => 0,
                'output' => ['path' => $path, 'sha256' => hash('sha256', $content)],
                'stderr' => ['path' => $i.'.stderr', 'sha256' => hash('sha256', '')]];
        }

        if ($mutation === 'required skip') {
            $bundle['receipts'][0]['skips'] = 1;
        } elseif ($mutation === 'runner failure') {
            $bundle['receipts'][0]['exit'] = 2;
        } elseif ($mutation === 'missing pair') {
            array_pop($bundle['receipts']);
        } elseif ($mutation === 'changed raw') {
            file_put_contents($directory.'/0.json', '{}');
        }
        $bundle['digest'] = hash('sha256', packageBudgetJson($bundle));

        if ($mutation === 'digest') {
            $bundle['digest'] = str_repeat('0', 64);
        }

        if ($mutation === 'valid') {
            expect(packageBudgetForumPair($bundle, $directory))->toBe([]);
        } else {
            expect(packageBudgetForumPair($bundle, $directory))->not->toBeEmpty();
        }
        ConformanceProofControl::verify($proof, 'forum-budget-proof/v1', ['findings' => packageBudgetForumPair($bundle, $directory), 'outcome' => $mutation === 'valid' ? 'accepted' : 'rejected', 'diagnostic' => implode("\n", packageBudgetForumPair($bundle, $directory))], $this->dataName());
    } finally {
        (new Filesystem)->deleteDirectory($directory);
    }
};

it('binds bounded Forum observations to real raw samples and rejects missing stale or unsuccessful proof', $forumPairProof)->with(['valid']);
it('rejects missing stale or unsuccessful bounded Forum samples', $forumPairProof)->with(['observed SHA', 'dirty rerank', 'backlog', 'identity', 'empty assertions', 'missing timing', 'missing reads', 'required skip', 'runner failure', 'missing pair', 'changed raw', 'digest', 'query regression']);

$forumTimingProof = function (string $mutation): void {
    $proof = 'tests/Unit/Testkit/PackageBudgetToolingTest.php::'.($mutation === 'valid' ? 'requires calibrated seven-pair Forum timing evidence and rejects regressions without relaxing five percent' : 'rejects uncalibrated noisy or regressed Forum timing evidence without relaxing five percent');
    $directory = dirname(__DIR__, 3).'/var/quality/forum-timing-control-'.bin2hex(random_bytes(6));
    $fixture = static function (string $mode) use ($directory, $mutation): array {
        $path = $directory.'/'.$mode;
        mkdir($path, 0755, true);
        $source = ['source_sha' => str_repeat('a', 40), 'archive_sha256' => str_repeat('c', 64)];
        $bundle = ['schema' => 'chatom.forum-paired/v2', 'mode' => $mode,
            'sources' => ['base' => $source, 'candidate' => $source],
            'environment' => ['php' => PHP_VERSION, 'database' => 'isolated SQLite :memory:'],
            'harness' => ['probe_sha256' => str_repeat('d', 64)],
            'protocol' => ['order' => packageBudgetForumOrder(7), 'timing_threshold' => 0.05, 'topics' => 4,
                'read_limits' => [1, 4], 'reads_per_limit' => 3, 'rerank_chunk' => 2, 'relay_limit' => 12, 'sleep' => 0], 'receipts' => []];

        if ($mode === 'qualification') {
            $bundle['sources']['candidate']['source_sha'] = str_repeat('b', 40);
        }
        $ids = array_map(static fn ($i) => 'event-'.$i, range(1, 12));
        foreach ($bundle['protocol']['order'] as $i => $side) {
            $scale = 1.0;

            if ($side === 'candidate' && ($mutation === 'regression' && $mode === 'qualification'
                || $mutation === 'failed calibration' && $mode === 'calibration')) {
                $scale = 1.06;
            }

            if ($mutation === 'reverse calibration' && $side === 'candidate' && $mode === 'calibration') {
                $scale = 0.94;
            }

            if ($mutation === 'noise' && $side === 'candidate' && $mode === 'qualification') {
                $scale = [0.7, 0.8, 0.9, 1.0, 1.1, 1.2, 1.3][intdiv($i, 2)];
            }
            $sample = ['assertions' => 19, 'reads' => [1 => array_fill(0, 3, ['latency_ms' => $scale, 'queries' => 8]),
                4 => array_fill(0, 3, ['latency_ms' => $scale, 'queries' => 8])],
                'rerank' => ['ms' => 2 * $scale, 'before' => 4, 'after' => 0],
                'delivery' => ['drain_ms' => 4 * $scale, 'creation_to_drain_ms' => 10 * $scale, 'before' => 12,
                    'after' => 0, 'processed' => 12, 'event_ids' => $ids, 'delivered_ids' => $ids]];
            $content = json_encode(['source_sha' => $bundle['sources'][$side]['source_sha'], 'sample' => $sample], JSON_THROW_ON_ERROR);
            file_put_contents($path.'/'.$i.'.json', $content);
            file_put_contents($path.'/'.$i.'.stderr', '');
            $bundle['receipts'][] = ['side' => $side, 'source_sha' => $bundle['sources'][$side]['source_sha'], 'exit' => 0, 'skips' => 0,
                'output' => ['path' => $i.'.json', 'sha256' => hash('sha256', $content)],
                'stderr' => ['path' => $i.'.stderr', 'sha256' => hash('sha256', '')]];
        }

        return $bundle;
    };
    $write = static function (array $bundle, string $path): array {
        $bundle['digest'] = hash('sha256', packageBudgetJson($bundle));
        file_put_contents($path, json_encode($bundle, JSON_THROW_ON_ERROR));

        return $bundle;
    };

    try {
        $calibration = $fixture('calibration');
        $calibrationPath = $directory.'/calibration/bundle.json';
        $calibration = $write($calibration, $calibrationPath);
        $bundle = $fixture('qualification');
        $bundle['calibration'] = ['sha256' => hash_file('sha256', $calibrationPath), 'digest' => $calibration['digest']];
        switch ($mutation) {
            case 'threshold': $bundle['protocol']['timing_threshold'] = 0.20;

                break;
            case 'short series': array_pop($bundle['receipts']);

                break;
            case 'environment': $bundle['environment']['database'] = 'another host';

                break;
            case 'harness': $bundle['harness']['probe_sha256'] = str_repeat('e', 64);

                break;
            case 'base source': $bundle['sources']['base']['archive_sha256'] = str_repeat('f', 64);

                break;
            case 'calibration hash': $bundle['calibration']['sha256'] = str_repeat('0', 64);

                break;
            case 'required skip': $bundle['receipts'][0]['skips'] = 1;

                break;
        }
        $bundle = $write($bundle, $directory.'/qualification/bundle.json');
        $result = packageBudgetForumTiming($bundle, $directory.'/qualification', $mutation === 'missing calibration' ? null : $calibrationPath);

        if ($mutation === 'valid') {
            expect($result['exit'])->toBe(0)->and(array_column($result['metrics'], 'status'))->toBe(array_fill(0, 4, 'PASS'));
        } elseif ($mutation === 'regression') {
            expect($result['exit'])->toBe(1)->and(array_column($result['metrics'], 'status'))->toBe(array_fill(0, 4, 'FAIL'));
        } elseif ($mutation === 'noise') {
            expect($result['exit'])->toBe(78)->and($result['status'])->toBe('INCONCLUSIVE');
        } else {
            expect($result['exit'])->toBe(1)->and($result['status'])->toBe('NOT_PROVEN')->and($result['errors'])->not->toBeEmpty();
        }
        ConformanceProofControl::verify($proof, 'forum-budget-proof/v1', ['exit' => $result['exit'], 'status' => $result['status'] ?? null, 'metric_statuses' => array_column($result['metrics'] ?? [], 'status'), 'errors' => $result['errors'] ?? [], 'outcome' => $mutation === 'valid' ? 'accepted' : 'rejected', 'diagnostic' => $mutation === 'valid' ? '' : ($result['status'] ?? implode("\n", array_column($result['metrics'] ?? [], 'status')))], $this->dataName());
    } finally {
        (new Filesystem)->deleteDirectory($directory);
    }
};

it('requires calibrated seven-pair Forum timing evidence and rejects regressions without relaxing five percent', $forumTimingProof)->with(['valid']);
it('rejects uncalibrated noisy or regressed Forum timing evidence without relaxing five percent', $forumTimingProof)->with(['regression', 'noise', 'threshold', 'short series', 'environment', 'harness', 'base source',
    'calibration hash', 'required skip', 'missing calibration', 'failed calibration', 'reverse calibration']);

it('rejects substituted npm identities incomplete exports and changed build bytes', function (string $mutation): void {
    $directory = dirname(__DIR__, 3).'/var/budget-npm-'.bin2hex(random_bytes(6));
    mkdir($directory.'/dist/core', 0755, true);
    $manifest = ['name' => '@axiomasoft/chatom', 'version' => '1.0.0', 'exports' => ['.' => './dist/core/index.js']];
    file_put_contents($directory.'/package.json', json_encode($manifest));
    file_put_contents($directory.'/dist/core/index.js', 'export const candidate = true;');
    $archive = new PharData($directory.'/candidate.tar');
    $archive['package/package.json'] = json_encode($manifest);
    $archive['package/dist/core/index.js'] = 'export const candidate = true;';

    if ($mutation === 'identity') {
        $manifest['name'] = 'unrelated';
        $archive['package/package.json'] = json_encode($manifest);
    } elseif ($mutation === 'version') {
        $manifest['version'] = '0.0.1';
        $archive['package/package.json'] = json_encode($manifest);
    } elseif ($mutation === 'missing export') {
        unset($archive['package/dist/core/index.js']);
    } elseif ($mutation === 'stale build') {
        $archive['package/dist/core/index.js'] = 'export const candidate = false;';
    } elseif ($mutation === 'extra file') {
        $archive['package/unrelated.js'] = 'extra';
    }
    unset($archive);
    file_put_contents($directory.'/candidate.tar.gz', gzencode((string) file_get_contents($directory.'/candidate.tar')));

    try {
        if ($mutation === 'valid') {
            expect(packageBudgetNpmArtifact($directory.'/candidate.tar.gz', $directory)['files'])->toBe(2);
        } else {
            expect(fn () => packageBudgetNpmArtifact($directory.'/candidate.tar.gz', $directory))->toThrow(RuntimeException::class);
        }
    } finally {
        unset($archive);
        (new Filesystem)->deleteDirectory($directory);
    }
})->with(['valid', 'identity', 'version', 'missing export', 'stale build', 'extra file']);

it('removes a previously extracted provider when the next archive omits it', function (): void {
    $directory = dirname(__DIR__, 3).'/var/budget-extract-'.bin2hex(random_bytes(6));
    mkdir($directory, 0755, true);
    $zip = new ZipArchive;
    $zip->open($directory.'/first.zip', ZipArchive::CREATE);
    $zip->addFromString('src/ChatomServiceProvider.php', '<?php // previous provider');
    $zip->addFromString('composer.json', '{}');
    $zip->close();
    $zip->open($directory.'/first.zip');
    packageBudgetExtract($zip, $directory.'/installed/core');
    $zip->close();
    expect(is_file($directory.'/installed/core/src/ChatomServiceProvider.php'))->toBeTrue();
    $zip->open($directory.'/second.zip', ZipArchive::CREATE);
    $zip->addFromString('composer.json', '{}');
    $zip->close();

    try {
        $zip->open($directory.'/second.zip');
        packageBudgetExtract($zip, $directory.'/installed/core');
        $zip->close();
        expect(is_file($directory.'/installed/core/src/ChatomServiceProvider.php'))->toBeFalse();
        $zip->open($directory.'/second.zip');
        packageBudgetExtract($zip, $directory.'/clean/core');
        $zip->close();
        expect(is_file($directory.'/clean/core/src/ChatomServiceProvider.php'))->toBeFalse()
            ->and(file_get_contents($directory.'/installed/core/composer.json'))->toBe(file_get_contents($directory.'/clean/core/composer.json'));
    } finally {
        (new Filesystem)->deleteDirectory($directory);
    }
});
