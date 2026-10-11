<?php

declare(strict_types=1);

namespace Chatom\Search\Internal\Drivers;

use Chatom\Capabilities\Contracts\Capabilities;
use Chatom\Messages\Contracts\SearchDriver;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Support\Collection;

/**
 * Zero-infrastructure search backed by the messages table itself: the database
 * is the index, so indexing/removal are no-ops and {@see search()} runs a scoped
 * substring match over message bodies. This is the default driver — it works
 * everywhere with no external service, trading ranking/typo-tolerance for zero
 * setup. Manticore/Meilisearch drivers swap in for richer relevance.
 *
 * Portability over power: the query is a `LIKE %term%` with an explicit
 * `ESCAPE '!'` clause (without it SQLite/PostgreSQL ignore the escaping done by
 * {@see escapeLike()}, dropping legitimate `_`/`%` matches) and a `LOWER(...)`
 * wrapper for case-insensitivity that holds on every supported database. A
 * dedicated PgSearchDriver would still use ILIKE / pg_trgm for ranking and
 * typo-tolerance, but that is a per-engine optimisation, not the portable
 * baseline here.
 *
 * Space-aware on read: the message model is resolved through the default space's
 * model map, so a per-space Message subclass on its own table is searched
 * correctly. Per-space search (a $space argument) is not in the SearchDriver
 * contract — it would resolve the matching space here once added.
 */
final readonly class DatabaseSearchDriver implements SearchDriver
{
    public function __construct(
        private SpaceDefinitions $spaces,
        private Capabilities $capabilities,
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

    /** @return Collection<int, Message> */
    public function search(string $channelId, string $query, int $limit = 20): Collection
    {
        $trimmed = trim($query);

        if ($trimmed === '') {
            return new Collection;
        }

        $model = $this->message();
        $pattern = '%'.$this->escapeLike(value: $trimmed).'%';

        $query = $model->newQuery()->where('channel_id', $channelId);
        $query->getQuery()
            ->whereNotNull('body')
            // Pending and hidden messages are not in history, so they are no hit either.
            ->whereNotIn('status', [MessageStatus::Pending->value, MessageStatus::Hidden->value])
            // An explicit ESCAPE clause is mandatory: without it SQLite and
            // PostgreSQL have no default LIKE escape character, so the `!`
            // produced by escapeLike() would be matched literally and a body
            // containing `_`/`%` (e.g. `file_name`, `50%`) would never match.
            // `LOWER(...)` makes the match portably case-insensitive (notably
            // on PostgreSQL, where LIKE is case-sensitive); typo-tolerance and
            // ranking still belong to a dedicated engine driver. The escape is
            // `!`, not a backslash: `ESCAPE '\'` is a syntax error on MySQL.
            ->whereRaw(
                "LOWER(body) LIKE LOWER(?) ESCAPE '!'",
                [$pattern],
            )
            ->latest('created_at')
            ->orderByDesc($model->getKeyName())
            ->limit($limit);

        if ($this->capabilities->enabled(SpaceId::from('default'), 'attachments')) {
            $query->with('attachments');
        }

        /** @var Collection<int, Message> $results */
        $results = $query->get();

        return $results;
    }

    /**
     * A fresh model instance of the default space's bound message class, so the
     * query lands in the right table/schema.
     */
    private function message(): Message
    {
        /** @var class-string<Message> $class */
        $class = $this->spaces->default()->model('message');

        return new $class;
    }

    /**
     * Escape LIKE wildcards in the user term so a literal `%`/`_` matches itself
     * instead of acting as a wildcard.
     */
    private function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}
