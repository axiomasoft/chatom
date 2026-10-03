<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Tests;

use Acme\ChatomBadge\BadgePlugin;
use Acme\ChatomBadge\BadgeServiceProvider;
use Chatom\ChatomServiceProvider;
use Chatom\Testkit\Contracts\PluginContractTestCase;

final class BadgePluginTest extends PluginContractTestCase
{
    protected function plugin(): string
    {
        return BadgePlugin::class;
    }

    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class, BadgeServiceProvider::class];
    }
}
