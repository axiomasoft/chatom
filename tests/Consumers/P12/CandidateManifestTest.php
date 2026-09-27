<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3).'/scripts/p12-candidate-gate.php';

test('the P12.1 candidate manifest freezes 0.5.0 for every releasable package', function (): void {
    $root = dirname(__DIR__, 3);
    $manifestFile = $root.'/plans/archive/2026.09.22-№1-CHATOM-PRODUCT-FOUNDATION/findings/P12/candidate-manifest.json';

    expect($manifestFile)->toBeFile();

    $manifest = json_decode((string) file_get_contents($manifestFile), true, 512, JSON_THROW_ON_ERROR);

    expect($manifest['schema_version'])->toBe(P12_MANIFEST_SCHEMA)
        ->and($manifest['candidate_version'])->toBe(P12_CANDIDATE_VERSION)
        ->and($manifest['version_decision']['target'])->toBe('0.5.0')
        ->and($manifest['version_decision']['published'])->toBe('none-probed-404')
        ->and($manifest['provenance']['sbom'])->toBe('absent')
        ->and($manifest['provenance']['signing'])->toBe('not-applicable');

    $names = array_column($manifest['packages'], 'name');
    expect($names)->toContain('axioma-studio/chatom')
        ->and($names)->toContain('axioma-studio/chatom-full')
        ->and($names)->toContain('@chatom/client')
        ->and($names)->not->toContain('@chatom/clients');

    foreach ($manifest['packages'] as $package) {
        expect($package['version'])->toBe('0.5.0')
            ->and($package['digest'])->toMatch('/^[0-9a-f]{64}$/')
            ->and($package['source_sha256'])->toMatch('/^[0-9a-f]{64}$/')
            ->and($package['listing_sha256'])->toMatch('/^[0-9a-f]{64}$/')
            ->and($package['owning_evidence'])->not->toBeEmpty();
    }
});

test('the P12.1 candidate gate accepts the frozen digests', function (): void {
    $root = dirname(__DIR__, 3);
    $result = p12CandidateVerify($root, requireArtifacts: is_dir($root.'/dist/p12.1'));

    expect($result['errors'])->toBe([])
        ->and($result['ok'])->toBeTrue();
})->skip('retired by P02.1');

test('a deliberate SHA256SUMS byte change invalidates the candidate subset', function (): void {
    $root = dirname(__DIR__, 3);
    $result = p12CandidateNegate($root);

    expect($result['errors'])->toBe([])
        ->and($result['ok'])->toBeTrue();
});
