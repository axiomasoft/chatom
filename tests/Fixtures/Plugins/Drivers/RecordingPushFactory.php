<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Drivers;

use Chatom\Plugins\Contracts\DriverFactory;
use Chatom\Plugins\Enums\DriverKind;
use Illuminate\Contracts\Container\Container;

final class RecordingPushFactory implements DriverFactory
{
    public function make(Container $container, DriverKind $kind, string $name): object
    {
        return new RecordingPushDriver($name);
    }
}
