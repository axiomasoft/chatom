<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Support;

use Chatom\Tests\TestCase;
use Illuminate\Foundation\Auth\User;

/** Identity extraction boots a complete consumer with an explicit host model in a clean Testbench skeleton. */
abstract class FrozenIdentityTestCase extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('chatom.actors.user_model', User::class);
    }
}
