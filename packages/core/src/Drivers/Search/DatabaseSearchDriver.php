<?php

declare(strict_types=1);

namespace Chatom\Drivers\Search;

use Chatom\Contracts\SearchDriver;
use Chatom\Models\Message;
use Chatom\Panels\PanelRegistry;
use Illuminate\Support\Collection;

/**
 * Zero-infrastructure search backed by the messages table itself: the database
 * is the index, so indexing/removal are no-ops and {@see search()} runs a scoped
 * substring match over message bodies. This is the default driver — it works
 * everywhere with no external service, trading ranking/typo-tolerance for zero
 * setup. Manticore/Meilisearch drivers swap in for richer relevance.
 *
 * Portability over power: the query uses a plain `LIKE %term%`, which every
 * supported database understands. On PostgreSQL this is case-sensitive — a
 * dedicated PgSearchDriver would use ILIKE / pg_trgm, but that is a per-engine
 * optimisation, not the portable baseline here.
 *
 * Panel-aware on read: the message model is resolved through the default panel's
 * model map, so a per-panel Message subclass on its own table is searched
 * correctly. Per-panel search (a $panel argument) is not in the SearchDriver
 * contract — it would resolve the matching panel here once added.
 */
final readonly class DatabaseSearchDriver implements SearchDriver
{
    public function __construct(
        private PanelRegistry $panels,
    ) {}

    public function indexMessage(string $channelId, string $messageId, string $body, array $meta = []): void
    {
        // Intentionally no-op: the messages table is the index. The row already
        // exists, so there is nothing to push to an external engine.
    }

    public function deleteMessage(string $messageId): void
    {
        // Intentionally no-op: removal follows the message row (soft-delete /
        // hard-delete) through Eloquent; there is no separate index to prune.
    }

    public function search(string $channelId, string $query, int $limit = 20): Collection
    {
        $trimmed = trim($query);

        if ($trimmed === '') {
            return new Collection;
        }

        $model = $this->message();

        /** @var Collection<int, Message> $results */
        $results = $model->newQuery()
            ->where('channel_id', $channelId)
            ->whereNotNull('body')
            ->where('body', 'like', '%'.$this->escapeLike(value: $trimmed).'%')
            ->latest('created_at')
            ->orderByDesc($model->getKeyName())
            ->limit($limit)
            ->get();

        return $results;
    }

    /**
     * A fresh model instance of the default panel's bound message class, so the
     * query lands in the right table/schema (D3/D13).
     */
    private function message(): Message
    {
        /** @var class-string<Message> $class */
        $class = $this->panels->default()->model('message');

        return new $class;
    }

    /**
     * Escape LIKE wildcards in the user term so a literal `%`/`_` matches itself
     * instead of acting as a wildcard.
     */
    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
