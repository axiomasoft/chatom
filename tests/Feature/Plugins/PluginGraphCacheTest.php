<?php

declare(strict_types=1);

use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Tests\Fixtures\Plugins\Ops\OpsPlugin;
use Chatom\Tests\Fixtures\Plugins\Ops\WithOpsPlugin;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Facade;
use Orchestra\Testbench\Foundation\Application;

uses(WithOpsPlugin::class);

beforeEach(function (): void {
    $this->graphCacheRoot = sys_get_temp_dir().'/chatom-plugin-graph-'.bin2hex(random_bytes(8));
    mkdir($this->graphCacheRoot.'/cache', 0755, true);
    // config:cache builds a fresh application from bootstrap/app.php: delegate to the Testbench skeleton.
    file_put_contents($this->graphCacheRoot.'/app.php', '<?php return require '.var_export(dirname((new ReflectionClass(Application::class))->getFileName(), 3).'/laravel/bootstrap/app.php', true).';');
    app()->useBootstrapPath($this->graphCacheRoot);
});

afterEach(function (): void {
    (new Filesystem)->deleteDirectory($this->graphCacheRoot);
});

it('caches config and the plugin graph, then loads them without instantiating a plugin', function (): void {
    $this->artisan('config:cache')->assertExitCode(0);
    // The fresh application config:cache boots makes itself the global container; restore the test application.
    Container::setInstance($this->app);
    Facade::setFacadeApplication($this->app);
    $this->artisan('chatom:optimize')->assertExitCode(0);

    expect(is_file($this->app->getCachedConfigPath()))->toBeTrue()
        ->and(is_file(app(DefinitionsLoader::class)->cache()->path()))->toBeTrue();

    OpsPlugin::$instances = 0;
    $definitions = app(DefinitionsLoader::class)->load();

    expect(OpsPlugin::$instances)->toBe(0)
        ->and(array_filter($definitions->plugins->operationOwners, static fn (string $owner): bool => $owner === 'test.ops'))->toBe(['ops.touch' => 'test.ops'])
        ->and($definitions->pipelines->get('ops.touch')->stages)->not->toBeEmpty();
});

it('misses the cache when chatom.plugins.disabled changes', function (): void {
    $this->artisan('chatom:optimize')->assertExitCode(0);
    $loader = app(DefinitionsLoader::class);
    $cached = (require $loader->cache()->path())['fingerprint'];

    config(['chatom.plugins.disabled' => ['test.ops']]);
    OpsPlugin::$instances = 0;
    $definitions = $loader->load();

    expect(OpsPlugin::$instances)->toBe(1)
        ->and($definitions->plugins->disabled)->toBe(['test.ops'])
        ->and(array_filter($definitions->plugins->operationOwners, static fn (string $owner): bool => $owner === 'test.ops'))->toBe([])
        ->and(fn () => $definitions->pipelines->get('ops.touch'))->toThrow(LogicException::class)
        ->and($loader->cache()->graph($definitions->plugins->key))->toBeNull()
        ->and((require $loader->cache()->path())['fingerprint'])->toBe($cached);
});

it('refuses an unknown disabled plugin id at compile time', function (): void {
    config(['chatom.plugins.disabled' => ['test.nope']]);

    expect(fn () => app(DefinitionsLoader::class)->load())->toThrow(InvalidPluginGraphException::class, 'PLUGIN_UNKNOWN_DISABLED test.nope');
});
