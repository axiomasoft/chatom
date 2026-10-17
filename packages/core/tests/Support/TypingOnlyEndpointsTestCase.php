<?php

declare(strict_types=1);

namespace Chatom\Core\Tests\Support;

use Chatom\Core\Tests\TestCase;

/** Core TestCase that enables the `typing` endpoint group only. */
abstract class TypingOnlyEndpointsTestCase extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('chatom.route.endpoints', ['typing']);
    }
}
