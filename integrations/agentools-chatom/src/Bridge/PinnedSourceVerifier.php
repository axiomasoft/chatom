<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Bridge;

use AgenTools\Chatom\Data\SourceReference;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Enums\MessageType;
use Chatom\Spaces\Data\SpaceId;

/**
 * Loads pinned Chatom message snapshots in bounded batches and checks whether a
 * stored snapshot still matches a citation's channel, revision, type, and stream visibility.
 */
final readonly class PinnedSourceVerifier
{
    private const int CHUNK_SIZE = 200;

    public function __construct(
        private MessageSnapshotReader $messages,
    ) {}

    /**
     * Load snapshots for all Chatom-owned references in chunks of 200.
     *
     * @param  iterable<SourceReference>  $references
     * @return array<string, MessageSnapshot>
     */
    public function loadPinnedSnapshots(SpaceId $space, iterable $references): array
    {
        $chatomIds = [];
        foreach ($references as $reference) {
            if ($reference->owner === 'chatom') {
                $chatomIds[$reference->id] = MessageId::from($reference->id);
            }
        }

        $snapshots = [];
        foreach (array_chunk(array_values($chatomIds), self::CHUNK_SIZE) as $chunk) {
            foreach ($this->messages->findMany($space, $chunk) as $snapshot) {
                $snapshots[$snapshot->id->value] = $snapshot;
            }
        }

        return $snapshots;
    }

    /**
     * Whether a Chatom-owned source reference matches the loaded snapshot at the pinned
     * revision and remains a regular message visible in the stream.
     *
     * @param  array<string, MessageSnapshot>  $snapshots
     */
    public function matchesPinnedChatomMessage(SourceReference $reference, int $revision, array $snapshots): bool
    {
        $source = $snapshots[$reference->id] ?? null;

        return $source instanceof MessageSnapshot
            && $source->channel->value === $reference->channel
            && $source->revision === $revision
            && $source->type === MessageType::Regular
            && ! $source->status->isHiddenFromStream();
    }
}
