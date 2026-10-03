<?php

declare(strict_types=1);

namespace Acme\ChatomBadge;

use Chatom\Plugins\Plugins;
use Illuminate\Support\ServiceProvider;

final class BadgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Plugins::add($this->app, BadgePlugin::class);
    }
}
