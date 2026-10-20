<?php

declare(strict_types=1);

namespace Chatom\Poll\Tests\Contract;

use Chatom\ChatomServiceProvider;
use Chatom\Poll\PollPlugin;
use Chatom\Poll\PollServiceProvider;
use Chatom\Testkit\Contracts\PluginContractTestCase;

final class PollPluginContractTest extends PluginContractTestCase
{
    protected function plugin(): string
    {
        return PollPlugin::class;
    }

    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class, PollServiceProvider::class];
    }
}
