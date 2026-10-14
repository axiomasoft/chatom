<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Outbox;

use Chatom\Plugins\Plugins;
use Illuminate\Foundation\Application;

/** Adds the third-party outbox consumer to the application. */
trait WithAcmeOutbox
{
    /** @param  Application  $app */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        Plugins::add($app, AcmeOutboxPlugin::class);
    }
}
