<?php

declare(strict_types=1);
use Chatom\Spaces\Space;
use Composer\InstalledVersions;
use Illuminate\Container\Container;
use Symfony\Component\Process\Process;

require dirname(__DIR__, 3).'/vendor/autoload.php';

// Observe a real package caller in a fresh process: the negative case makes its
// transport unavailable, and the caller must return its own health diagnostic.
$denied = ($argv[1] ?? '') === 'unavailable';

if ($denied) {
    spl_autoload_register(static function (string $class): void {
        if ($class === 'Symfony\\Component\\Process\\Process') {
            throw new RuntimeException('Controlled unavailable dependency symfony/process');
        }
    }, true, true);
}
$type = implode('\\', ['Chatom', 'VoiceMessage', 'Internal', 'FfprobeHealthCheck']);
$check = (new Container)->make($type);
[$findings, $available] = $check->slice(new Space('probe'));
$lock = json_decode(file_get_contents(dirname(__DIR__, 3).'/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
$framework = array_values(array_filter($lock['packages'], static fn ($row): bool => $row['name'] === 'laravel/framework'))[0];
echo json_encode(['available' => $available, 'findings' => array_map(static fn ($finding) => $finding->code, $findings),
    'framework_requires_process' => $framework['require']['symfony/process'],
    'installed' => InstalledVersions::isInstalled('symfony/process'),
    'loaded_process' => $denied ? null : (new ReflectionClass(Process::class))->getFileName(),
    'process_install_path' => InstalledVersions::getInstallPath('symfony/process')], JSON_THROW_ON_ERROR)."\n";
