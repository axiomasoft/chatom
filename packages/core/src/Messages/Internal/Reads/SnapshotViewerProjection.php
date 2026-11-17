<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Reads;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Contracts\MessageViewerProjection;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Data\ViewerMessageState;
use Chatom\Messages\Internal\Persistence\MessageBatchReader;
use Chatom\Spaces\Data\SpaceId;
use InvalidArgumentException;
use Packman\Attributes\Internal;

#[Internal]
final readonly class SnapshotViewerProjection implements MessageViewerProjection
{
    public function __construct(private ReadStorage $storage, private MessageBatchReader $batch, private ActorDirectory $actors, private ViewerStateProjector $projection) {}

    public function forPage(SpaceId $space, ActorRef $viewer, array $messages, ?ChannelId $singleChannel = null): array
    {
        ReadInputs::bounded($messages, MessageSnapshot::class);
        foreach ($messages as $message) {
            if ($singleChannel instanceof ChannelId && $message->channel->value !== $singleChannel->value) {
                throw new InvalidArgumentException('singleChannel must match every page snapshot.');
            }
        }

        if ($messages === []) {
            return [];
        }
        // Legacy internal evaluator owns these models; no model crosses the public snapshot seam.
        $models = $this->batch->findMany(array_map(static fn (MessageSnapshot $message): string => $message->id->value, $messages), $this->storage->spaces->get($space));
        $state = $this->projection->forPage($models, $this->actors->resolve($viewer), $space->value, $singleChannel?->value);

        return array_map(static fn (array $data): ViewerMessageState => new ViewerMessageState($data), $state);
    }
}
