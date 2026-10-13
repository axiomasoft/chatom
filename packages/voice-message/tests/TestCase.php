<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage\Tests;

use Chatom\Attachments\AttachmentsServiceProvider;
use Chatom\ChatomServiceProvider;
use Chatom\Storage\Enums\MediaKind;
use Chatom\Storage\Internal\MediaProbes;
use Chatom\Testkit\Internal\Providers\TestActorProvider;
use Chatom\Testkit\PackageTestCase;
use Chatom\VoiceMessage\Testing\FakeMediaProbe;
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
        $app['config']->set('chatom.actors.providers', [TestActorProvider::class]);
        $app->bind(MediaProbes::class, static fn ($app): MediaProbes => new MediaProbes($app, [MediaKind::Voice->value => FakeMediaProbe::class]));
    }
}
