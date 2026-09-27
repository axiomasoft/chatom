<?php

declare(strict_types=1);

namespace Chatom\Attachments;

use Chatom\Attachments\Commands\SweepAttachmentsCommand;
use Chatom\Attachments\Drivers\FlysystemStorageDriver;
use Chatom\Attachments\Repositories\EloquentAttachmentStoreRepository;
use Chatom\ChatManager;
use Chatom\Contracts\Attachments\AttachmentStoreRepository;
use Chatom\Contracts\Drivers\StorageDriver;
use Chatom\Plugins\LegacyRegistration;
use Illuminate\Support\ServiceProvider;

final class AttachmentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        config(['chatom-attachments.installed' => true]);

        $this->app->bind(AttachmentStoreRepository::class, EloquentAttachmentStoreRepository::class);

        $this->app->resolving(ChatManager::class, static function (ChatManager $manager): void {
            $manager->extend(
                type: 'storage',
                name: 'flysystem',
                factory: static fn (): StorageDriver => new FlysystemStorageDriver,
            );
        });

        LegacyRegistration::defaultDriver($this->app, 'storage', 'flysystem', coreFallback: 'null');
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadRoutesFrom(__DIR__.'/../routes/api.php');

        if ($this->app->runningInConsole()) {
            $this->commands([SweepAttachmentsCommand::class]);
            $this->publishes([
                __DIR__.'/../database/migrations' => $this->app->databasePath('migrations'),
            ], 'chatom-attachments-migrations');
        }
    }
}
