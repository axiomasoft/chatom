<?php

declare(strict_types=1);

namespace App\Providers;

use App\Chatom\CommentsSpaceProvider;
use App\Chatom\HeaderActorProvider;
use App\Chatom\RecordingBroadcastDriver;
use App\Chatom\RecordingBroadcastPlugin;
use App\Chatom\SiteASpaceProvider;
use App\Chatom\SiteBSpaceProvider;
use App\Models\User;
use Chatom\Plugins\Plugins;
use Illuminate\Support\ServiceProvider;

final class CommentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(RecordingBroadcastDriver::class);
        Plugins::add($this->app, RecordingBroadcastPlugin::class);
        $this->registerSpaceConnections();
        $this->registerChatomConfig();
    }

    private function registerSpaceConnections(): void
    {
        config([
            'database.connections.site_a' => [
                'driver' => 'sqlite',
                'database' => database_path('site_a.sqlite'),
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
            'database.connections.site_b' => [
                'driver' => 'sqlite',
                'database' => database_path('site_b.sqlite'),
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
        ]);
    }

    private function registerChatomConfig(): void
    {
        $spaces = config('chatom.spaces', []);
        $spaces = is_array($spaces) ? $spaces : [];

        config([
            'chatom.spaces' => array_values(array_unique([
                ...$spaces,
                CommentsSpaceProvider::class,
                SiteASpaceProvider::class,
                SiteBSpaceProvider::class,
            ])),
            'chatom.actors.providers' => [HeaderActorProvider::class],
            'chatom.actors.user_model' => User::class,
        ]);
    }
}
