<?php

declare(strict_types=1);

use Orchestra\Testbench\Foundation\Application;

/**
 * The Testbench application the generators boot: every chatom provider, every distribution module and every optional
 * HTTP endpoint group switched on. A module provider reads `chatom.modules` while it registers, so the list is set
 * when the configuration loads.
 *
 * @param  list<string>  $providers
 */
return static function (array $providers): Illuminate\Foundation\Application {
    $resolver = new class extends Application
    {
        protected function resolveApplicationConfiguration($app)
        {
            parent::resolveApplicationConfiguration($app);
            $app['config']->set('chatom.modules', ['chatom.attachments', 'chatom.forum', 'chatom.poll', 'chatom.voice-message', 'chatom.webhooks']);
            $app['config']->set('chatom.route.endpoints', ['presence', 'typing', 'search']);
        }
    };

    return $resolver::make(options: ['extra' => [
        'providers' => $providers,
        'env' => ['APP_ENV=testing', 'DB_CONNECTION=sqlite', 'DB_DATABASE=:memory:'],
        'dont-discover' => ['*'],
    ]])->createApplication();
};
