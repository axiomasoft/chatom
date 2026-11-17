<?php

declare(strict_types=1);

namespace Chatom;

use Chatom\Http\Internal\Bootstrap\HttpBootstrap;
use Chatom\Laravel\Registrars\ChatomBindingsRegistrar;
use Chatom\Laravel\Registrars\ChatomConfigRegistrar;
use Chatom\Laravel\Registrars\ChatomExtensionRegistrar;
use Chatom\Laravel\Registrars\ChatomPackmanRegistrar;
use Chatom\Laravel\Registrars\ChatomRuntimeRegistrar;
use Chatom\Schema\Internal\Bootstrap\SchemaBootstrap;
use Illuminate\Support\ServiceProvider;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Concerns\RegistersPackageRegistrars;

/**
 * Composition root. register() and boot() delegate to focused PackageRegistrars.
 * CONFIG_SECTIONS and the chatom-config publish group stay on this provider.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class ChatomServiceProvider extends ServiceProvider
{
    use RegistersPackageRegistrars;

    public const array CONFIG_SECTIONS = ChatomConfigRegistrar::SECTIONS;

    /** @var list<class-string> */
    protected const array REGISTRARS = [
        ChatomPackmanRegistrar::class,
        ChatomConfigRegistrar::class,
        ChatomExtensionRegistrar::class,
        ChatomBindingsRegistrar::class,
        ChatomRuntimeRegistrar::class,
    ];

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/chatom.php', 'chatom');
        $this->registerPackageRegistrars();
    }

    public function boot(): void
    {
        $this->bootPackageRegistrars();
        SchemaBootstrap::boot($this->app, __DIR__.'/../database/migrations', function (string $path): void {
            $this->loadMigrationsFrom($path);
        });
        HttpBootstrap::boot($this->app, __DIR__.'/../routes', function (string $path): void {
            $this->loadRoutesFrom($path);
        });

        if ($this->app->runningInConsole()) {
            $this->optimizes(optimize: 'chatom:optimize', clear: 'chatom:clear', key: 'chatom');
            $this->publishes([__DIR__.'/../config/chatom.php' => $this->app->configPath('chatom.php')], 'chatom-config');
            $this->commands(ChatomRuntimeRegistrar::consoleCommands($this->app));
        }
    }
}
