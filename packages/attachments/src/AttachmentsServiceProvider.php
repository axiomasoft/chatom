<?php

declare(strict_types=1);

namespace Chatom\Attachments;

use Chatom\Attachments\Contracts\Internal\AttachmentStoreRepository;
use Chatom\Attachments\Internal\Persistence\EloquentAttachmentStoreRepository;
use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Plugins\Plugins;
use Illuminate\Support\ServiceProvider;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class AttachmentsServiceProvider extends ServiceProvider
{
    public const array CONFIG_SECTIONS = AttachmentsPlugin::CONFIG_SECTIONS;

    public function register(): void
    {
        Plugins::add($this->app, AttachmentsPlugin::class);

        $this->mergeConfigFrom(__DIR__.'/../config/chatom-attachments.php', 'chatom-attachments');

        $this->app->bind(AttachmentStoreRepository::class, EloquentAttachmentStoreRepository::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/chatom-attachments.php' => config_path('chatom-attachments.php')], 'chatom-attachments-config');
        }
    }
}
