<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\OwnersCatalogue;

require __DIR__.'/../vendor/autoload.php';

/*
 * Error codes are owned by the package that declares them: every package publishes the `*ErrorCode` enums of its
 * src/ as `resources/contracts/json-schema/error-code.json` (core: only the core codes), and the composed index of
 * all of them is docs/reference/contracts/error-codes.json (code => owner). A code two owners declare is an error.
 */
$root = dirname(__DIR__);
$catalogue = OwnersCatalogue::fromRoot($root);
$owned = [];
$codes = [];
// The src roots of the ownership catalogue, by unit: a unit keeps the schema of its own codes.
foreach ($catalogue->sourceRoots() as $owner => $directory) {
    foreach (OwnersCatalogue::phpFiles($directory) as $file) {
        if (! str_ends_with($file, 'ErrorCode.php')) {
            continue;
        }
        $source = (string) file_get_contents($file);

        if (! preg_match('/namespace ([^;]+);/', $source, $namespace) || ! preg_match('/enum (\w+): string/', $source, $enum)) {
            continue;
        }
        $class = $namespace[1].'\\'.$enum[1];
        if (in_array($class, [
            'Chatom\\Errors\\Enums\\ChatomErrorCode',
            'Chatom\\Poll\\Enums\\PollErrorCode',
            'Chatom\\Webhooks\\Enums\\WebhooksErrorCode',
        ], true)) {
            continue;
        }
        foreach ($class::cases() as $case) {
            if (isset($codes[$case->value])) {
                throw new RuntimeException("Duplicate error code {$case->value}: {$codes[$case->value]} / {$class}");
            }
            $codes[$case->value] = $owner;
            $owned[$owner][] = $case->value;
        }
    }
}
ksort($codes);
$encode = static fn (array $value): string => json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
$targets = [];
foreach ($owned as $owner => $values) {
    sort($values);
    $resources = $catalogue->directories('resources')[$owner] ?? throw new RuntimeException("Unit [{$owner}] declares no resources path.");
    $targets[$resources.'/contracts/json-schema/error-code.json'] = $encode([
        '$schema' => 'https://json-schema.org/draft/2020-12/schema',
        '$id' => 'urn:chatom:schema:'.$owner.':json-schema/error-code',
        'title' => $owner === 'core' ? 'ErrorCode' : ucfirst(str_replace('-', ' ', $owner)).' ErrorCode',
        'type' => 'string',
        'enum' => $values,
    ]);
}
$targets[$root.'/docs/reference/contracts/error-codes.json'] = $encode(['codes' => $codes]);

$stale = false;
foreach ($targets as $target => $content) {
    if (in_array('--check', $argv, true)) {
        if (! is_file($target) || file_get_contents($target) !== $content) {
            fwrite(STDERR, 'error-codes: stale '.substr($target, strlen($root) + 1)."\n");
            $stale = true;
        }

        continue;
    }

    if (! is_dir(dirname($target))) {
        mkdir(dirname($target), 0755, true);
    }
    file_put_contents($target, $content);
}

// A module that no longer declares a code must not keep a schema of its own.
foreach ((glob($root.'/packages/*/resources/contracts/json-schema/error-code.json') ?: []) as $existing) {
    if (! isset($targets[$existing])) {
        fwrite(STDERR, 'error-codes: orphan '.substr($existing, strlen($root) + 1)."\n");
        $stale = true;
    }
}

exit($stale ? 1 : 0);
