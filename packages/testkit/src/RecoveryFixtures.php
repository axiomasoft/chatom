<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Chatable;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Operations\Internal\Pipeline\OperationContext;
use Chatom\Spaces\PanelRegistry;

function recoveryActor(string $id): Chatable
{
    return new class($id) implements Chatable
    {
        public function __construct(private readonly string $id) {}

        public function getChatomId(): string
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return 'Actor '.$this->id;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

/**
 * @param  list<string>  $memberIds
 */
function recoveryChannel(array $memberIds): Channel
{
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by' => $memberIds[0],
    ]);

    foreach ($memberIds as $userId) {
        ChannelMember::query()->create([
            'channel_id' => $channel->getKey(),
            'user_id' => $userId,
            'channel_role' => MemberRole::Member,
            'joined_at' => now(),
            'notifications' => true,
            'revision' => 1,
        ]);
    }

    return $channel;
}

/**
 * @param  array<string, bool>  $capabilities
 */
function recoveryContext(Chatable $actor, string $channelId, array $capabilities = []): OperationContext
{
    $connection = app(PanelRegistry::class)->get('default')->connectionName();

    return new OperationContext(
        operationId: 'recovery.snapshot',
        panelId: 'default',
        connection: $connection,
        actor: $actor,
        channelId: $channelId,
        capabilities: $capabilities,
    );
}
