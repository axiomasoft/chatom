<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Drivers;

use Chatom\Storage\Contracts\DriverFactory;
use Illuminate\Contracts\Container\Container;

final class RecordingPushFactory implements DriverFactory
{
    public function make(Container $container, string $name): object
    {
        return new RecordingPushDriver($name);
    }
}
