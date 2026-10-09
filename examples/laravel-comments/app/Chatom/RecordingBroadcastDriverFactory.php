<?php

declare(strict_types=1);

namespace App\Chatom;

use Chatom\Storage\Contracts\DriverFactory;
use Illuminate\Contracts\Container\Container;

/** Resolves the shared recording driver so the scenario runner can inspect its events. */
final class RecordingBroadcastDriverFactory implements DriverFactory
{
    public function make(Container $container, string $name): object
    {
        return $container->make(RecordingBroadcastDriver::class);
    }
}
