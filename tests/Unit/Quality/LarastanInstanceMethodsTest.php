<?php

declare(strict_types=1);

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

it('types Eloquent instance forwarding without disabling strict call checks', function (): void {
    $root = dirname(__DIR__, 3);
    // Larastan boots the Testbench skeleton. On a fresh checkout it has no bootstrap/cache/packages.php and no vendor link, and
    // its first boot then caches an empty package manifest, so no Chatom provider is registered and ForumSettings stays unbound.
    // Discovering the packages first makes the result independent of whether an earlier test or run already warmed the skeleton.
    (new Process([PHP_BINARY, 'vendor/bin/testbench', 'package:discover'], $root, timeout: 120))->mustRun();
    $positive = new Process([
        PHP_BINARY, 'vendor/bin/phpstan', 'analyse', '-c', 'phpstan.strict.neon',
        '--no-progress', '--memory-limit=1G', '--error-format=json',
        'tests/Unit/Quality/fixtures/larastan-instance-positive.php',
    ], $root, timeout: 120);
    $positive->run();
    expect($positive->getExitCode())->toBe(0, $positive->getOutput().$positive->getErrorOutput());

    $negative = new Process([
        PHP_BINARY, 'vendor/bin/phpstan', 'analyse', '-c', 'phpstan.strict.neon',
        '--no-progress', '--memory-limit=1G', '--error-format=json',
        'tests/Unit/Quality/fixtures/larastan-instance-negative.php',
    ], $root, timeout: 120);
    $negative->run();
    expect($negative->getExitCode())->toBe(1);
    $output = $negative->getOutput();

    if (str_starts_with(trim($output), 'Warning: PHP Startup:')) {
        $jsonStart = strpos($output, '{');

        if ($jsonStart !== false) {
            $output = substr($output, $jsonStart);
        }
    }

    $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    $messages = array_merge(...array_column($report['files'], 'messages'));
    expect(array_column($messages, 'identifier'))->toEqualCanonicalizing([
        'staticMethod.dynamicCall', 'argument.type', 'method.notFound', 'return.type',
    ]);
});

it('applies the qualified Larastan patch once and refuses an unexpected source context', function (): void {
    $root = dirname(__DIR__, 3);
    $directory = sys_get_temp_dir().'/chatom-larastan-patch-'.bin2hex(random_bytes(6));
    $filesystem = new Filesystem;
    $files = [
        'src/Reflection/EloquentBuilderMethodReflection.php',
        'src/Methods/EloquentBuilderForwardsCallsExtension.php',
        'src/Methods/ModelForwardsCallsExtension.php',
    ];
    $package = $directory.'/vendor/larastan/larastan';
    $hashes = static fn (): array => array_map(static fn (string $file): string => hash_file('sha256', $package.'/'.$file), $files);
    $filesystem->mkdir($directory, 0700);

    try {
        $filesystem->copy($root.'/scripts/patch-analysis.sh', $directory.'/scripts/patch-analysis.sh');
        $patches = glob($root.'/tools/quality/patches/larastan-instance-methods*.patch');
        $applied = null;

        foreach ($files as $file) {
            $filesystem->copy($root.'/vendor/larastan/larastan/'.$file, $package.'/'.$file);
        }
        $expected = $hashes();

        foreach ($patches as $patch) {
            $relative = 'tools/quality/patches/'.basename($patch);
            $filesystem->copy($patch, $directory.'/'.$relative);
            $reverse = new Process(['git', 'apply', '--reverse', '--check', '--directory=vendor/larastan/larastan', $relative], $directory);
            $reverse->run();

            if ($reverse->isSuccessful()) {
                $applied = $relative;
            }
        }

        expect($applied)->not->toBeNull('The installed Larastan must have a qualified patch.');
        (new Process(['git', 'apply', '--reverse', '--directory=vendor/larastan/larastan', $applied], $directory))->mustRun();
        expect($hashes())->not->toBe($expected);

        (new Process(['bash', 'scripts/patch-analysis.sh'], $directory))->mustRun();
        expect($hashes())->toBe($expected);
        (new Process(['bash', 'scripts/patch-analysis.sh'], $directory))->mustRun();
        expect($hashes())->toBe($expected);

        $reflection = $package.'/'.$files[0];
        file_put_contents($reflection, str_replace('private bool $isStatic = true,', 'private bool $isStatic = false,', file_get_contents($reflection)));
        $changed = $hashes();
        $refused = new Process(['bash', 'scripts/patch-analysis.sh'], $directory);
        $refused->run();

        expect($refused->getExitCode())->toBe(1)
            ->and($refused->getErrorOutput())->toContain('Larastan source differs')
            ->and($hashes())->toBe($changed);
    } finally {
        $filesystem->remove($directory);
    }
});
