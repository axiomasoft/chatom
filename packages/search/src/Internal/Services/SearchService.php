<?php

declare(strict_types=1);

namespace Chatom\Search\Internal\Services;

use Chatom\Channels\Models\Channel;
use Chatom\ChatManager;
use Chatom\Configuration\Data\PaginationLimits;
use Chatom\Messages\Contracts\MessageLookup;
use Chatom\Messages\MessageVisibility;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Support\Collection;

/**
 * Channel-scoped message search, a thin read-only evaluator over the
 * configured SearchDriver. The driver is the swap seam: the default
 * DatabaseSearchDriver returns already-hydrated Message models straight from the
 * messages table, while a Manticore/Meilisearch driver returns scalar identifiers
 * — this service normalises both shapes to a Collection of Message so the HTTP
 * layer always sees models. No persistence and no Request here; the limit is
 * clamped to the configured maximum exactly like the other read endpoints, and an
 * empty/whitespace query yields an empty collection (the driver already enforces
 * this; the clamp just bounds the breadth).
 */
final readonly class SearchService
{
    /** How many times the configured maximum the driver may be asked for, refilling a page short of withheld hits. */
    private const int REFILL_FACTOR = 8;

    public function __construct(
        private ChatManager $manager,
        private MessageLookup $messages,
        private SpaceDefinitions $spaces,
        private PaginationLimits $pagination,
    ) {}

    /**
     * Search a channel's message bodies, newest first, capped at the configured
     * limit. Results from a scalar-id driver are hydrated through the read
     * repository (space-aware); results that are already Message models (the
     * DatabaseSearchDriver) pass through untouched.
     *
     * @return Collection<int, Message>
     */
    public function search(Channel $channel, string $query, ?int $limit = null): Collection
    {
        $space = $this->spaceOf($channel);

        $driver = $this->spaces->get(SpaceId::from($space))->driverOverride('search');

        /** @var int|string $channelId Persisted channel primary key. */
        $channelId = $channel->getKey();
        $limit = $this->limit($limit);
        $fetch = $this->pagination->maxLimit;
        $ceiling = $fetch * self::REFILL_FACTOR;

        // The driver ranks before visibility is known: the page is cut after the filter, and while withheld or
        // foreign hits leave it short, the driver is asked again for twice as many until it has no more (it returned
        // fewer than asked). So withheld hits ranked first neither shorten the page nor show in its length. A larger
        // answer repeats the ranks already seen, so only the new tail is looked up: the lookups of one request are
        // bounded by REFILL_FACTOR times the configured maximum.
        /** @var Collection<int, Message> $hits */
        $hits = new Collection;
        $seen = 0;

        do {
            $results = $this->manager->searchDriver($driver)->search(
                channelId: (string) $channelId,
                query: $query,
                limit: $fetch,
            );

            // A driver matches by ids (the database driver scans the default space's table): keep only messages of
            // this channel in its own space, so the same ids in another space yield no hit and reveal nothing, and
            // none that history does not show (deleted, pending, hidden) — an external index may still hold them.
            $hits = $hits->concat(
                $this->hydrate(results: $results->slice($seen), space: $space)
                    ->filter(static fn (Message $message): bool => $message->chatomSpaceId() === $channel->chatomSpaceId()
                        && self::sameKey($message->getAttribute('channel_id'), $channelId)
                        && MessageVisibility::stream()->shows($message)),
            );
            $seen = $results->count();
            $exhausted = $seen < $fetch;
            $fetch *= 2;
        } while ($hits->count() < $limit && ! $exhausted && $fetch <= $ceiling);

        return $hits->take($limit)->values();
    }

    /**
     * Normalise a driver's results to Message models: a Message passes through, a
     * scalar id is resolved through the read repository (space-aware) and dropped
     * when the row no longer exists, so a stale external index never surfaces a
     * phantom hit.
     *
     * @param  Collection<int, mixed>  $results
     * @return Collection<int, Message>
     */
    private function hydrate(Collection $results, ?string $space): Collection
    {
        return $results
            ->map(function (mixed $result) use ($space): ?Message {
                if ($result instanceof Message) {
                    return $result;
                }

                if (is_string($result) || is_int($result)) {
                    return $this->messages->find(id: (string) $result, space: $space);
                }

                return null;
            })
            ->filter(static fn (?Message $message): bool => $message instanceof Message)
            ->values();
    }

    /**
     * Clamp the requested limit to the configured maximum, defaulting to the page
     * size when unspecified — the same bound every list endpoint applies.
     */
    private function limit(?int $limit): int
    {
        return $this->pagination->clamp($limit);
    }

    /**
     * The space a channel lives on, read from its discriminator attribute (null
     * for the default space).
     */
    private static function sameKey(mixed $stored, int|string $key): bool
    {
        return (is_int($stored) || is_string($stored)) && (string) $stored === (string) $key;
    }

    private function spaceOf(Channel $channel): string
    {
        return $channel->chatomSpaceId();
    }
}
