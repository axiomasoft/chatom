<?php

declare(strict_types=1);

namespace Chatom\Core\Tests;

use Chatom\Http\Enums\EndpointGroup;

/** Core TestCase with every optional HTTP endpoint group switched on (`chatom.route.endpoints`). */
abstract class EndpointsTestCase extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('chatom.route.endpoints', array_column(EndpointGroup::cases(), 'value'));
    }
}
