<?php

declare(strict_types=1);

/** Run an owning package's affected command with framework defaults in a fresh Testbench skeleton. */
$vendor = getcwd().'/vendor';
require $vendor.'/autoload.php';

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

$files = new Filesystem;
$base = __DIR__.'/../var/quality/clean-testbench-'.getmypid();
$files->ensureDirectoryExists($base);
foreach (['app', 'bootstrap', 'public', 'routes'] as $directory) {
    $source = $vendor.'/orchestra/testbench-core/laravel/'.$directory;

    if (is_dir($source)) {
        $files->copyDirectory($source, $base.'/'.$directory);
    }
}
$files->ensureDirectoryExists($base.'/config');
$files->copyDirectory($vendor.'/laravel/framework/config', $base.'/config');
foreach (['database/migrations', 'storage/framework/cache', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs'] as $directory) {
    $files->ensureDirectoryExists($base.'/'.$directory);
}
$files->ensureDirectoryExists($base.'/bootstrap/cache');
foreach (glob($base.'/bootstrap/cache/*.php') ?: [] as $cache) {
    $files->delete($cache);
}
symlink($vendor, $base.'/vendor');
$prepend = $base.'/environment.php';
file_put_contents($prepend, '<?php $_ENV["APP_BASE_PATH"] = $_ENV["TESTBENCH_APP_BASE_PATH"] = '.var_export($base, true).';');
$process = new Process([PHP_BINARY, '-d', 'auto_prepend_file='.$prepend, ...array_slice($argv, 1)], env: ['TESTBENCH_APP_BASE_PATH' => $base]);
$process->setTimeout(null);

try {
    $process->run(static function (string $type, string $buffer): void {
        fwrite($type === Process::ERR ? STDERR : STDOUT, $buffer);
    });
    $status = $process->getExitCode() ?? 2;
} finally {
    // The runner owns this disposable skeleton; raw logs and detector receipts live outside it.
    $files->deleteDirectory($base);
}
exit($status);
