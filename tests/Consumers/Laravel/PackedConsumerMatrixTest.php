<?php

declare(strict_types=1);

/**
 * O3.5: the packed consumer matrix (tests/Consumer/matrix.json, scripts/test-consumer-install.sh) covers core-only,
 * each module and all modules, every profile names only installed module ids, and every row's receipt is green with
 * the evidence the script records: a clean archive, a no-dev install in which axiomasoft/chatom requires none of the
 * module-only dependencies, and the smoke line of each check of the profile. The minimal-runtime row ran without
 * ext-curl and ext-redis.
 */
const PACKED_PROFILES = ['core-only', 'attachments', 'voice-message', 'poll', 'webhooks', 'forum', 'all-modules'];

const PACKED_MODULE_IDS = ['chatom.attachments', 'chatom.forum', 'chatom.poll', 'chatom.voice-message', 'chatom.webhooks'];

/** @return array<string, mixed> */
function packedJson(string $relative): array
{
    $decoded = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/'.$relative), true, 512, JSON_THROW_ON_ERROR);

    return is_array($decoded) ? $decoded : [];
}

/** @return list<string> */
function packedProfileModules(string $profile): array
{
    return $profile === 'acme-badge' ? [] : packedJson("tests/Consumer/projects/{$profile}/composer.json")['extra']['chatom']['modules'];
}

/** @return list<array<string, mixed>> */
function packedRows(): array
{
    return packedJson('tests/Consumer/matrix.json')['rows'];
}

test('the matrix runs every profile, and each profile lists only installed module ids', function (): void {
    $profiles = array_values(array_unique(array_map(static fn (array $row): string => $row['profile'], packedRows())));

    expect(array_diff(PACKED_PROFILES, $profiles))->toBe([])
        ->and(array_values(array_diff($profiles, [...PACKED_PROFILES, 'acme-badge'])))->toBe([]);

    foreach (PACKED_PROFILES as $profile) {
        expect(array_diff(packedProfileModules($profile), PACKED_MODULE_IDS))->toBe([], "{$profile} lists an unknown module");
    }

    expect(packedProfileModules('core-only'))->toBe([])
        ->and(packedProfileModules('all-modules'))->toEqualCanonicalizing(PACKED_MODULE_IDS)
        ->and(array_filter(packedRows(), static fn (array $row): bool => $row['profile'] === 'core-only' && ($row['runtime'] ?? null) === 'minimal'))->not->toBe([])
        ->and(array_filter(packedRows(), static fn (array $row): bool => $row['profile'] === 'all-modules' && $row['database'] === 'pgsql'))->not->toBe([]);
});

test('every row has a green receipt with the packed-install evidence', function (array $row): void {
    $file = "tests/Consumer/receipts/{$row['id']}.json";
    expect(dirname(__DIR__, 3).'/'.$file)->toBeFile();
    $receipt = packedJson($file);
    $evidence = $receipt['evidence'] ?? [];
    $modules = packedProfileModules($row['profile']);
    $smoke = $evidence['smoke'] ?? [];

    expect($receipt['status'])->toBe('green')
        ->and($receipt['profile'] ?? null)->toBe($row['profile'])
        ->and((string) ($evidence['archive_check'] ?? ''))->toStartWith('archive-check: ok')
        ->and($evidence['runtime']['no_dev'] ?? null)->toBeTrue()
        ->and($evidence['runtime']['classmap_authoritative'] ?? null)->toBeTrue()
        ->and($smoke)->toContain('core: send=ok history=ok read=ok', 'doctor: errors=0')
        ->and($smoke)->toContain(in_array('chatom.webhooks', $modules, true) ? 'webhooks: register=ok relay=ok delivered=ok' : 'core: relay=ok');

    foreach ($evidence['runtime']['optional_dependencies'] ?? [] as $dependency => $requiredBy) {
        expect($requiredBy)->not->toContain('axiomasoft/chatom', "axiomasoft/chatom requires {$dependency}");
    }

    foreach (['chatom.poll' => 'poll: vote=ok', 'chatom.attachments' => 'attachments: upload=ok type=image', 'chatom.forum' => 'forum: create-topic=201'] as $id => $line) {
        if (in_array($id, $modules, true)) {
            expect($smoke)->toContain($line);
        }
    }

    if (($row['runtime'] ?? null) === 'minimal') {
        expect($evidence['runtime']['php_modules'] ?? [])->not->toContain('curl')->not->toContain('redis');
    }
})->with(array_map(static fn (array $row): array => [$row], array_filter(packedRows(), static fn (array $row): bool => $row['profile'] !== 'acme-badge')));
