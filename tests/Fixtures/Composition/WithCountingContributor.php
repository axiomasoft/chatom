<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Composition;

use Chatom\Plugins\Plugins;
use Illuminate\Foundation\Application;

/** The counting contributor joins the plugins of the application. */
trait WithCountingContributor
{
    /** @param  Application  $app */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        Plugins::add($app, CountingContributorPlugin::class);
    }
}
