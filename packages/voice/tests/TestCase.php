<?php

declare(strict_types=1);

namespace Chatom\Voice\Tests;

use Chatom\Contracts\Attachments\AttachmentProbe;
use Chatom\Voice\Testing\FakeAttachmentProbe;
use Orchestra\Testbench\Concerns\WithWorkbench;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    use WithWorkbench;

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);

        $app->bind(AttachmentProbe::class, FakeAttachmentProbe::class);
    }
}
