<?php

declare(strict_types=1);

namespace AgenTools\Chatom;

use AgenTools\Chatom\Contracts\OwnerVisibility;
use AgenTools\Chatom\Contracts\RevisionedOwnerVisibility;
use AgenTools\Chatom\Data\SourceReference;
use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageReferenceId;
use Chatom\Messages\Enums\MessageReadVisibility;
use Chatom\Spaces\Data\SpaceId;

final readonly class SourceAccess
{
    public function __construct(private ChannelAccess $channels, private ViewerMessageReader $messages, private OwnerVisibility $owners) {}

    /** Current external revisions are obtained through the owning display policy, never native row IDs.
     * @param list<SourceReference> $sources
     * @return array<string,?int> */
    public function externalRevisions(SpaceId $space, ActorRef $viewer, array $sources): array
    {
        if (! $this->owners instanceof RevisionedOwnerVisibility) {
            return [];
        }

        $external = [];
        foreach ($sources as $source) {
            if ($source->owner !== 'chatom') {
                $external[$source->key()] = $source;
            }
        }

        return $external === [] ? [] : $this->owners->revisions($space, $viewer, array_values($external));
    }

    /**
     * @param list<SourceReference> $sources
     * @return array<string, bool> */
    public function visible(SpaceId $space, ActorRef $viewer, array $sources): array
    {
        $external = $chatom = $result = $channelGrants = [];
        foreach ($sources as $source) {
            $key = $source->key();
            $result[$key] = false;

            if ($source->owner !== 'chatom') {
                $external[$key] = $source;

                continue;
            }
            $chatom[$key] = $source;
        }

        if ($external !== []) {
            $grants = $this->owners->visible($space, $viewer, array_values($external));
            foreach (array_keys($external) as $key) {
                $result[$key] = ($grants[$key] ?? false) === true;
            }
        }
        // A remote owner call can outlive a native revoke. Check native grants after it returns.
        $references = [];
        foreach ($chatom as $key => $native) {
            $channel = ChannelId::from($native->channelId());
            $channelGrants[$channel->value] ??= $this->channels->view($space, $channel, $viewer);

            if (! $channelGrants[$channel->value]) {
                continue;
            }
            $references[$key] = new MessageReferenceId($channel, MessageId::from($native->id));
        }
        foreach (array_chunk($references, 200, true) as $chunk) {
            // visibilityOf is keyed by message ID, so each query must contain only one channel claim per ID.
            $batches = $occurrences = [];
            foreach ($chunk as $key => $reference) {
                $id = $reference->message->value;
                $batch = $occurrences[$id] ?? 0;
                $occurrences[$id] = $batch + 1;
                $batches[$batch][$key] = $reference;
            }
            foreach ($batches as $batch) {
                $visibility = $this->messages->visibilityOf($space, $viewer, array_values($batch));
                foreach ($batch as $key => $reference) {
                    $result[$key] = ($visibility[$reference->message->value] ?? null) === MessageReadVisibility::Visible;
                }
            }
        }

        return $result;
    }
}
