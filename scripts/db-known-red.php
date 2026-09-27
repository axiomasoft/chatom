<?php

declare(strict_types=1);

try {
    $options = getopt('', ['junit:', 'catalog:', 'version:', 'seed']);

    if (! isset($options['junit'], $options['catalog'])) {
        throw new RuntimeException('Usage: db-known-red.php --junit=<xml> --catalog=<json> --version=<version> [--seed]');
    }
    libxml_use_internal_errors(true);
    $xml = simplexml_load_file($options['junit'], SimpleXMLElement::class, LIBXML_NONET);

    if ($xml === false) {
        throw new RuntimeException('Invalid or missing JUnit report');
    }
    $cases = $xml->xpath('//testcase');

    if ($cases === false || $cases === []) {
        throw new RuntimeException('No tests executed');
    }
    $failed = [];
    $executed = [];
    $ran = 0;
    foreach ($cases as $case) {
        $id = (string) $case['classname'].'::'.(string) $case['name'];

        if ((string) $case['classname'] === '' || (string) $case['name'] === '' || isset($executed[$id])) {
            throw new RuntimeException('Missing or duplicate JUnit test identity: '.$id);
        }
        $executed[$id] = true;

        if (isset($case->skipped)) {
            continue;
        }
        $ran++;

        if (isset($case->failure) || isset($case->error)) {
            $failed[$id] = true;
        }
    }

    if ($ran === 0) {
        throw new RuntimeException('No tests executed (all cases skipped)');
    }

    if (isset($options['seed'])) {
        if (getenv('CI') !== false || count($failed) > $ran * 0.4) {
            throw new RuntimeException('Refusing catalog seed in CI or above 40% failures; diagnose harness first');
        }
        $entries = [];
        foreach (array_keys($failed) as $id) {
            $entries[] = ['test' => $id, 'reason' => 'TODO', 'owner' => 'TODO', 'versions' => [$options['version'] ?? '']];
        }
        file_put_contents($options['catalog'], json_encode(['schema' => 'chatom-db-known-red/v1', 'driver' => 'mysql', 'entries' => $entries], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL);
        exit(0);
    }
    $catalog = json_decode(file_get_contents($options['catalog']), true, flags: JSON_THROW_ON_ERROR);

    if (($catalog['schema'] ?? '') !== 'chatom-db-known-red/v1' || ($catalog['driver'] ?? '') !== 'mysql'
        || ! is_array($catalog['entries'] ?? null)) {
        throw new RuntimeException('Invalid known-red catalog');
    }
    $expected = [];
    $seen = [];
    foreach ($catalog['entries'] as $entry) {
        $id = $entry['test'] ?? '';

        if ($id === '' || isset($seen[$id]) || ! in_array($entry['owner'] ?? '', ['P07.6', 'PLAN3.P11.3'], true)
            || trim($entry['reason'] ?? '') === '' || str_contains($entry['reason'], 'TODO')) {
            throw new RuntimeException('Invalid or unclassified catalog entry: '.$id);
        }
        $seen[$id] = true;

        if (isset($entry['versions'])) {
            if (! isset($options['version'])) {
                throw new RuntimeException('--version required by version-specific catalog');
            }

            if (! in_array($options['version'], $entry['versions'], true)) {
                continue;
            }
        }
        $expected[$id] = true;
    }
    $new = array_diff_key($failed, $expected);
    $fixed = array_diff_key($expected, $failed);
    foreach (array_keys($new) as $id) {
        echo 'NEW FAILURE '.$id.PHP_EOL;
    }
    foreach (array_keys($fixed) as $id) {
        echo 'FIXED, remove from catalog '.$id.PHP_EOL;
    }
    echo sprintf('known-red=%d executed=%d new=%d fixed=%d', count($failed), $ran, count($new), count($fixed)).PHP_EOL;
    exit($new === [] && $fixed === [] ? 0 : 1);
} catch (Throwable $error) {
    fwrite(STDERR, 'DB-KNOWN-RED: '.$error->getMessage().PHP_EOL);
    exit(1);
}
