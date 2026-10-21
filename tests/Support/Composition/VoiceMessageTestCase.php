<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Composition;

use Chatom\VoiceMessage\Internal\Probes\FfprobeMediaProbe;
use Chatom\VoiceMessage\Testing\FakeMediaProbe;
use Chatom\VoiceMessage\Tests\TestCase as PackageTestCase;

abstract class VoiceMessageTestCase extends PackageTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app->bind(FfprobeMediaProbe::class, FakeMediaProbe::class);
    }
}
