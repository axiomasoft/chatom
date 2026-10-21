<?php

declare(strict_types=1);

use Orchestra\Testbench\Foundation\Application;

/**
 * The Testbench application the generators boot: every chatom provider, every first-party package and every optional
 * HTTP endpoint group switched on. Nothing is listed in `chatom.plugins.disabled`, so every package is in the graph.
 *
 * @param  list<string>  $providers
 */
return static function (array $providers): Illuminate\Foundation\Application {
    $resolver = new class extends Application
    {
        protected function resolveApplicationConfiguration($app)
        {
            parent::resolveApplicationConfiguration($app);
            $app['config']->set('chatom.route.endpoints', ['presence', 'typing', 'search']);
        }
    };

    return $resolver::make(options: ['extra' => [
        'providers' => $providers,
        'env' => ['APP_ENV=testing', 'DB_CONNECTION=sqlite', 'DB_DATABASE=:memory:'],
        'dont-discover' => ['*'],
    ]])->createApplication();
};
