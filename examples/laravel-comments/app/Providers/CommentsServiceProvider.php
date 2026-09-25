<?php

declare(strict_types=1);

namespace App\Providers;

use App\Chatom\CommentsPanelProvider;
use App\Chatom\HeaderUserResolver;
use App\Chatom\RecordingBroadcastDriver;
use App\Chatom\SiteAPanelProvider;
use App\Chatom\SiteBPanelProvider;
use App\Models\User;
use Chatom\ChatManager;
use Illuminate\Support\ServiceProvider;

final class CommentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(RecordingBroadcastDriver::class);
        $this->registerPanelConnections();
        $this->registerChatomConfig();
    }

    public function boot(): void
    {
        $this->app->make(ChatManager::class)->extend(
            'broadcast',
            'recording',
            fn (): RecordingBroadcastDriver => $this->app->make(RecordingBroadcastDriver::class),
        );
    }

    private function registerPanelConnections(): void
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
        $panels = config('chatom.panels', []);
        $panels = is_array($panels) ? $panels : [];

        config([
            'chatom.panels' => array_values(array_unique([
                ...$panels,
                CommentsPanelProvider::class,
                SiteAPanelProvider::class,
                SiteBPanelProvider::class,
            ])),
            'chatom.user.resolver' => HeaderUserResolver::class,
            'chatom.user.model' => User::class,
        ]);
    }
}
