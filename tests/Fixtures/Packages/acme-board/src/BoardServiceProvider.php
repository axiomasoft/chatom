<?php

declare(strict_types=1);

namespace Acme\Board;

use Chatom\Plugins\Plugins;
use Illuminate\Support\ServiceProvider;

final class BoardServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Plugins::add($this->app, BoardPlugin::class);
    }
}
