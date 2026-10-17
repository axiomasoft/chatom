<?php

declare(strict_types=1);

namespace Chatom\Core\Tests\Broadcasting\Contract;

use Chatom\Broadcasting\Internal\BroadcastingPlugin;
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
        return [ChatomServiceProvider::class];
    }
}
