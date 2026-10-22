<?php

declare(strict_types=1);

use Chatom\Tests\TestCase;
use Illuminate\Filesystem\Filesystem;

it('copies stable skeleton content without traversing a changing bootstrap cache', function (): void {
    $directory = sys_get_temp_dir().'/chatom-root-skeleton-'.getmypid().'-'.bin2hex(random_bytes(8));
    $source = $directory.'/source';
    $base = $directory.'/application';
    $fixture = new Filesystem;
    $fixture->makeDirectory($directory, 0700);

    try {
        $stable = [
            'app/Console/Kernel.php' => '<?php // application kernel',
            'bootstrap/app.php' => '<?php // application bootstrap',
            'bootstrap/providers.php' => '<?php return [];',
            'bootstrap/.metadata' => 'hidden bootstrap data',
            'bootstrap/extra/nested/data.json' => '{"stable":true}',
            'config/app.php' => '<?php return ["name" => "fixture"];',
            'database/migrations/.gitkeep' => '',
            'lang/en/messages.php' => '<?php return [];',
            'migrations/.gitkeep' => '',
            'public/index.php' => '<?php // front controller',
            'resources/views/welcome.blade.php' => 'welcome',
            'routes/web.php' => '<?php // routes',
        ];
        $cache = [
            'services.php' => '<?php // stale service manifest',
            'packages.php' => '<?php // stale package manifest',
            'services.phpvanishing' => 'temporary service manifest',
            'nested/temporary.data' => 'mutable cache data',
            '.gitignore' => '*',
        ];

        foreach ([...$stable, 'config/chatom.php' => '<?php // previously published config'] as $path => $contents) {
            $fixture->ensureDirectoryExists(dirname($source.'/'.$path));
            $fixture->put($source.'/'.$path, $contents);
        }

        foreach ($cache as $path => $contents) {
            $fixture->ensureDirectoryExists(dirname($source.'/bootstrap/cache/'.$path));
            $fixture->put($source.'/bootstrap/cache/'.$path, $contents);
        }
        $fixture->ensureDirectoryExists($source.'/bootstrap/extra/empty');

        $files = new class($source.'/bootstrap') extends Filesystem
        {
            public function __construct(private readonly string $bootstrap) {}

            public function copyDirectory($directory, $destination, $options = null)
            {
                if ($directory === $this->bootstrap.'/cache') {
                    throw new RuntimeException('The mutable bootstrap cache must not be traversed.');
                }

                return parent::copyDirectory($directory, $destination, $options);
            }

            public function copy($path, $target)
            {
                if (str_starts_with($path, $this->bootstrap.'/cache/')) {
                    throw new RuntimeException('Mutable bootstrap cache files must not be copied.');
                }

                if ($path === $this->bootstrap.'/app.php') {
                    unlink($this->bootstrap.'/cache/services.phpvanishing');
                }

                return parent::copy($path, $target);
            }
        };

        (new ReflectionMethod(TestCase::class, 'copySkeleton'))->invoke(null, $files, $source, $base);

        foreach ($stable as $path => $contents) {
            expect($fixture->get($base.'/'.$path))->toBe($contents);
        }

        expect(is_dir($base.'/bootstrap/extra/empty'))->toBeTrue()
            ->and(is_dir($base.'/bootstrap/cache'))->toBeTrue()
            ->and($fixture->allFiles($base.'/bootstrap/cache', hidden: true))->toBeEmpty()
            ->and($fixture->allDirectories($base.'/bootstrap/cache'))->toBeEmpty()
            ->and(file_exists($base.'/config/chatom.php'))->toBeFalse()
            ->and(file_exists($source.'/config/chatom.php'))->toBeTrue()
            ->and(file_exists($source.'/bootstrap/cache/services.phpvanishing'))->toBeFalse();

        unset($cache['services.phpvanishing']);

        foreach ($cache as $path => $contents) {
            expect($fixture->get($source.'/bootstrap/cache/'.$path))->toBe($contents);
        }
    } finally {
        $fixture->deleteDirectory($directory);
    }
});
