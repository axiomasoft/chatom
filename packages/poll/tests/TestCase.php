<?php

declare(strict_types=1);

namespace Chatom\Poll\Tests;

use Chatom\ChatomServiceProvider;
use Chatom\Poll\PollServiceProvider;
use Chatom\Testkit\PackageTestCase;

abstract class TestCase extends PackageTestCase
{
    protected function chatomProviders(): array
    {
        return [
            ChatomServiceProvider::class,
            PollServiceProvider::class,
        ];
    }
}
