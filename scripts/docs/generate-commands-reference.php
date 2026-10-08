#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Regenerates docs/reference/artisan-commands.md from the booted Testbench app twice and requires identical output.
 * Usage: php scripts/docs/generate-commands-reference.php [--check]
 */
$root = dirname(__DIR__, 2);
$path = $root.'/docs/reference/artisan-commands.md';
$run = static function (bool $write) use ($root): int {
    $env = $write ? 'CHATOM_UPDATE_COMMANDS_REFERENCE=1 ' : '';
    passthru('cd '.escapeshellarg($root).' && '.$env.'AUTH_MODEL='.escapeshellarg('Illuminate\Foundation\Auth\User').' '
        .escapeshellarg(PHP_BINARY).' scripts/with-clean-testbench.php vendor/bin/pest tests/Consumers/Docs/CommandsReferenceTest.php --colors=never', $code);

    return $code;
};

if (in_array('--check', $argv, true)) {
    exit($run(false));
}

if ($run(true) !== 0) {
    exit(1);
}
$first = hash_file('sha256', $path);

if ($run(true) !== 0 || $first !== hash_file('sha256', $path)) {
    fwrite(STDERR, "artisan-commands.md is non-deterministic\n");
    exit(1);
}
exit($run(false));
