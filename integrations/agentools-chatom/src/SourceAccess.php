<?php

declare(strict_types=1);

namespace AgenTools\Chatom;

use AgenTools\Chatom\Contracts\OwnerVisibility;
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

    /**
     * @param list<SourceReference> $sources
     * @return array<string, bool> */
    public function visible(SpaceId $space, ActorRef $viewer, array $sources): array
    {
        $external = $chatom = $result = $channelGrants = [];
        foreach ($sources as $source) {
            $result[$source->key()] = false;

            if ($source->owner !== 'chatom') {
                $external[$source->key()] = $source;

                continue;
            }
            $channel = ChannelId::from($source->channelId());
            $channelGrants[$channel->value] ??= $this->channels->view($space, $channel, $viewer);

            if ($channelGrants[$channel->value]) {
                $chatom[$source->key()] = $source;
            }
        }
        foreach (array_chunk($chatom, 200) as $chunk) {
            // visibilityOf is keyed by message ID, so each query must contain only one channel claim per ID.
            $batches = $occurrences = [];
            foreach ($chunk as $source) {
                $batch = $occurrences[$source->id] ?? 0;
                $occurrences[$source->id] = $batch + 1;
                $batches[$batch][] = $source;
            }
            foreach ($batches as $batch) {
                $visibility = $this->messages->visibilityOf($space, $viewer, array_map(
                    static fn (SourceReference $source): MessageReferenceId => new MessageReferenceId(ChannelId::from($source->channelId()), MessageId::from($source->id)), $batch));
                foreach ($batch as $source) {
                    $result[$source->key()] = ($visibility[$source->id] ?? null) === MessageReadVisibility::Visible;
                }
            }
        }

        if ($external !== []) {
            $grants = $this->owners->visible($space, $viewer, array_values($external));
            foreach ($external as $key => $source) {
                $result[$key] = ($grants[$key] ?? false) === true;
            }
        }

        return $result;
    }
}
