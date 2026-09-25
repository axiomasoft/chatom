#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once __DIR__.'/package-source-hash.php';

const P12_CANDIDATE_VERSION = '0.5.0';
const P12_MANIFEST_SCHEMA = 'chatom-p12-candidate-manifest/v1';

/**
 * @return array<string, mixed>
 */
function p12CandidateCatalog(): array
{
    return [
        'php' => [
            [
                'name' => 'axioma-studio/chatom',
                'artifact' => 'php/axioma-studio-chatom-0.5.0.zip',
                'source' => 'packages/core',
                'kind' => 'engine',
                'public_surface' => 'Chatom\\ChatomServiceProvider; P07 api-surface snapshot; chatom:doctor, chatom:repair, chatom:restore-rehearse',
                'evidence' => ['P09.2', 'P09.5', 'P10.4', 'P11.2', 'P11.4'],
            ],
            [
                'name' => 'axioma-studio/chatom-full',
                'artifact' => 'php/axioma-studio-chatom-full-0.5.0.zip',
                'source' => 'packages/full',
                'kind' => 'metapackage',
                'public_surface' => 'requires engine+delivery+attachments+presence at self.version',
                'evidence' => ['P09.1', 'P09.2'],
            ],
            [
                'name' => 'axioma-studio/chatom-delivery',
                'artifact' => 'php/axioma-studio-chatom-delivery-0.5.0.zip',
                'source' => 'packages/delivery',
                'kind' => 'companion',
                'public_surface' => 'Chatom\\Delivery\\DeliveryServiceProvider; chatom:relay; webhook/outbox',
                'evidence' => ['P06.6', 'P09.2', 'P10.4', 'P11.4'],
            ],
            [
                'name' => 'axioma-studio/chatom-attachments',
                'artifact' => 'php/axioma-studio-chatom-attachments-0.5.0.zip',
                'source' => 'packages/attachments',
                'kind' => 'companion',
                'public_surface' => 'Chatom\\Attachments\\AttachmentsServiceProvider; chatom_attachments table',
                'evidence' => ['P08.4', 'P09.2'],
            ],
            [
                'name' => 'axioma-studio/chatom-presence',
                'artifact' => 'php/axioma-studio-chatom-presence-0.5.0.zip',
                'source' => 'packages/presence',
                'kind' => 'companion',
                'public_surface' => 'Chatom\\Presence\\Package\\PresenceServiceProvider',
                'evidence' => ['P09.2'],
            ],
            [
                'name' => 'axioma-studio/chatom-search',
                'artifact' => 'php/axioma-studio-chatom-search-0.5.0.zip',
                'source' => 'packages/search',
                'kind' => 'companion',
                'public_surface' => 'Chatom\\Search\\SearchServiceProvider; optional, not in metapackage',
                'evidence' => ['P09.1', 'P09.2'],
            ],
            [
                'name' => 'axioma-studio/chatom-push',
                'artifact' => 'php/axioma-studio-chatom-push-0.5.0.zip',
                'source' => 'packages/push',
                'kind' => 'companion',
                'public_surface' => 'Chatom\\Push\\PushServiceProvider; optional, not in metapackage',
                'evidence' => ['P09.1', 'P09.2'],
            ],
            [
                'name' => 'chatom/forum',
                'artifact' => 'php/chatom-forum-0.5.0.zip',
                'source' => 'packages/forum',
                'kind' => 'extension',
                'public_surface' => 'Chatom\\Forum\\ForumServiceProvider',
                'evidence' => ['P08.4', 'P09.2', 'P11.3'],
            ],
            [
                'name' => 'chatom/poll',
                'artifact' => 'php/chatom-poll-0.5.0.zip',
                'source' => 'packages/poll',
                'kind' => 'extension',
                'public_surface' => 'Chatom\\Poll\\PollServiceProvider',
                'evidence' => ['P08.4', 'P09.2'],
            ],
            [
                'name' => 'chatom/voice',
                'artifact' => 'php/chatom-voice-0.5.0.zip',
                'source' => 'packages/voice',
                'kind' => 'extension',
                'public_surface' => 'Chatom\\Voice\\VoiceServiceProvider; requires attachments',
                'evidence' => ['P08.4', 'P09.2'],
            ],
        ],
        'npm' => [
            [
                'name' => '@chatom/client',
                'artifact' => 'npm/chatom-client-0.5.0.tgz',
                'source' => 'clients/client',
                'kind' => 'client',
                'public_surface' => 'exports . (ESM+CJS+types)',
                'evidence' => ['P07.6', 'P11.3'],
            ],
            [
                'name' => '@chatom/vue',
                'artifact' => 'npm/chatom-vue-0.5.0.tgz',
                'source' => 'clients/vue',
                'kind' => 'client',
                'public_surface' => 'exports . /style.css /theme.css /theme/*.css from dist',
                'evidence' => ['P07.6', 'P11.3'],
            ],
            [
                'name' => '@chatom/forum',
                'artifact' => 'npm/chatom-forum-0.5.0.tgz',
                'source' => 'clients/forum',
                'kind' => 'client',
                'public_surface' => 'exports . (ESM+CJS); ./vue is optional and not P11.3 UX04 packed proof',
                'evidence' => ['P11.3'],
            ],
            [
                'name' => '@chatom/react',
                'artifact' => 'npm/chatom-react-0.5.0.tgz',
                'source' => 'clients/react',
                'kind' => 'client',
                'public_surface' => 'exports .',
                'evidence' => ['P07.6'],
            ],
            [
                'name' => '@chatom/poll',
                'artifact' => 'npm/chatom-poll-0.5.0.tgz',
                'source' => 'clients/poll',
                'kind' => 'client',
                'public_surface' => 'exports . /style.css',
                'evidence' => ['P07.6'],
            ],
            [
                'name' => '@chatom/voice',
                'artifact' => 'npm/chatom-voice-0.5.0.tgz',
                'source' => 'clients/voice',
                'kind' => 'client',
                'public_surface' => 'exports . /style.css',
                'evidence' => ['P07.6'],
            ],
            [
                'name' => '@chatom/widget',
                'artifact' => 'npm/chatom-widget-0.5.0.tgz',
                'source' => 'clients/widget',
                'kind' => 'client',
                'public_surface' => 'Custom Element bundle; freeze rewrites workspace * deps to 0.5.0',
                'evidence' => ['P07.6'],
            ],
        ],
    ];
}

function p12CandidateRoot(?string $root = null): string
{
    return $root ?? dirname(__DIR__);
}

function p12CandidateDist(string $root): string
{
    return $root.'/dist/p12.1';
}

function p12CandidateFindings(string $root): string
{
    return $root.'/plans/archive/2026.09.22-№1-CHATOM-PRODUCT-FOUNDATION/findings/P12';
}

/**
 * @return array<string, string>
 */
function p12CandidateLoadSums(string $path): array
{
    if (! is_file($path)) {
        throw new RuntimeException("missing SHA256SUMS: {$path}");
    }
    $map = [];
    foreach (preg_split('/\R/', (string) file_get_contents($path)) ?: [] as $line) {
        if ($line === '') {
            continue;
        }

        if (! preg_match('/^([0-9a-f]{64})  (.+)$/', $line, $match)) {
            throw new RuntimeException("malformed SHA256SUMS line: {$line}");
        }
        $map[$match[2]] = $match[1];
    }

    return $map;
}

/**
 * @return list<string>
 */
function p12CandidateArchiveListing(string $path): array
{
    if (str_ends_with($path, '.zip')) {
        $zip = new ZipArchive;

        if ($zip->open($path) !== true) {
            throw new RuntimeException("cannot open zip: {$path}");
        }
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);

            if (is_array($stat) && isset($stat['name'])) {
                $names[] = (string) $stat['name'];
            }
        }
        $zip->close();
        sort($names);

        return $names;
    }
    $names = [];
    $ph = popen('tar -tzf '.escapeshellarg($path), 'r');

    if ($ph === false) {
        throw new RuntimeException("cannot list tarball: {$path}");
    }
    while (($line = fgets($ph)) !== false) {
        $names[] = rtrim($line, "\n");
    }
    pclose($ph);
    sort($names);

    return $names;
}

/**
 * @param  array<string, string>  $sums
 * @return array{ok: bool, errors: list<string>, manifest: array<string, mixed>}
 */
function p12CandidateInspect(string $root, array $sums, bool $requireArtifacts): array
{
    $errors = [];
    $dist = p12CandidateDist($root);
    $support = [
        'php' => '^8.3',
        'laravel' => '^11|^12|^13',
        'lower_cells' => ['php8.3-laravel11-sqlite', 'php8.3-laravel12-sqlite'],
        'upper_cells' => ['php8.4-laravel13-sqlite', 'php8.4-laravel13-pgsql'],
        'id_strategies' => ['uuid7', 'ulid', 'bigint'],
        'node' => '>=18',
        'mysql' => 'unsupported',
    ];
    $packages = [];
    foreach (p12CandidateCatalog() as $ecosystem => $rows) {
        foreach ($rows as $row) {
            $rel = $row['artifact'];
            $digest = $sums[$rel] ?? null;

            if ($digest === null) {
                $errors[] = "SHA256SUMS missing {$rel}";
            }
            $absolute = $dist.'/'.$rel;
            $listingDigest = null;
            $bytes = null;

            if (is_file($absolute)) {
                $bytes = filesize($absolute);
                $actual = hash_file('sha256', $absolute);

                if ($digest !== null && $actual !== $digest) {
                    $errors[] = "digest mismatch {$rel}";
                }
                $listingDigest = hash('sha256', json_encode(p12CandidateArchiveListing($absolute), JSON_THROW_ON_ERROR));
            } elseif ($requireArtifacts) {
                $errors[] = "missing artifact {$rel}";
            }
            $packages[] = [
                'name' => $row['name'],
                'ecosystem' => $ecosystem,
                'kind' => $row['kind'],
                'version' => P12_CANDIDATE_VERSION,
                'artifact' => $rel,
                'digest' => $digest,
                'bytes' => $bytes,
                'listing_sha256' => $listingDigest,
                'source_dir' => $row['source'],
                'source_sha256' => chatomPackageSourceHash($root.'/'.$row['source']),
                'public_surface' => $row['public_surface'],
                'support' => $support,
                'owning_evidence' => $row['evidence'],
            ];
        }
    }

    $head = trim((string) shell_exec('git -C '.escapeshellarg($root).' rev-parse HEAD'));
    $dirty = (int) trim((string) shell_exec('git -C '.escapeshellarg($root).' status --porcelain | wc -l'));

    $manifest = [
        'schema_version' => P12_MANIFEST_SCHEMA,
        'candidate_version' => P12_CANDIDATE_VERSION,
        'version_decision' => [
            'target' => '0.5.0',
            'justification' => 'Plan pre-1.0 0.5.x line. Packagist and npm returned HTTP 404 for every releasable name. git ls-remote --tags origin is empty. Composer ^0.1 cannot satisfy 0.5.0, so lockstep constraints were raised to ^0.5 before freeze. Not 1.0.0.',
            'historical' => [
                'php_archives' => '0.1.0',
                'npm_tarballs' => '0.0.0',
            ],
            'published' => 'none-probed-404',
        ],
        'identity' => [
            'git_head' => $head,
            'worktree_dirty_paths' => $dirty,
            'note' => 'P09 extraction remains in the dirty worktree. Candidate bytes are dist/p12.1, not HEAD alone and not Packagist/npm.',
        ],
        'tools' => [
            'php' => PHP_VERSION,
            'freeze' => 'scripts/freeze-p12-candidate.sh',
            'gate' => 'scripts/p12-candidate-gate.php',
        ],
        'support' => $support,
        'provenance' => [
            'sbom' => 'absent',
            'attestation' => 'absent',
            'signing' => 'not-applicable',
            'reason' => 'P12.1 freezes local archives only. Publication, tags and external signing are out of scope. Absence is not proof of supply-chain review.',
        ],
        'packages' => $packages,
        'historical_receipts' => [
            'tests/Consumer/receipts/cell-php84-l13-sqlite-core.json' => '0.1.0 PHP archives; not the 0.5.0 candidate',
            'tests/Consumers/Laravel/receipts/laravel-comments-php84-l13-sqlite.json' => '0.1.0 engine zip',
            'tests/Consumers/TypeScript/receipts/typescript-forum-npm-pack.json' => '0.0.0 npm tarballs',
        ],
    ];

    return ['ok' => $errors === [], 'errors' => $errors, 'manifest' => $manifest];
}

/**
 * @return array{ok: bool, errors: list<string>}
 */
function p12CandidateVerify(string $root, bool $requireArtifacts = true): array
{
    $findings = p12CandidateFindings($root);
    $sumsPath = $findings.'/SHA256SUMS';
    $errors = [];

    try {
        $sums = p12CandidateLoadSums($sumsPath);
    } catch (Throwable $e) {
        return ['ok' => false, 'errors' => [$e->getMessage()]];
    }
    $result = p12CandidateInspect($root, $sums, $requireArtifacts);
    $errors = $result['errors'];
    $manifestPath = $findings.'/candidate-manifest.json';

    if (is_file($manifestPath)) {
        $committed = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        $currentPackages = [];

        foreach ($result['manifest']['packages'] as $package) {
            $currentPackages[$package['artifact']] = $package;
        }

        foreach ($committed['packages'] as $package) {
            $rel = $package['artifact'];
            $current = $currentPackages[$rel] ?? null;

            if (($sums[$rel] ?? null) !== $package['digest']) {
                $errors[] = "manifest digest drift {$rel}";
            }

            if (! is_array($current)) {
                $errors[] = "manifest package missing from current catalog {$rel}";

                continue;
            }

            if (($package['source_sha256'] ?? null) !== $current['source_sha256']) {
                $errors[] = "candidate source drift {$rel}";
            }

            if (($package['listing_sha256'] ?? null) !== $current['listing_sha256']) {
                $errors[] = "candidate archive listing drift {$rel}";
            }

            if ($package['version'] !== P12_CANDIDATE_VERSION) {
                $errors[] = "manifest version is not 0.5.0: {$package['name']}";
            }
        }

        if (($committed['candidate_version'] ?? null) !== P12_CANDIDATE_VERSION) {
            $errors[] = 'manifest candidate_version is not 0.5.0';
        }
    } else {
        $errors[] = 'missing candidate-manifest.json';
    }

    return ['ok' => $errors === [], 'errors' => $errors];
}

function p12CandidateWriteManifest(string $root): void
{
    $findings = p12CandidateFindings($root);
    $sums = p12CandidateLoadSums($findings.'/SHA256SUMS');
    $result = p12CandidateInspect($root, $sums, requireArtifacts: true);

    if (! $result['ok']) {
        fwrite(STDERR, implode("\n", $result['errors'])."\n");

        throw new RuntimeException('cannot write manifest from a red freeze');
    }
    $json = json_encode($result['manifest'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    file_put_contents($findings.'/candidate-manifest.json', $json);
}

/**
 * @return array{ok: bool, errors: list<string>}
 */
function p12CandidateNegate(string $root): array
{
    $findings = p12CandidateFindings($root);
    $manifestPath = $findings.'/candidate-manifest.json';
    $sumsPath = $findings.'/SHA256SUMS';

    if (! is_file($manifestPath) || ! is_file($sumsPath)) {
        return ['ok' => false, 'errors' => ['candidate freeze files are missing']];
    }
    $original = (string) file_get_contents($sumsPath);
    $tampered = $original;
    $tampered[0] = $tampered[0] === '0' ? '1' : '0';

    if ($tampered === $original) {
        return ['ok' => false, 'errors' => ['tamper did not change bytes']];
    }
    $dir = sys_get_temp_dir().'/p12-negate-'.bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    file_put_contents($dir.'/SHA256SUMS', $tampered);

    try {
        $sums = p12CandidateLoadSums($dir.'/SHA256SUMS');
        $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        $mismatches = 0;
        foreach ($manifest['packages'] as $package) {
            $rel = $package['artifact'];

            if (($sums[$rel] ?? null) !== $package['digest']) {
                $mismatches++;
            }
        }

        if ($mismatches < 1) {
            return ['ok' => false, 'errors' => ['tampered SHA256SUMS still matched the manifest']];
        }

        return ['ok' => true, 'errors' => []];
    } finally {
        @unlink($dir.'/SHA256SUMS');
        @rmdir($dir);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $root = p12CandidateRoot();
    $action = $argv[1] ?? '--verify';

    try {
        if ($action === '--write-manifest') {
            p12CandidateWriteManifest($root);
            fwrite(STDOUT, "wrote candidate-manifest.json\n");
            exit(0);
        }

        if ($action === '--negate') {
            $result = p12CandidateNegate($root);

            if (! $result['ok']) {
                fwrite(STDERR, implode("\n", $result['errors'])."\n");
                exit(1);
            }
            fwrite(STDOUT, "tampered SHA256SUMS is rejected\n");
            exit(0);
        }
        $result = p12CandidateVerify($root, requireArtifacts: is_dir(p12CandidateDist($root)));

        if (! $result['ok']) {
            fwrite(STDERR, implode("\n", $result['errors'])."\n");
            exit(1);
        }
        fwrite(STDOUT, "P12.1 candidate gate green\n");
        exit(0);
    } catch (Throwable $e) {
        fwrite(STDERR, $e->getMessage()."\n");
        exit(1);
    }
}
