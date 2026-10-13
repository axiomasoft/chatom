<?php

declare(strict_types=1);

namespace Chatom\Tests\Support;

use Illuminate\Support\ServiceProvider;

/**
 * Lists every distribution module in `chatom.modules`. Registered first in testbench.yaml, so the module providers
 * that follow find their ids while they register (Larastan analyses the application with every module on).
 */
final class AllModulesProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->make('config')->set('chatom.modules', ['chatom.attachments', 'chatom.forum', 'chatom.poll', 'chatom.voice-message', 'chatom.webhooks']);
    }
}
