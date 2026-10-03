<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Contracts;

use Acme\LeakyPlugin\LeakyPlugin;
use Chatom\ChatomServiceProvider;
use Chatom\Testkit\Contracts\PluginContractTestCase;

require_once __DIR__.'/../LeakyPlugin/LeakyPlugin.php';

require_once __DIR__.'/Support.php';

class NamespaceFailureTest extends PluginContractTestCase
{
    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class, FixtureProvider::class];
    }

    protected function plugin(): string
    {
        return LeakyPlugin::class;
    }
}
