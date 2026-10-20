<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Tests\Contract;

use Chatom\ChatomServiceProvider;
use Chatom\Testkit\Contracts\PluginContractTestCase;
use Chatom\Webhooks\WebhooksPlugin;
use Chatom\Webhooks\WebhooksServiceProvider;

final class WebhooksPluginContractTest extends PluginContractTestCase
{
    protected function plugin(): string
    {
        return WebhooksPlugin::class;
    }

    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class, WebhooksServiceProvider::class];
    }
}
