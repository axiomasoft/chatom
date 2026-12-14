<?php

declare(strict_types=1);

namespace AgenTools\Chatom;

use AgenTools\Chatom\Bridge\AgentRouteGuard;
use AgenTools\Chatom\Bridge\IncomingConsumer;
use AgenTools\Chatom\Bridge\IncomingDelivery;
use AgenTools\Chatom\Data\IncomingInput;
use AgenTools\Chatom\Lifecycle\InvalidationDelivery;
use AgenTools\Chatom\Lifecycle\LifecyclePurge;
use AgenTools\Chatom\Lifecycle\SourceLifecycle;
use AgenTools\Chatom\Nodes\ActionCodec;
use AgenTools\Chatom\Nodes\ArtifactCodec;
use AgenTools\Chatom\Nodes\CitationCodec;
use AgenTools\Chatom\Nodes\CitationV2ToV3;
use AgenTools\Chatom\Nodes\ReferenceV1ToV2;
use AgenTools\Chatom\Nodes\ResponseCodec;
use AgenTools\Chatom\Schema\AgentRoutesSchema;
use AgenTools\Chatom\Schema\LifecycleSchema;
use AgenTools\Chatom\Stages\AuthorizeDelivery;
use AgenTools\Chatom\Stages\ValidateTranscript;
use Chatom\Agents\Data\AgentDefinition;
use Chatom\Documents\Enums\ReferencePolicy;
use Chatom\Documents\NodeDefinition;
use Chatom\Operations\Pipeline\CoreStages;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Outbox\Data\DeliveryDefinition;
use Chatom\Outbox\Data\OutboxConsumerDefinition;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\Data\PurgeMemberDefinition;
use Chatom\Plugins\Data\SchemaDefinition;
use Chatom\Plugins\PluginRegistrar;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

final class TranscriptPlugin implements ChatomExtension, ExtensionPlugin
{
    public const string ROUTES_SCHEMA_ID = AgentRoutesSchema::COMPONENT_ID;

    public const string CAPTURE_HANDLER_KEY = AgentRouteGuard::CAPTURE_HANDLER_KEY;

    public const array CODECS = ['agentools.ai-citation' => CitationCodec::class, 'agentools.artifact-ref' => ArtifactCodec::class,
        'agentools.action-ref' => ActionCodec::class, 'agentools.response' => ResponseCodec::class];

    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest(id: 'agentools.chatom', requires: ['chatom.core'], resourceRoot: dirname(__DIR__).'/resources');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar->schemaDefinition(new SchemaDefinition('agentools_chatom', LifecycleSchema::class));
        $registrar->schemaDefinition(new SchemaDefinition(self::ROUTES_SCHEMA_ID, AgentRoutesSchema::class));
        $registrar->purgeMemberDefinition(new PurgeMemberDefinition('agentools.chatom.lifecycle', LifecyclePurge::class));
        $registrar->delivery(new DeliveryDefinition(SourceLifecycle::DELIVERY, InvalidationDelivery::class, 1, [1]));
        $registrar->outboxConsumerDefinition(new OutboxConsumerDefinition(IncomingConsumer::KEY, IncomingConsumer::class));
        $registrar->delivery(new DeliveryDefinition(
            IncomingConsumer::KEY,
            IncomingDelivery::class,
            IncomingInput::VERSION_CURRENT,
            [IncomingInput::VERSION_LEGACY, IncomingInput::VERSION_CURRENT],
        ));
        $registrar->agent(new AgentDefinition(
            actorType: AssistantProvider::TYPE,
            handler: AgentRouteGuard::class,
            trigger: AgentRouteGuard::class,
            maxDepth: 1,
            allowedAgentOrigins: [],
            durable: true,
            handlerKey: self::CAPTURE_HANDLER_KEY,
            version: 1,
            supportedVersions: [1],
        ));
        $registrar->stage(StageDefinition::make('agentools.authorize-delivery')->for('message.send')->in(Phase::Reauthorize)
            ->after('agentools.reauthorize-transcript')->handledBy(AuthorizeDelivery::class));
        foreach (self::CODECS as $slug => $codec) {
            $node = NodeDefinition::make($slug)->codec($codec)->reference(ReferencePolicy::Reference)->interactive(TranscriptProjector::class);

            if ($slug === 'agentools.ai-citation') {
                $node = $node->version(3)->upgraders(ReferenceV1ToV2::class, CitationV2ToV3::class);
            } elseif ($slug !== 'agentools.response') {
                $node = $node->version(2)->upgraders(ReferenceV1ToV2::class);
            }
            $registrar->node($node);
        }
        $registrar->stage(StageDefinition::make('agentools.validate-transcript')->for('message.send')->in(Phase::Validate)
            ->after(CoreStages::VALIDATE_CONTENT)->handledBy(ValidateTranscript::class));
        $registrar->stage(StageDefinition::make('agentools.reauthorize-transcript')->for('message.send')->in(Phase::Reauthorize)
            ->after(CoreStages::REAUTHORIZE_SENDER)->handledBy(ValidateTranscript::class));
        $registrar->stage(StageDefinition::make('agentools.validate-edit')->for('message.edit')->in(Phase::Validate)
            ->after(CoreStages::VALIDATE_EDIT)->handledBy(ValidateTranscript::class));
        $registrar->stage(StageDefinition::make('agentools.reauthorize-edit')->for('message.edit')->in(Phase::Reauthorize)
            ->handledBy(ValidateTranscript::class));
    }
}
