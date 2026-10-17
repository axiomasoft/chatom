#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Regenerates packages/<package>/resources/contracts/php-api.json (the SemVer snapshot) twice and requires byte-identical
 * output. Usage: php scripts/generate-api-manifest.php [--check]  (--check: no write, exit 1 when stale)
 */
use Chatom\Tests\Arch\Support\OwnersCatalogue;

require __DIR__.'/../vendor/autoload.php';

$root = dirname(__DIR__);
$check = in_array('--check', $argv, true);
$run = static function (bool $write) use ($root): int {
    $env = $write ? 'CHATOM_UPDATE_API_MANIFEST=1 ' : '';
    passthru('cd '.escapeshellarg($root).' && '.$env.'AUTH_MODEL='.escapeshellarg('Illuminate\Foundation\Auth\User').' '.escapeshellarg(PHP_BINARY).' scripts/with-clean-testbench.php vendor/bin/pest tests/Arch/ApiManifestTest.php --colors=never', $code);

    return $code;
};
// The manifests live in the resource roots the ownership catalogue declares.
$manifests = array_values(array_filter(array_map(
    static fn (string $resources): string => $resources.'/contracts/php-api.json', OwnersCatalogue::fromRoot($root)->directories('resources'),
), is_file(...)));
$hash = static fn (): string => hash('sha256', implode('', array_map(
    static fn (string $f): string => $f.hash_file('sha256', $f), $manifests,
)));

if ($check) {
    exit($run(false));
}

if ($run(true) !== 0) {
    exit(1);
}
$first = $hash();

if ($run(true) !== 0) {
    exit(1);
}

if ($first !== $hash()) {
    fwrite(STDERR, "php-api manifests are non-deterministic\n");
    exit(1);
}
exit($run(false));
