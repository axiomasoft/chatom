<?php

declare(strict_types=1);

namespace Chatom\Forum\Tests\Contract;

use Chatom\Attachments\AttachmentsServiceProvider;
use Chatom\ChatomServiceProvider;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\ForumServiceProvider;
use Chatom\Testkit\Contracts\PluginContractTestCase;

final class ForumPluginContractTest extends PluginContractTestCase
{
    protected function plugin(): string
    {
        return ForumPlugin::class;
    }

    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class, AttachmentsServiceProvider::class, ForumServiceProvider::class];
    }

    protected function schemaSpaceId(): string
    {
        return 'forum';
    }
}
