<?php

declare(strict_types=1);
use Orchestra\Testbench\TestCase;

// A private subprocess of measure-package-budgets.php; product classes must come from the installed archives.
$input = json_decode(base64_decode($argv[1], true), true, flags: JSON_THROW_ON_ERROR);
$started = hrtime(true);
require $input['root'].'/vendor/autoload.php';
require_once __DIR__.'/measure-package-budgets.php';
$mapping = [];
$roots = [];
foreach ($input['packages'] as $slug) {
    $directory = $input['installed'].'/'.$slug;
    $roots[$directory] = '@'.$slug;
    foreach ($input['prefixes'][$slug] as $prefix => $relative) {
        $mapping[$prefix] = $directory.'/'.$relative;
    }
}
uksort($mapping, static fn ($a, $b): int => strlen($b) <=> strlen($a));
spl_autoload_register(static function (string $class) use ($mapping): void {
    if (! str_starts_with($class, 'Chatom\\')) {
        return;
    }
    foreach ($mapping as $prefix => $directory) {
        if (str_starts_with($class, $prefix)) {
            $path = $directory.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';

            if (is_file($path)) {
                require $path;

                return;
            }
        }
    }

    throw new RuntimeException('Product autoload escaped installed profile: '.$class);
}, true, true);

$probe = new class('budget') extends TestCase
{
    protected function getPackageProviders($app): array
    {
        global $input;

        return array_merge(...array_map(static fn ($slug) => $input['providers'][$slug], $input['packages']));
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $app['config']->set('chatom.actors.providers', []);
        $app['config']->set('chatom.route.endpoints', []);
    }

    public function measure(array $roots): array
    {
        $this->setUp();
        $GLOBALS['packageBudgetBootFinished'] = hrtime(true);
        $GLOBALS['packageBudgetBootMemory'] = memory_get_peak_usage(true);
        $app = $this->app;
        global $input;
        $paths = [];
        foreach ($input['packages'] as $slug) {
            $paths[$slug] = $input['installed'].'/'.$slug;
        }

        return packageBudgetRuntimeMetrics($app, $roots, $paths);
    }
};
$deterministic = $probe->measure($roots);
echo json_encode(['deterministic' => $deterministic, 'boot_ms' => ($GLOBALS['packageBudgetBootFinished'] - $started) / 1e6, 'memory_bytes' => $GLOBALS['packageBudgetBootMemory']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
