<?php

declare(strict_types=1);

namespace Chatom\Presence;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Plugins\Plugins;
use Illuminate\Support\ServiceProvider;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class PresenceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Plugins::add($this->app, PresencePlugin::class);
    }
}
