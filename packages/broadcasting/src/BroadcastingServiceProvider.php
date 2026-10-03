<?php

declare(strict_types=1);

namespace Chatom\Broadcasting;

use Chatom\Attributes\Spi;
use Chatom\Plugins\Plugins;
use Illuminate\Support\ServiceProvider;

#[Spi(kind: Spi::CALL, since: '1.0')]
final class BroadcastingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Plugins::add($this->app, BroadcastingPlugin::class);
    }
}
