<?php

declare(strict_types=1);

namespace Chatom\Core\Tests\Search\Contract;

use Chatom\ChatomServiceProvider;
use Chatom\Search\Internal\SearchPlugin;
use Chatom\Testkit\Contracts\PluginContractTestCase;

final class SearchPluginContractTest extends PluginContractTestCase
{
    protected function plugin(): string
    {
        return SearchPlugin::class;
    }

    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class];
    }
}
