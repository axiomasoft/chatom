<?php

declare(strict_types=1);

namespace Acme\Demo;

use Illuminate\Support\ServiceProvider;

final class DemoServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->publishes([__DIR__.'/../config/acme-demo.php' => config_path('acme-demo.php')], 'acme-demo-config');
    }
}
