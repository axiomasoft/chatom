<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Tests;

use Chatom\Broadcasting\BroadcastingServiceProvider;
use Chatom\ChatomServiceProvider;
use Chatom\Testkit\PackageTestCase;

abstract class TestCase extends PackageTestCase
{
    protected function chatomProviders(): array
    {
        return [
            ChatomServiceProvider::class,
            BroadcastingServiceProvider::class,
        ];
    }
}
