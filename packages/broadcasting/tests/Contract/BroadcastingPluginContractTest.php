<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Tests\Contract;

use Chatom\Broadcasting\BroadcastingPlugin;
use Chatom\Broadcasting\BroadcastingServiceProvider;
use Chatom\ChatomServiceProvider;
use Chatom\Testkit\Contracts\PluginContractTestCase;

final class BroadcastingPluginContractTest extends PluginContractTestCase
{
    protected function plugin(): string
    {
        return BroadcastingPlugin::class;
    }

    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class, BroadcastingServiceProvider::class];
    }
}
