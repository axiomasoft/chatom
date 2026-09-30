<?php

declare(strict_types=1);

namespace Chatom\Broadcasting;

use Chatom\Attributes\Spi;
use Chatom\Broadcasting\Internal\Drivers\LaravelEchoBroadcastDriver;
use Chatom\Broadcasting\Internal\Drivers\RedisBroadcastDriver;
use Chatom\Broadcasting\Internal\Pipeline\PublishMessageCreated;
use Chatom\Broadcasting\Internal\Pipeline\PublishMutation;
use Chatom\ChatManager;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\LegacyRegistration;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Illuminate\Support\ServiceProvider;

#[Spi(kind: Spi::CALL, since: '1.0')]
final class BroadcastingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach (self::stages() as $stage) {
            LegacyRegistration::stage($this->app, $stage);
        }

        $this->app->resolving(ChatManager::class, static function (ChatManager $manager): void {
            $manager->extend(
                type: 'broadcast',
                name: 'echo',
                factory: static fn (): BroadcastDriver => new LaravelEchoBroadcastDriver,
            );
            $manager->extend(
                type: 'broadcast',
                name: 'redis',
                factory: static fn (): BroadcastDriver => new RedisBroadcastDriver,
            );
        });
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
