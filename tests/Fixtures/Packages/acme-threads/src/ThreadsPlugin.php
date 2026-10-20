<?php

declare(strict_types=1);

namespace Acme\Threads;

use Acme\Threads\Internal\Repair\ThreadNodesRebuilder;
use Acme\Threads\Internal\Schema\ThreadsSchemaComponent;
use Acme\Threads\Internal\Sections\ThreadsSection;
use Acme\Threads\Internal\Stages\AttachNode;
use Acme\Threads\Internal\Stages\ValidateDepth;
use Chatom\Capabilities\Data\CapabilityDefinition;
use Chatom\Operations\Pipeline\CoreStages;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;

/**
 * Reply trees over the messages of any channel type the host lists in `acme-threads.channel_types`. The package owns no
 * channel type and no space: a space of another package switches the `acme_threads` capability on, and only then do
 * the tables exist and the stages run.
 */
final class ThreadsPlugin implements Plugin
{
    public const string ID = 'acme.threads';

    public const string CAPABILITY = 'acme_threads';

    public const string VALIDATE_DEPTH = 'acme-threads.validate-depth';

    public const string ATTACH_NODE = 'acme-threads.attach-node';

    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: self::ID);
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar
            ->config(ThreadsSection::class)
            ->capability(new CapabilityDefinition(id: self::CAPABILITY))
            ->schema(ThreadsSchemaComponent::class)
            ->stage(StageDefinition::make(self::VALIDATE_DEPTH)->for('message.send')->in(Phase::Validate)
                ->after(CoreStages::VALIDATE_REFERENCES)->requires(self::CAPABILITY)->handledBy(ValidateDepth::class))
            ->stage(StageDefinition::make(self::ATTACH_NODE)->for('message.send')->in(Phase::Project)
                ->effects(Effects::Db)->requires(self::CAPABILITY)->handledBy(AttachNode::class))
            ->rebuilder(ThreadNodesRebuilder::class);
    }
}
