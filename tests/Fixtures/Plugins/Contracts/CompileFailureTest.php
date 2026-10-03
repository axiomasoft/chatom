<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Contracts;

use Chatom\ChatomServiceProvider;
use Chatom\Testkit\Contracts\PluginContractTestCase;

require_once __DIR__.'/Support.php';

class CompileFailureTest extends PluginContractTestCase
{
    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class, FixtureProvider::class];
    }

    protected function plugin(): string
    {
        return DuplicatePlugin::class;
    }
}
