<?php

declare(strict_types=1);

namespace Chatom\Repositories\Reactions;

use Chatom\Contracts\Reactions\ReactionRepository;
use Chatom\Models\Reactions\Reaction;
use Chatom\Panels\PanelRegistry;
use Illuminate\Support\Collection;

/**
 * Eloquent-backed reaction store/read, resolved panel-aware (D3/D13). The model
 * class comes from the panel's model map, so rows always land in the right
 * schema. Opens no transactions and dispatches no events.
 */
final readonly class EloquentReactionRepository implements ReactionRepository
{
    public function __construct(
        private PanelRegistry $panels,
    ) {}

    public function add(string $messageId, string|int $userId, string $emoji, ?string $panel = null): Reaction
    {
        return $this->query(panel: $panel)->newQuery()->firstOrCreate(
            attributes: [
                'message_id' => $messageId,
                'user_id' => $userId,
                'emoji' => $emoji,
            ],
            values: [
                'created_at' => now(),
            ],
        );
    }

    public function remove(string $messageId, string|int $userId, string $emoji, ?string $panel = null): bool
    {
        $deleted = $this->query(panel: $panel)->newQuery()
            ->where('message_id', $messageId)
            ->where('user_id', $userId)
            ->where('emoji', $emoji)
            ->delete();

        return $deleted > 0;
    }

    public function forMessage(string $messageId, ?string $panel = null): Collection
    {
        return $this->query(panel: $panel)->newQuery()
            ->where('message_id', $messageId)
            ->get();
    }

    public function summaryFor(string $messageId, ?string $panel = null): array
    {
        return $this->query(panel: $panel)->newQuery()
            ->where('message_id', $messageId)
            ->selectRaw('emoji, count(*) as aggregate')
            ->groupBy('emoji')
            ->pluck('aggregate', 'emoji')
            ->map(fn (int|string $count): int => (int) $count)
            ->all();
    }

    public function ownReactionsForViewer(array $messageIds, string|int $userId, ?string $panel = null): array
    {
        $messageIds = array_values(array_unique(array_filter(
            array_map(static fn (string $id): string => $id, $messageIds),
            static fn (string $id): bool => $id !== '',
        )));

        if ($messageIds === []) {
            return [];
        }

        $own = [];

        $rows = $this->query(panel: $panel)->newQuery()
            ->whereIn('message_id', $messageIds)
            ->where('user_id', $userId)
            ->get(['message_id', 'emoji']);

        foreach ($rows as $row) {
            /** @var Reaction $row */
            $own[(string) $row->getAttribute('message_id')][] = (string) $row->getAttribute('emoji');
        }

        return $own;
    }

    /**
     * A fresh model instance of the panel's bound reaction class. Resolving the
     * class through the panel registry (not a hardcoded ::class) is what makes
     * every operation honour the per-panel table/model map (D3/D13).
     */
    private function query(?string $panel): Reaction
    {
        /** @var class-string<Reaction> $class */
        $class = $this->panels->get($panel ?? 'default')->model('reaction');

        return new $class;
    }
}
