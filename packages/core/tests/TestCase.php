<?php

declare(strict_types=1);

namespace Chatom\Core\Tests;

use Chatom\ChatomServiceProvider;
use Chatom\Testkit\Internal\Providers\TestActorProvider;
use Chatom\Testkit\PackageTestCase;

abstract class TestCase extends PackageTestCase
{
    protected function chatomProviders(): array
    {
        return [
            ChatomServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('chatom.actors.providers', [TestActorProvider::class]);
    }
}
