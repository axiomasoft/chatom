<?php

declare(strict_types=1);

namespace Chatom\Search\Internal\Services;

use Chatom\Channels\Models\Channel;
use Chatom\ChatManager;
use Chatom\Configuration\Config;
use Chatom\Messages\Contracts\MessageRepository;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\PanelRegistry;
use Illuminate\Support\Collection;

/**
 * Channel-scoped message search (F2), a thin read-only evaluator over the
 * configured SearchDriver (ADR-004). The driver is the swap seam: the default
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
    public function __construct(
        private ChatManager $manager,
        private MessageRepository $messages,
        private PanelRegistry $panels,
    ) {}

    /**
     * Search a channel's message bodies, newest first, capped at the configured
     * limit. Results from a scalar-id driver are hydrated through the read
     * repository (panel-aware); results that are already Message models (the
     * DatabaseSearchDriver) pass through untouched.
     *
     * @return Collection<int, Message>
     */
    public function search(Channel $channel, string $query, ?int $limit = null): Collection
    {
        $panel = $this->panelOf($channel);

        $driver = $this->panels->get($panel ?? 'default')->driverOverride('search');

        $results = $this->manager->searchDriver($driver)->search(
            channelId: (string) $channel->getKey(),
            query: $query,
            limit: $this->limit($limit),
        );

        return $this->hydrate(results: $results, panel: $panel);
    }

    /**
     * Normalise a driver's results to Message models: a Message passes through, a
     * scalar id is resolved through the read repository (panel-aware) and dropped
     * when the row no longer exists, so a stale external index never surfaces a
     * phantom hit.
     *
     * @param  Collection<int, mixed>  $results
     * @return Collection<int, Message>
     */
    private function hydrate(Collection $results, ?string $panel): Collection
    {
        return $results
            ->map(function (mixed $result) use ($panel): ?Message {
                if ($result instanceof Message) {
                    return $result;
                }

                if (is_string($result) || is_int($result)) {
                    return $this->messages->find(id: (string) $result, panel: $panel);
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
        return min($limit ?? Config::paginationDefault(), Config::paginationMax());
    }

    /**
     * The panel a channel lives on, read from its discriminator attribute (null
     * for the default panel).
     */
    private function panelOf(Channel $channel): ?string
    {
        $panel = $channel->getAttribute('panel');

        return is_string($panel) ? $panel : null;
    }
}
