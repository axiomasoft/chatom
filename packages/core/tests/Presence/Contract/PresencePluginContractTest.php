<?php

declare(strict_types=1);

namespace Chatom\Core\Tests\Presence\Contract;

use Chatom\ChatomServiceProvider;
use Chatom\Presence\Internal\PresencePlugin;
use Chatom\Testkit\Contracts\PluginContractTestCase;

final class PresencePluginContractTest extends PluginContractTestCase
{
    protected function plugin(): string
    {
        return PresencePlugin::class;
    }

    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class];
    }
}
