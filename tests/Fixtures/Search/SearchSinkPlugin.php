<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Search;

use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Search\Data\SearchProjectionDefinition;

final class SearchSinkPlugin implements Plugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest('test.search');
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->searchProjection(new SearchProjectionDefinition('test.search', AtomicSearchSink::class, 1));
    }
}
