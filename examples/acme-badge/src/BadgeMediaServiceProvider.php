<?php

declare(strict_types=1);

namespace Acme\ChatomBadge;

use Chatom\Plugins\Plugins;
use Illuminate\Support\ServiceProvider;

/** Installs BadgeMediaPlugin; a host lists it instead of the attachments module, never next to it. */
final class BadgeMediaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Plugins::add($this->app, BadgeMediaPlugin::class);
    }
}
