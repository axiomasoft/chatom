<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Drivers;

use Chatom\Plugins\Plugins;
use Illuminate\Foundation\Application;

/** Registers DriversPlugin as its service provider would: in the register phase, before definitions are resolved. */
trait WithDriversPlugin
{
    /** @param  Application  $app */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        Plugins::add($app, DriversPlugin::class);
    }
}
