<?php

declare(strict_types=1);

namespace Chatom\Search\Tests\Contract;

use Chatom\ChatomServiceProvider;
use Chatom\Search\SearchPlugin;
use Chatom\Search\SearchServiceProvider;
use Chatom\Testkit\Contracts\PluginContractTestCase;

final class SearchPluginContractTest extends PluginContractTestCase
{
    protected function plugin(): string
    {
        return SearchPlugin::class;
    }

    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class, SearchServiceProvider::class];
    }
}
