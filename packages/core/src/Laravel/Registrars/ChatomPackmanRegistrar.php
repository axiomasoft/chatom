<?php

declare(strict_types=1);

namespace Chatom\Laravel\Registrars;

use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\PackmanServiceProvider;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Packman\Schema\Laravel\SchemaServiceProvider;

/** Ensures Packman foundation providers are registered before Chatom registrars execute. */
#[Internal('Package registrar invoked by ChatomServiceProvider.')]
final class ChatomPackmanRegistrar implements PackageRegistrar
{
    public function register(Application $app): void
    {
        foreach ([
            PackmanServiceProvider::class,
            PluginsServiceProvider::class,
            SchemaServiceProvider::class,
        ] as $provider) {
            $app->register($provider);
        }
    }

    public function boot(Application $app): void {}
}
