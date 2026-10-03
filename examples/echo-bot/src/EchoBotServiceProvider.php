<?php

declare(strict_types=1);

namespace Acme\EchoBot;

use Chatom\Plugins\Plugins;
use Illuminate\Support\ServiceProvider;

final class EchoBotServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Plugins::add($this->app, EchoBotPlugin::class);
    }
}
