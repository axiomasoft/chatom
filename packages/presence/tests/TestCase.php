<?php

declare(strict_types=1);

namespace Chatom\Presence\Tests;

use Chatom\ChatomServiceProvider;
use Chatom\Presence\PresenceServiceProvider;
use Chatom\Testkit\PackageTestCase;

abstract class TestCase extends PackageTestCase
{
    protected function chatomProviders(): array
    {
        return [
            ChatomServiceProvider::class,
            PresenceServiceProvider::class,
        ];
    }
}
