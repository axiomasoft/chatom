<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Bootstrap;

use Illuminate\Filesystem\Filesystem;
use JsonException;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * A real Laravel host for the bootstrap cache tests (O3.6): a skeleton under `var/bootstrap-cache/<case>` built with
 * `Application::configure()`, booted by the framework's own console kernel in a separate PHP process. Unlike the
 * Testbench application of the test suite, its LoadConfiguration reads `bootstrap/cache/config.php` and its route
 * provider loads `bootstrap/cache/routes-v7.php`, so a cached host is what a deployed application runs.
 *
 * Providers come either from package discovery (`extra.laravel.providers` of the installed `axiomasoft/chatom`) or,
 * with `dont-discover: ['*']`, from an explicit `bootstrap/providers.php` list in the order the package declares.
 * `vendor` links the repository vendor, so the classes are the ones under test.
 */
final readonly class HostApplication
{
    public const string ROOT = 'var/bootstrap-cache';

    /** The first-party packages' plugin ids; a host runs the ones it does not list in `chatom.plugins.disabled`. */
    public const array PACKAGE_IDS = ['chatom.attachments', 'chatom.voice-message', 'chatom.poll', 'chatom.webhooks', 'chatom.forum'];

    /** Fixed so a cached config never depends on the environment of the run. */
    private const string APP_KEY = 'base64:AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=';

    private function __construct(public string $base, private string $repository) {}

    /**
     * A clean host: the case directory is removed first, so no cache of an earlier run survives.
     *
     * @param  list<string>  $packages  the plugin ids of the packages the host runs
     */
    public static function create(string $case, bool $discovery, array $packages): self
    {
        $repository = dirname(__DIR__, 3);
        $base = $repository.'/'.self::ROOT.'/'.$case;
        $files = new Filesystem;
        $files->deleteDirectory($base);

        foreach (['app', 'bootstrap/cache', 'config', 'database', 'resources/views', 'routes', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs'] as $directory) {
            $files->ensureDirectoryExists($base.'/'.$directory);
        }

        if (! symlink($repository.'/vendor', $base.'/vendor')) {
            throw new RuntimeException("Cannot link vendor into {$base}.");
        }

        $files->put($base.'/artisan', <<<'PHP'
            <?php

            require __DIR__.'/vendor/autoload.php';

            exit((require __DIR__.'/bootstrap/app.php')->handleCommand(new Symfony\Component\Console\Input\ArgvInput));
            PHP);
        $files->put($base.'/bootstrap/app.php', <<<'PHP'
            <?php

            use Illuminate\Foundation\Application;
            use Illuminate\Foundation\Configuration\Exceptions;
            use Illuminate\Foundation\Configuration\Middleware;

            return Application::configure(basePath: dirname(__DIR__))
                ->withRouting(web: __DIR__.'/../routes/web.php')
                ->withMiddleware(static function (Middleware $middleware): void {})
                ->withExceptions(static function (Exceptions $exceptions): void {})
                ->create();
            PHP);
        $files->put($base.'/routes/web.php', "<?php\n");
        $files->put($base.'/bootstrap/providers.php', '<?php return '.var_export($discovery ? [] : self::packageProviders($repository), true).";\n");
        $files->put($base.'/composer.json', json_encode(['autoload' => ['psr-4' => ['App\\' => 'app/']], 'extra' => ['laravel' => ['dont-discover' => $discovery ? [] : ['*']]]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");

        $host = new self($base, $repository);
        $host->packages($packages);

        return $host;
    }

    /**
     * The service providers `axiomasoft/chatom` declares for discovery, in its order: what a host without discovery
     * lists itself.
     *
     * @return list<class-string>
     */
    public static function packageProviders(string $repository): array
    {
        $providers = [];
        $manifests = glob($repository.'/packages/*/composer.json') ?: [];
        usort($manifests, static fn (string $a, string $b): int => [basename(dirname($a)) !== 'core', $a] <=> [basename(dirname($b)) !== 'core', $b]);

        foreach ($manifests as $manifest) {
            $json = json_decode((string) file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
            $declared = is_array($json) ? ($json['extra']['laravel']['providers'] ?? []) : [];
            array_push($providers, ...(is_array($declared) ? $declared : []));
        }

        /** @var list<class-string> */
        return array_values(array_unique(array_filter($providers, is_string(...))));
    }

    /**
     * Rewrite the host's `config/chatom.php` so that only `$packages` run; a cached host keeps serving the old value
     * until it is rebuilt.
     *
     * @param  list<string>  $packages  plugin ids of the packages that run
     */
    public function packages(array $packages): void
    {
        $disabled = array_values(array_diff(self::PACKAGE_IDS, $packages));
        (new Filesystem)->put($this->base.'/config/chatom.php', '<?php return '.var_export(['plugins' => ['disabled' => $disabled]], true).";\n");
    }

    /** Run `php artisan …` in the host; a non-zero exit fails with the command's output. */
    public function artisan(string ...$arguments): string
    {
        return $this->run([PHP_BINARY, $this->base.'/artisan', ...$arguments]);
    }

    /**
     * Boot the host's console kernel in a fresh process and describe what it registered (tests/Support/Bootstrap/probe.php).
     *
     * @return array{config_cached: bool, routes_cached: bool, routes: list<string>, commands: list<string>, config: list<string>, bindings: list<string>, listeners: list<string>, migrations: list<string>, registered: list<string>, graph: list<string>, definitions: ?string}
     */
    public function probe(): array
    {
        $out = $this->base.'/probe.json';
        @unlink($out);
        $this->run([PHP_BINARY, __DIR__.'/probe.php', $this->base, $this->repository, $out]);

        try {
            $probe = json_decode((string) file_get_contents($out), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException("Probe of {$this->base} wrote no JSON: {$e->getMessage()}", 0, $e);
        }

        /** @var array{config_cached: bool, routes_cached: bool, routes: list<string>, commands: list<string>, config: list<string>, bindings: list<string>, listeners: list<string>, migrations: list<string>, registered: list<string>, graph: list<string>, definitions: ?string} $probe */
        return $probe;
    }

    /** @param list<string> $command */
    private function run(array $command): string
    {
        $process = new Process($command, $this->base, self::environment($this->base));
        $process->setTimeout(300);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException(sprintf("`%s` exited %s in %s:\n%s\n%s", implode(' ', array_slice($command, 1)), var_export($process->getExitCode(), true), $this->base, $process->getOutput(), $process->getErrorOutput()));
        }

        return $process->getOutput();
    }

    /**
     * The process environment: the variables of the test run that would change the host (phpunit `<env>`, cache path
     * overrides, Testbench markers) are removed, the rest is fixed.
     *
     * @return array<string, string|false>
     */
    private static function environment(string $base): array
    {
        $env = [];

        foreach (array_keys(getenv()) as $name) {
            if (preg_match('/^(APP_|DB_|CACHE_|QUEUE_|SESSION_|LOG_|CHATOM_|TESTBENCH_|LARAVEL_)/', $name) === 1) {
                $env[$name] = false;
            }
        }

        return [
            ...$env,
            'APP_ENV' => 'local',
            'APP_DEBUG' => 'true',
            'APP_KEY' => self::APP_KEY,
            'APP_BASE_PATH' => $base,
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => ':memory:',
            'CACHE_STORE' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'SESSION_DRIVER' => 'array',
            'LOG_CHANNEL' => 'stderr',
            // The skeleton has no App\\Models\\User (auth.providers.users.model); the framework's user model stands in.
            'CHATOM_USER_MODEL' => 'Illuminate\\Foundation\\Auth\\User',
        ];
    }
}
