<?php

declare(strict_types=1);

namespace Chatom\Attachments;

use Chatom\Attachments\Contracts\AttachmentProbe;
use Chatom\Attachments\Contracts\Internal\AttachmentStoreRepository;
use Chatom\Attachments\Internal\Console\SweepAttachmentsCommand;
use Chatom\Attachments\Internal\Drivers\FlysystemStorageDriver;
use Chatom\Attachments\Internal\ImagePreset;
use Chatom\Attachments\Internal\Persistence\EloquentAttachmentStoreRepository;
use Chatom\Attachments\Internal\Pipeline\PersistAttachments;
use Chatom\Attachments\Internal\Pipeline\ValidateAttachments;
use Chatom\Attachments\Internal\Sections\AttachmentsSection;
use Chatom\Attachments\Internal\Sections\AttachmentStorageSection;
use Chatom\Attachments\Internal\Services\NullAttachmentProbe;
use Chatom\Attachments\Legacy\Internal\AttachmentMessageContribution;
use Chatom\Attachments\Legacy\Internal\AttachmentPurgeMember;
use Chatom\Attachments\Legacy\Internal\AttachmentsCapabilityEvaluator;
use Chatom\Attachments\Legacy\Internal\AttachmentSpaceSchema;
use Chatom\Attachments\Models\Attachment;
use Chatom\Attributes\Spi;
use Chatom\Capabilities\Enums\Capability;
use Chatom\ChatManager;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\LegacyRegistration;
use Chatom\Storage\Contracts\StorageDriver;
use Closure;
use Illuminate\Support\ServiceProvider;

#[Spi(kind: Spi::CALL, since: '1.0')]
final class AttachmentsServiceProvider extends ServiceProvider
{
    public const CONFIG_SECTIONS = [AttachmentsSection::class, AttachmentStorageSection::class];

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/chatom-attachments.php', 'chatom-attachments');
        LegacyRegistration::configSections($this->app, ...self::CONFIG_SECTIONS);
        LegacyRegistration::provideFeature($this->app, 'attachments');
        LegacyRegistration::spaceTables($this->app, config('chatom-attachments.table_names', []));
        LegacyRegistration::spaceModels($this->app, config('chatom-attachments.models', []));
        LegacyRegistration::spaceEntity($this->app, 'attachments', 'Attachment', Attachment::class);
        LegacyRegistration::messageContribution($this->app, AttachmentMessageContribution::class);
        LegacyRegistration::purgeMember($this->app, AttachmentPurgeMember::class);
        LegacyRegistration::spaceSchema($this->app, AttachmentSpaceSchema::class);
        LegacyRegistration::capabilityEvaluator($this->app, Capability::Attachments, AttachmentsCapabilityEvaluator::class);
        LegacyRegistration::stage($this->app, StageDefinition::make('attachments.validate')->for('message.send')->in(Phase::Validate)
            ->after('core.parse-mentions')->before('core.content-filters')->handledBy(ValidateAttachments::class));
        LegacyRegistration::stage($this->app, StageDefinition::make('attachments.persist')->for('message.send')->in(Phase::Project)->effects(Effects::Db)
            ->after('core.persist-mentions')->before('core.attach-nodes')->requires('attachments')->handledBy(PersistAttachments::class));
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
                factory: static fn (): StorageDriver => app(FlysystemStorageDriver::class),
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
