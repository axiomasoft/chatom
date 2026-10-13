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

    /** Whether `chatom.modules` lists this module; an inactive module registers and boots nothing. */
    private bool $active = false;

    public function register(): void
    {
        $this->active = Plugins::module($this->app, AttachmentsPlugin::class);

        if (! $this->active) {
            return;
        }

        $this->mergeConfigFrom(__DIR__.'/../config/chatom-attachments.php', 'chatom-attachments');

        $this->app->bind(AttachmentStoreRepository::class, EloquentAttachmentStoreRepository::class);
    }

    public function boot(): void
    {
        if (! $this->active) {
            return;
        }

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/chatom-attachments.php' => config_path('chatom-attachments.php')], 'chatom-attachments-config');
        }
    }
}
