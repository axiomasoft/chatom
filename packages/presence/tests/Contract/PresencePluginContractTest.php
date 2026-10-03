<?php

declare(strict_types=1);

namespace Chatom\Presence\Tests\Contract;

use Chatom\ChatomServiceProvider;
use Chatom\Presence\PresencePlugin;
use Chatom\Presence\PresenceServiceProvider;
use Chatom\Testkit\Contracts\PluginContractTestCase;

final class PresencePluginContractTest extends PluginContractTestCase
{
    protected function plugin(): string
    {
        return PresencePlugin::class;
    }

    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class, PresenceServiceProvider::class];
    }
}
