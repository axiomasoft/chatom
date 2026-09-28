<?php

declare(strict_types=1);

namespace Chatom\Search\Tests;

use Chatom\ChatomServiceProvider;
use Chatom\Search\SearchServiceProvider;
use Chatom\Testkit\PackageTestCase;

abstract class TestCase extends PackageTestCase
{
    protected function chatomProviders(): array
    {
        return [
            ChatomServiceProvider::class,
            SearchServiceProvider::class,
        ];
    }
}
