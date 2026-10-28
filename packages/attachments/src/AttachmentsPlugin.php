<?php

declare(strict_types=1);

namespace Chatom\Attachments;

use Chatom\Attachments\Internal\Console\SweepAttachmentsCommand;
use Chatom\Attachments\Internal\Drivers\FlysystemDriverFactory;
use Chatom\Attachments\Internal\ImageNode;
use Chatom\Attachments\Internal\Models\DefaultAttachment;
use Chatom\Attachments\Internal\Pipeline\PersistAttachments;
use Chatom\Attachments\Internal\Pipeline\ValidateAttachments;
use Chatom\Attachments\Internal\Plugin\AttachmentFileSource;
use Chatom\Attachments\Internal\Plugin\AttachmentMessageContribution;
use Chatom\Attachments\Internal\Plugin\AttachmentPurgeMember;
use Chatom\Attachments\Internal\Plugin\AttachmentsCapabilityEvaluator;
use Chatom\Attachments\Internal\Schema\AttachmentsSchemaComponent;
use Chatom\Attachments\Internal\Sections\AttachmentsSection;
use Chatom\Attachments\Internal\Services\AttachmentsSignedUrlCheck;
use Chatom\Attachments\Models\Attachment;
use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Capabilities\Data\CapabilityDefinition;
use Chatom\Diagnostics\Data\HealthCheckDefinition;
use Chatom\Http\RouteContribution;
use Chatom\Operations\Pipeline\CoreStages;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\Data\CommandDefinition;
use Chatom\Plugins\Data\ConfigSectionDefinition;
use Chatom\Plugins\Data\MessageContributorDefinition;
use Chatom\Plugins\Data\PurgeMemberDefinition;
use Chatom\Plugins\Data\SchemaDefinition;
use Chatom\Plugins\Enums\DriverKind;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;

/** Uploads, message attachments, the `attachments` capability and the `chatom.image` node. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class AttachmentsPlugin implements Plugin
{
    public const string ID = 'chatom.attachments';

    public const array CONFIG_SECTIONS = [AttachmentsSection::class];

    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: self::ID, resourceRoot: dirname(__DIR__).'/resources');
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar
            ->configDefinitions(new ConfigSectionDefinition('chatom-attachments', AttachmentsSection::class))
            ->schemaDefinition(new SchemaDefinition('attachments', AttachmentsSchemaComponent::class))
            ->capability(new CapabilityDefinition(
                'attachments',
                AttachmentsCapabilityEvaluator::class,
                defaultEnabled: true,
                diagnosticCode: 'CAP-ATT-001',
                remediation: 'Set chatom.models.attachment to an existing model class or disable attachments on the space.',
            ))
            ->spaceEntity('attachment', 'Attachment', Attachment::class, defaultModel: DefaultAttachment::class)
            ->messageContributorDefinition(new MessageContributorDefinition('attachments', AttachmentMessageContribution::class, fields: []))
            ->messageFiles(AttachmentFileSource::class)
            ->purgeMemberDefinition(new PurgeMemberDefinition('chatom.attachments.purge', AttachmentPurgeMember::class))
            ->stage(StageDefinition::make('attachments.validate')->for('message.send')->in(Phase::Validate)
                ->after(CoreStages::PARSE_MENTIONS)->before(CoreStages::CONTENT_FILTERS)->handledBy(ValidateAttachments::class))
            ->stage(StageDefinition::make('attachments.persist')->for('message.send')->in(Phase::Project)->effects(Effects::Db)
                ->after(CoreStages::PERSIST_MENTIONS)->before(CoreStages::ATTACH_NODES)->requires('attachments')->handledBy(PersistAttachments::class))
            ->node(ImageNode::definition())
            ->driver(DriverKind::Storage, 'flysystem', FlysystemDriverFactory::class, default: true)
            ->routeGroup(new RouteContribution('chatom.attachments.api', dirname(__DIR__).'/routes/api.php'))
            ->healthCheckDefinition(new HealthCheckDefinition('attachments.signed-url', AttachmentsSignedUrlCheck::class))
            ->commandDefinitions(new CommandDefinition('chatom:attachments:sweep', SweepAttachmentsCommand::class));
    }
}
