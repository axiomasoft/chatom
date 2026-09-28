<?php

declare(strict_types=1);

namespace Chatom\Attachments;

use Chatom\Attachments\Contracts\AttachmentProbe;
use Chatom\Attachments\Contracts\AttachmentStoreRepository;
use Chatom\Attachments\Internal\Console\SweepAttachmentsCommand;
use Chatom\Attachments\Internal\Drivers\FlysystemStorageDriver;
use Chatom\Attachments\Internal\Persistence\EloquentAttachmentStoreRepository;
use Chatom\Attachments\Internal\Pipeline\PersistAttachments;
use Chatom\Attachments\Internal\Pipeline\ValidateAttachments;
use Chatom\Attachments\Internal\Services\NullAttachmentProbe;
use Chatom\Attachments\Legacy\AttachmentMessageContribution;
use Chatom\Attachments\Legacy\AttachmentPanelSchema;
use Chatom\Attachments\Legacy\AttachmentPurgeParticipant;
use Chatom\Attachments\Legacy\AttachmentsCapabilityEvaluator;
use Chatom\Attachments\Models\Attachment;
use Chatom\Capabilities\Enums\Capability;
use Chatom\ChatManager;
use Chatom\Messages\Models\Message;
use Chatom\Messages\Pipeline\AuthorizeSender;
use Chatom\Messages\Pipeline\PersistMentions;
use Chatom\Plugins\LegacyRegistration;
use Chatom\Storage\Contracts\StorageDriver;
use Closure;
use Illuminate\Support\ServiceProvider;

final class AttachmentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/chatom-attachments.php', 'chatom-attachments');
        LegacyRegistration::provideFeature($this->app, 'attachments');
        LegacyRegistration::panelTables($this->app, config('chatom-attachments.table_names', []));
        LegacyRegistration::panelModels($this->app, config('chatom-attachments.models', []));
        LegacyRegistration::panelEntity($this->app, 'attachments', 'Attachment', Attachment::class);
        LegacyRegistration::messageContribution($this->app, AttachmentMessageContribution::class);
        LegacyRegistration::purgeParticipant($this->app, AttachmentPurgeParticipant::class);
        LegacyRegistration::panelSchema($this->app, AttachmentPanelSchema::class);
        LegacyRegistration::capabilityEvaluator($this->app, Capability::Attachments, AttachmentsCapabilityEvaluator::class);
        LegacyRegistration::insertSendPipe($this->app, ValidateAttachments::class, after: AuthorizeSender::class);
        LegacyRegistration::insertSendPipe($this->app, PersistAttachments::class, after: PersistMentions::class);
        LegacyRegistration::extension($this->app, 'chatom.image', ImagePreset::definition());

        if (! $this->app->bound(AttachmentProbe::class)) {
            $this->app->bind(AttachmentProbe::class, NullAttachmentProbe::class);
        }
        Message::resolveRelationUsing('attachments', Closure::bind(static fn (Message $message) => $message->hasMany($message->chatomRelatedModel('attachment'), 'message_id'), null, Message::class));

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
            $this->publishes([__DIR__.'/../config/chatom-attachments.php' => config_path('chatom-attachments.php')], 'chatom-attachments-config');
            $this->publishes([
                __DIR__.'/../database/migrations' => $this->app->databasePath('migrations'),
            ], 'chatom-attachments-migrations');
        }
    }
}
