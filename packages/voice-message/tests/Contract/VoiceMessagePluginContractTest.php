<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage\Tests\Contract;

use Chatom\Attachments\AttachmentsServiceProvider;
use Chatom\ChatomServiceProvider;
use Chatom\Testkit\Contracts\PluginContractTestCase;
use Chatom\VoiceMessage\VoiceMessagePlugin;
use Chatom\VoiceMessage\VoiceMessageServiceProvider;

final class VoiceMessagePluginContractTest extends PluginContractTestCase
{
    protected function plugin(): string
    {
        return VoiceMessagePlugin::class;
    }

    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class, AttachmentsServiceProvider::class, VoiceMessageServiceProvider::class];
    }
}
