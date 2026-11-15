<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Internal;

use Chatom\Broadcasting\Internal\Drivers\EchoDriverFactory;
use Chatom\Broadcasting\Internal\Drivers\RedisDriverFactory;
use Chatom\Broadcasting\Internal\Pipeline\PublishMessageCreated;
use Chatom\Broadcasting\Internal\Pipeline\PublishMutation;
use Chatom\Broadcasting\Internal\Services\RealtimeOutboxFanout;
use Chatom\Operations\Pipeline\CoreStages;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Outbox\Data\OutboxConsumerDefinition;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\Enums\DriverKind;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;

/** Durable broadcast consumer and transports; core registers it always, the host picks a driver by name. */
final class BroadcastingPlugin implements Plugin
{
    public const string ID = 'chatom.broadcasting';

    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: self::ID);
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar
            ->driver(DriverKind::Broadcast, 'echo', EchoDriverFactory::class)
            ->driver(DriverKind::Broadcast, 'redis', RedisDriverFactory::class)
            ->outboxConsumerDefinition(new OutboxConsumerDefinition('realtime', RealtimeOutboxFanout::class));

        foreach (self::stages() as $stage) {
            $registrar->stage($stage);
        }
    }

    /** @return list<StageDefinition> */
    public static function stages(): array
    {
        $stages = [
            StageDefinition::make('broadcasting.publish-message-created')->for('message.send')->in(Phase::AfterCommit)
                ->effects(Effects::Dispatch)->before(CoreStages::NOTIFY_OFFLINE)->handledBy(PublishMessageCreated::class),
        ];
        foreach ([
            'message.edit' => 'message-updated', 'message.delete' => 'message-deleted',
            'reaction.add' => 'reaction-added', 'reaction.remove' => 'reaction-removed',
            'node.act' => 'extension-updated', 'member.add' => 'member-added',
            'member.remove' => 'member-removed', 'read.mark' => 'messages-read',
            'member.change-role' => 'member-role-changed',
            'pin.add' => 'pin-added', 'pin.remove' => 'pin-removed',
            'channel.update' => 'channel-updated', 'channel.archive' => 'channel-archived',
            'channel.delete' => 'channel-deleted',
        ] as $operation => $event) {
            $operations = match ($operation) {
                'member.add' => [$operation, 'channel.create', 'channel.open-direct'],
                'channel.archive' => [$operation, 'channel.unarchive'],
                default => [$operation],
            };
            $stages[] = StageDefinition::make('broadcasting.publish-'.$event)->for(...$operations)->in(Phase::AfterCommit)
                ->effects(Effects::Dispatch)->before(CoreStages::DISPATCH_EVENTS)->handledBy(PublishMutation::class);
        }

        return $stages;
    }
}
