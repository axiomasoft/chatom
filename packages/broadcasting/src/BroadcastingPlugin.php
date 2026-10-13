<?php

declare(strict_types=1);

namespace Chatom\Broadcasting;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Broadcasting\Internal\Drivers\EchoDriverFactory;
use Chatom\Broadcasting\Internal\Drivers\RedisDriverFactory;
use Chatom\Broadcasting\Internal\Pipeline\PublishMessageCreated;
use Chatom\Broadcasting\Internal\Pipeline\PublishMutation;
use Chatom\Broadcasting\Internal\Sections\BroadcastingSection;
use Chatom\Broadcasting\Internal\Services\RealtimeOutboxFanout;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\Enums\DriverKind;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;

/** Realtime publication stages and the Echo and Redis broadcast drivers. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class BroadcastingPlugin implements Plugin
{
    public const string ID = 'chatom.broadcasting';

    public const array CONFIG_SECTIONS = [BroadcastingSection::class];

    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: self::ID, resourceRoot: dirname(__DIR__).'/resources');
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar
            ->config(...self::CONFIG_SECTIONS)
            ->driver(DriverKind::Broadcast, 'echo', EchoDriverFactory::class)
            ->driver(DriverKind::Broadcast, 'redis', RedisDriverFactory::class)
            ->outboxConsumer(RealtimeOutboxFanout::class);

        foreach (self::stages() as $stage) {
            $registrar->stage($stage);
        }
    }

    /** @return list<StageDefinition> */
    public static function stages(): array
    {
        $stages = [
            StageDefinition::make('broadcasting.publish-message-created')->for('message.send')->in(Phase::AfterCommit)
                ->effects(Effects::External)->before('core.notify-offline')->handledBy(PublishMessageCreated::class),
        ];

        foreach ([
            'message.edit' => 'message-updated',
            'message.delete' => 'message-deleted',
            'reaction.add' => 'reaction-added',
            'reaction.remove' => 'reaction-removed',
            'node.act' => 'extension-updated',
            'member.add' => 'member-added',
            'member.remove' => 'member-removed',
            'read.mark' => 'messages-read',
        ] as $operation => $event) {
            $operations = $operation === 'member.add' ? [$operation, 'channel.create', 'channel.open-direct'] : [$operation];
            $stages[] = StageDefinition::make('broadcasting.publish-'.$event)->for(...$operations)->in(Phase::AfterCommit)
                ->effects(Effects::External)->before('core.dispatch-events')->handledBy(PublishMutation::class);
        }

        return $stages;
    }
}
