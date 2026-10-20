<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/** @param Closure(array<string, mixed>&, array<string, string>&): void $alter */
function checkConsumerArchive(Closure $alter): Process
{
    $directory = sys_get_temp_dir().'/chatom-consumer-archive-'.bin2hex(random_bytes(8));
    $files = new Filesystem;
    $files->ensureDirectoryExists($directory.'/packages/core/database/migrations');
    $manifest = [
        'require' => ['php' => '^8.4'],
        'suggest' => ['illuminate/redis' => 'Optional Redis drivers', 'ext-zend-opcache' => 'Optional bytecode cache'],
        'extra' => ['chatom' => ['owns' => ['paths' => ['packages/core/src', 'packages/core/database']]]],
    ];
    $entries = ['src/Fixture.php' => '<?php', 'database/migrations/fixture.php' => '<?php'];
    $files->put($directory.'/packages/core/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    $files->put($directory.'/packages/core/database/migrations/fixture.php', '<?php');

    try {
        $alter($manifest, $entries);
        $zip = new ZipArchive;
        $zip->open($directory.'/core.zip', ZipArchive::CREATE);
        $zip->addFromString('composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        foreach ($entries as $name => $contents) {
            $zip->addFromString($name, $contents);
        }
        $zip->close();

        $process = new Process([PHP_BINARY, 'tests/Consumer/archive-check.php', $directory.'/core.zip', $directory], dirname(__DIR__, 3));
        $process->run();

        return $process;
    } finally {
        $files->deleteDirectory($directory);
    }
}

test('core archive accepts the remaining suggestions after companion extraction', function (): void {
    $process = checkConsumerArchive(static function (): void {});

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($process->getOutput())->toContain('archive-check: ok');
});

test('core archive rejects a missing suggestion from its source manifest', function (string $dependency): void {
    $process = checkConsumerArchive(static function (array &$manifest) use ($dependency): void {
        unset($manifest['suggest'][$dependency]);
    });

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain('composer.json does not suggest '.$dependency);
})->with(['illuminate/redis', 'ext-zend-opcache']);

test('core archive still rejects a companion dependency in require', function (string $dependency): void {
    $process = checkConsumerArchive(static function (array &$manifest) use ($dependency): void {
        $manifest['require'][$dependency] = '*';
    });

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain('composer.json requires '.$dependency);
})->with(['ext-curl', 'ext-fileinfo', 'symfony/process']);

test('core archive still rejects development files', function (): void {
    $process = checkConsumerArchive(static function (array &$manifest, array &$entries): void {
        $entries['modules/example/tests/FixtureTest.php'] = '<?php';
    });

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain('archive ships a development file: modules/example/tests/FixtureTest.php');
});

test('core archive still rejects missing runtime files', function (string $entry, string $message): void {
    $process = checkConsumerArchive(static function (array &$manifest, array &$entries) use ($entry): void {
        unset($entries[$entry]);
    });

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain($message);
})->with([
    'source root' => ['src/Fixture.php', 'declared root src is missing from the archive'],
    'migration' => ['database/migrations/fixture.php', 'migration database/migrations/fixture.php is missing from the archive'],
]);
