<?php

declare(strict_types=1);

namespace Chatom\Core\Tests;

use Chatom\ChatomServiceProvider;
use Chatom\Testkit\Internal\Providers\TestActorProvider;
use Chatom\Testkit\PackageTestCase;
use Composer\Autoload\ClassLoader;
use Illuminate\Filesystem\Filesystem;
use ReflectionClass;

use function Orchestra\Testbench\default_skeleton_path;

abstract class TestCase extends PackageTestCase
{
    protected function chatomProviders(): array
    {
        return [
            ChatomServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('chatom.actors.providers', [TestActorProvider::class]);
    }

    private static ?string $skeleton = null;

    /**
     * chatom:install tests publish config/chatom.php into the application and delete it again. The Testbench skeleton under
     * vendor/ is shared by every parallel worker, which then lists a config file that vanishes before it is required. Each
     * process works on its own copy, with the framework's vendor directory linked.
     */
    public static function applicationBasePath(): string
    {
        if (isset($_ENV['APP_BASE_PATH']) || isset($_ENV['TESTBENCH_APP_BASE_PATH'])) {
            return parent::applicationBasePath();
        }

        if (self::$skeleton !== null) {
            return self::$skeleton;
        }

        $files = new Filesystem;
        $source = default_skeleton_path();
        $base = sys_get_temp_dir().'/chatom-core-skeleton-'.getmypid();
        $files->deleteDirectory($base);

        foreach (['app', 'bootstrap', 'config', 'database', 'lang', 'migrations', 'public', 'resources', 'routes'] as $directory) {
            if (is_dir($source.'/'.$directory)) {
                self::copySkeletonDirectory($files, $source.'/'.$directory, $base.'/'.$directory);
            }
        }

        foreach (['storage/app', 'storage/framework/cache', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs', 'bootstrap/cache'] as $directory) {
            $files->ensureDirectoryExists($base.'/'.$directory);
        }

        foreach ($files->glob($base.'/config/chatom.php') as $stale) {
            $files->delete($stale);
        }

        symlink(dirname((string) (new ReflectionClass(ClassLoader::class))->getFileName(), 2), $base.'/vendor');
        register_shutdown_function(static fn () => (new Filesystem)->deleteDirectory($base));

        return self::$skeleton = $base;
    }

    /**
     * Same as Filesystem::copyDirectory(), without bootstrap/cache: whichever worker boots first rewrites the shared skeleton's
     * manifests there, so a file listed by one worker can be replaced before it is copied, and the copy starts with an empty cache.
     */
    private static function copySkeletonDirectory(Filesystem $files, string $from, string $to): void
    {
        $files->ensureDirectoryExists($to);

        foreach ($files->files($from, true) as $file) {
            $files->copy($file->getPathname(), $to.'/'.$file->getFilename());
        }

        foreach ($files->directories($from) as $directory) {
            if (basename($from) === 'bootstrap' && basename($directory) === 'cache') {
                continue;
            }

            self::copySkeletonDirectory($files, $directory, $to.'/'.basename($directory));
        }
    }
}
