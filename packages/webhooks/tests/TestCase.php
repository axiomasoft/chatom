<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Tests;

use Chatom\ChatomServiceProvider;
use Chatom\Testkit\PackageTestCase;
use Chatom\Webhooks\WebhooksServiceProvider;

abstract class TestCase extends PackageTestCase
{
    protected function chatomProviders(): array
    {
        return [
            ChatomServiceProvider::class,
            WebhooksServiceProvider::class,
        ];
    }
}
