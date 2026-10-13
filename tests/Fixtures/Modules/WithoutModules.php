<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Modules;

use Illuminate\Foundation\Application;

/**
 * Keeps every module provider installed and lists no module in `chatom.modules`: the host that installed the full
 * package but runs the core only.
 */
trait WithoutModules
{
    /** @param  Application  $app */
    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);
        $app['config']->set('chatom.modules', $this->modules());
    }

    /** @return list<string> */
    protected function modules(): array
    {
        return [];
    }
}
