<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Ops;

use Chatom\Plugins\Plugins;
use Illuminate\Foundation\Application;

/** Registers OpsPlugin as its service provider would: in the register phase, before definitions are resolved. */
trait WithOpsPlugin
{
    /** @param  Application  $app */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        Plugins::add($app, OpsPlugin::class);
    }
}
