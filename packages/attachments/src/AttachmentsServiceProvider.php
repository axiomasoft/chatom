<?php

declare(strict_types=1);

namespace Chatom\Attachments;

use Chatom\Attachments\Contracts\AttachmentProbe;
use Chatom\Attachments\Contracts\Internal\AttachmentStoreRepository;
use Chatom\Attachments\Internal\Persistence\EloquentAttachmentStoreRepository;
use Chatom\Attachments\Internal\Services\NullAttachmentProbe;
use Chatom\Attachments\Models\Attachment;
use Chatom\Attributes\Spi;
use Chatom\Messages\Models\Message;
use Chatom\Plugins\Plugins;
use Closure;
use Illuminate\Support\ServiceProvider;
use UnexpectedValueException;

#[Spi(kind: Spi::CALL, since: '1.0')]
final class AttachmentsServiceProvider extends ServiceProvider
{
    public const array CONFIG_SECTIONS = AttachmentsPlugin::CONFIG_SECTIONS;

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/chatom-attachments.php', 'chatom-attachments');
        Plugins::add($this->app, AttachmentsPlugin::class);

        if (! $this->app->bound(AttachmentProbe::class)) {
            $this->app->bind(AttachmentProbe::class, NullAttachmentProbe::class);
        }
        Message::resolveRelationUsing('attachments', Closure::bind(static function (Message $message) {
            $related = $message->chatomRelatedModel('attachment');

            if (! is_a($related, Attachment::class, true)) {
                throw new UnexpectedValueException('Invalid attachment model.');
            }

            return $message->hasMany($related, 'message_id');
        }, null, Message::class));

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
