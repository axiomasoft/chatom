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
    if ($profile === 'acme-badge') {
        return [];
    }
    $packages = [];

    foreach (glob(dirname(__DIR__, 3).'/packages/*/composer.json') ?: [] as $file) {
        $manifest = packedJson('packages/'.basename(dirname($file)).'/composer.json');
        $packages[$manifest['name']] = $manifest;
    }

    return packedRequiredModules(array_keys(packedJson("tests/Consumer/projects/{$profile}/composer.json")['require']), $packages);
}

/**
 * @param  list<string>  $requirements
 * @param  array<string, array<string, mixed>>  $packages
 * @return list<string>
 */
function packedRequiredModules(array $requirements, array $packages): array
{
    $visited = $modules = [];

    while ($requirements !== []) {
        $name = array_pop($requirements);

        if (isset($visited[$name]) || ($name !== 'axiomasoft/chatom' && ! str_starts_with($name, 'axiomasoft/chatom-'))) {
            continue;
        }
        $manifest = $packages[$name] ?? throw new RuntimeException("Unknown packed package [{$name}].");
        $visited[$name] = true;
        $requirements = [...$requirements, ...array_keys($manifest['require'] ?? [])];

        if ($name !== 'axiomasoft/chatom') {
            $modules = [...$modules, ...($manifest['extra']['chatom']['owns']['plugin-ids'] ?? [])];
        }
    }
    $modules = array_values(array_unique($modules));
    sort($modules);

    return $modules;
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
        ->and(packedProfileModules('voice-message'))->toBe(['chatom.attachments', 'chatom.voice-message'])
        ->and(packedProfileModules('all-modules'))->toEqualCanonicalizing(PACKED_MODULE_IDS)
        ->and(array_filter(packedRows(), static fn (array $row): bool => $row['profile'] === 'core-only' && ($row['runtime'] ?? null) === 'minimal'))->not->toBe([])
        ->and(array_filter(packedRows(), static fn (array $row): bool => $row['profile'] === 'all-modules' && $row['database'] === 'pgsql'))->not->toBe([]);
});

test('the packed module inventory follows transitive requirements and metapackages', function (): void {
    $packages = ['axiomasoft/chatom' => ['require' => []]];

    foreach (PACKED_MODULE_IDS as $id) {
        $packages['axiomasoft/chatom-'.substr($id, strlen('chatom.'))] = [
            'require' => ['axiomasoft/chatom' => '^1.0'],
            'extra' => ['chatom' => ['owns' => ['plugin-ids' => [$id]]]],
        ];
    }
    $packages['axiomasoft/chatom-voice-message']['require']['axiomasoft/chatom-attachments'] = '^1.0';
    $packages['axiomasoft/chatom-voice-message']['require-dev'] = ['axiomasoft/chatom-forum' => '^1.0'];
    $packages['axiomasoft/chatom-voice-message']['suggest'] = ['axiomasoft/chatom-poll' => 'Optional integration'];
    $packages['axiomasoft/chatom-full'] = ['require' => array_fill_keys(array_diff(array_keys($packages), ['axiomasoft/chatom-attachments']), '^1.0')];

    expect(packedRequiredModules(['axiomasoft/chatom-voice-message'], $packages))->toBe(['chatom.attachments', 'chatom.voice-message'])
        ->and(packedRequiredModules(['axiomasoft/chatom-full'], $packages))->toBe(PACKED_MODULE_IDS);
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
        ->and($evidence['runtime']['classmap_authoritative'] ?? null)->toBeTrue();

    if (($row['scenario'] ?? 'install') === 'forum-lifecycle') {
        expect($receipt['lifecycle']['stages']['core-only'] ?? null)->toBe('ok')
            ->and($receipt['lifecycle']['stages']['fresh-reinstall'] ?? null)->toBe('ok')
            ->and($receipt['lifecycle']['core_digest_stable'] ?? null)->toBeTrue()
            ->and($receipt['lifecycle']['historical_compatibility'] ?? null)->toBeFalse()
            ->and(json_encode($receipt))->not->toContain('DB_PASSWORD');

        return;
    }

    expect($smoke)->toContain('core: send=ok history=ok read=ok', 'doctor: errors=0')
        ->and($smoke)->toContain(in_array('chatom.webhooks', $modules, true) ? 'webhooks: register=ok relay=ok delivered=ok' : 'core: relay=ok');

    if (($row['resolution_mode'] ?? '') === 'lowest') {
        expect($receipt['minimum']['kind'] ?? null)->toBe('initial-source-baseline')
            ->and($receipt['minimum']['claims_historical_release'] ?? null)->toBeFalse()
            ->and($receipt['minimum']['historical_compatibility'] ?? null)->toBeFalse()
            ->and($receipt['minimum']['version'] ?? null)->toBe('1.0.0');
    }

    foreach ($evidence['runtime']['optional_dependencies'] ?? [] as $dependency => $requiredBy) {
        expect($requiredBy)->not->toContain('axiomasoft/chatom', "axiomasoft/chatom requires {$dependency}");
    }

    foreach (['chatom.poll' => 'poll: vote=ok', 'chatom.attachments' => 'attachments: upload=ok type=image', 'chatom.voice-message' => 'voice-message: upload=ok duration_ms=18342', 'chatom.forum' => 'forum: create-topic=201'] as $id => $line) {
        if (in_array($id, $modules, true)) {
            expect($smoke)->toContain($line);
        }
    }

    if (($row['runtime'] ?? null) === 'minimal') {
        expect($evidence['runtime']['php_modules'] ?? [])->not->toContain('curl')->not->toContain('redis');
    }
})->with(array_map(static fn (array $row): array => [$row], packedRows()));
