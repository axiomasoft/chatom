<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Support;

use Chatom\Tests\TestCase;
use Illuminate\Foundation\Application;

/**
 * Provider boot compiles panel connections. Isolate before boot, so even a PG
 * sensitivity run cannot make forum migrations write outside this in-memory DB.
 */
abstract class OwnershipTestCase extends TestCase
{
    /** @param Application $app */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]);
        $app['config']->set('chatom-forum.connection', 'testing');
    }
}
