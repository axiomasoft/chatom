<?php

declare(strict_types=1);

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
    $sample = ['host' => 'same-host', 'php' => '8.4', 'dependencies' => 'same-lock', 'cache' => 'cold', 'profile' => 'forum', 'repeats' => 3, 'boot_ms' => [10, 10.1, 10.2], 'memory_bytes' => [1000, 1000, 1000]];
    expect(packageBudgetObservation($sample, $sample)['verdict'])->toBe('OBSERVED')
        ->and(packageBudgetObservation(null, $sample)['verdict'])->toBe('INCONCLUSIVE');
    foreach (['host', 'php', 'dependencies', 'cache', 'profile', 'repeats'] as $field) {
        $bad = $sample;
        $bad[$field] = 'different';
        expect(packageBudgetObservation($sample, $bad)['verdict'])->toBe('INCONCLUSIVE');
    }
    $bad = $sample;
    $bad['boot_ms'] = [1, 10, 100];
    expect(packageBudgetObservation($sample, $bad)['verdict'])->toBe('INCONCLUSIVE');
    $slow = $sample;
    $slow['boot_ms'] = [1000, 1001, 1002];
    expect(packageBudgetObservation($sample, $slow)['verdict'])->toBe('OBSERVED');
});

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
    $archive->compress(Phar::GZ);
    try {
        if ($mutation === 'valid') {
            expect(packageBudgetNpmArtifact($directory.'/candidate.tar.gz', $directory)['files'])->toBe(2);
        } else {
            expect(fn () => packageBudgetNpmArtifact($directory.'/candidate.tar.gz', $directory))->toThrow(RuntimeException::class);
        }
    } finally {
        unset($archive);
        (new Illuminate\Filesystem\Filesystem)->deleteDirectory($directory);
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
        (new Illuminate\Filesystem\Filesystem)->deleteDirectory($directory);
    }
});
