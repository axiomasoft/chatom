<?php

declare(strict_types=1);

namespace Chatom\Poll;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Poll\Diagnostics\Internal\StoredSourcesHealthCheck;
use Chatom\Poll\Internal\PollNode;
use Chatom\Poll\Internal\Repair\PollTallyRebuilder;
use Chatom\Poll\Internal\Schema\PollSchemaComponent;

/** The `chatom.poll` node, its tables and the tally rebuilder. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class PollPlugin implements Plugin
{
    public const string ID = 'chatom.poll';

    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: self::ID, resourceRoot: dirname(__DIR__).'/resources');
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar
            ->schema(PollSchemaComponent::class)
            ->rebuilder(PollTallyRebuilder::class)
            ->healthCheck(StoredSourcesHealthCheck::class)
            ->node(PollNode::definition());
    }
}
