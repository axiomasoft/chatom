<?php

declare(strict_types=1);

namespace Chatom\Attachments\Tests\Contract;

use Chatom\Attachments\AttachmentsPlugin;
use Chatom\Attachments\AttachmentsServiceProvider;
use Chatom\ChatomServiceProvider;
use Chatom\Testkit\Contracts\PluginContractTestCase;

final class AttachmentsPluginContractTest extends PluginContractTestCase
{
    protected function plugin(): string
    {
        return AttachmentsPlugin::class;
    }

    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class, AttachmentsServiceProvider::class];
    }
}
