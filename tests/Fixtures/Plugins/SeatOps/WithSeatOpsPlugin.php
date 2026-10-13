<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\SeatOps;

use Chatom\Plugins\Plugins;
use Illuminate\Foundation\Application;

trait WithSeatOpsPlugin
{
    /** @param  Application  $app */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        Plugins::add($app, SeatOpsPlugin::class);
    }
}
