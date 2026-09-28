<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage\Tests;

use Chatom\Attachments\AttachmentsServiceProvider;
use Chatom\Attachments\Contracts\AttachmentProbe;
use Chatom\ChatomServiceProvider;
use Chatom\Testkit\PackageTestCase;
use Chatom\VoiceMessage\Testing\FakeAttachmentProbe;
use Chatom\VoiceMessage\VoiceMessageServiceProvider;

abstract class TestCase extends PackageTestCase
{
    protected function chatomProviders(): array
    {
        return [
            ChatomServiceProvider::class,
            AttachmentsServiceProvider::class,
            VoiceMessageServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app->bind(AttachmentProbe::class, FakeAttachmentProbe::class);
    }
}
