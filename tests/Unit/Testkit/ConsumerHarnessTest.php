<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    $this->consumerRoot = sys_get_temp_dir().'/chatom-consumer-profile-'.bin2hex(random_bytes(8));
});

afterEach(function (): void {
    (new Filesystem)->deleteDirectory($this->consumerRoot);
});

function consumerHarness(string $command, string ...$arguments): Process
{
    $process = new Process(['bash', '-c', 'source scripts/test-consumer-install.sh; '.$command, 'consumer-test', ...$arguments], dirname(__DIR__, 3));
    $process->run();

    return $process;
}

test('consumer profiles require multiple artifacts and retain their version constraints', function (): void {
    $files = new Filesystem;
    $files->ensureDirectoryExists($this->consumerRoot.'/profile');
    $files->put($this->consumerRoot.'/profile/composer.json', json_encode([
        'require' => ['axiomasoft/chatom' => '@release-version', 'axiomasoft/chatom-poll' => '^1.0'],
        'extra' => ['chatom' => ['modules' => ['chatom.poll']]],
    ], JSON_THROW_ON_ERROR));
    $process = consumerHarness('PROJECTS="$1"; PACKAGE_VERSION=1.0.0; profile_requirements profile; profile_modules profile', $this->consumerRoot);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($process->getOutput())->toBe("axiomasoft/chatom:1.0.0\naxiomasoft/chatom-poll:^1.0\nchatom.poll");
});

test('consumer providers come from installed package metadata without absent module providers', function (): void {
    $files = new Filesystem;
    $files->ensureDirectoryExists($this->consumerRoot.'/vendor/composer');
    $files->put($this->consumerRoot.'/vendor/composer/installed.json', json_encode(['packages' => [
        ['extra' => ['laravel' => ['providers' => ['Fixture\\CoreProvider']]]],
        ['extra' => ['laravel' => ['providers' => ['Fixture\\PollProvider', 'Fixture\\CoreProvider']]]],
        ['name' => 'fixture/no-provider'],
    ]], JSON_THROW_ON_ERROR));
    $process = consumerHarness('profile_providers "$1"', $this->consumerRoot);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($process->getOutput())->toBe('Fixture\\CoreProvider,Fixture\\PollProvider');
});

test('consumer requirements fail closed for missing and empty profiles', function (bool $exists): void {
    if ($exists) {
        (new Filesystem)->ensureDirectoryExists($this->consumerRoot.'/profile');
        file_put_contents($this->consumerRoot.'/profile/composer.json', '{"require":{}}');
    }
    $process = consumerHarness('PROJECTS="$1"; profile_requirements profile', $this->consumerRoot);

    expect($process->getExitCode())->not->toBe(0)
        ->and($process->getOutput().$process->getErrorOutput())->toContain('Consumer profile has no requirements:');
})->with([false, true]);

test('external plugin consumer retains its existing requirement', function (): void {
    $process = consumerHarness('PROJECTS="$1"; PACKAGE_VERSION=1.0.0; profile_requirements acme-badge', $this->consumerRoot);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($process->getOutput())->toBe("acme/chatom-badge:1.0.0\n");
});
