<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Bridge;

use AgenTools\Chatom\AssistantProvider;
use AgenTools\Chatom\Contracts\AssistantDirectory;
use AgenTools\Chatom\Data\SourceReference;
use AgenTools\Chatom\Lifecycle\SourceLifecycle;
use AgenTools\Chatom\SourceAccess;
use Chatom\Actors\Data\ActorRef;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Enums\MessageType;
use Chatom\Spaces\Data\SpaceId;

final readonly class BridgeAccess
{
    public function __construct(private SourceAccess $access, private MessageSnapshotReader $messages,
        private AssistantDirectory $assistants, private BridgeScope $scope, private SourceLifecycle $lifecycle) {}

    public function assertSource(?string $tenant, SpaceId $origin, SpaceId $space, string $assistant, SourceReference $source, int $revision): MessageSnapshot
    {
        $this->scope->assert($tenant, $origin, $space);

        if (! isset($this->assistants->resolveMany([$assistant])[$assistant])) {
            throw new BridgeFailure('ASSISTANT_UNAVAILABLE');
        }
        $this->lifecycle->assertOpen($tenant, $origin, $source, $revision);
        $actor = ActorRef::of(AssistantProvider::TYPE, $assistant);

        if (($this->access->visible($origin, $actor, [$source])[$source->key()] ?? false) !== true) {
            throw new BridgeFailure('SOURCE_UNAVAILABLE');
        }
        $message = $this->messages->find($origin, MessageId::from($source->id));

        if (! $message instanceof MessageSnapshot || $message->channel->value !== $source->channelId() || $message->status->isHiddenFromStream()
            || $message->type !== MessageType::Regular || $message->revision !== $revision) {
            throw new BridgeFailure('SOURCE_SUPERSEDED');
        }
        $this->scope->assert($tenant, $origin, $space);

        return $message;
    }
}
