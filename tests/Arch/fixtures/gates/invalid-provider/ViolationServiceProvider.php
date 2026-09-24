<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Fixtures\Gates\InvalidProvider;

use Illuminate\Support\ServiceProvider;

final class ViolationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config.php', 'demo');
        $this->loadRoutesFrom(__DIR__.'/routes.php');
    }

    public function boot(): void {}
}
