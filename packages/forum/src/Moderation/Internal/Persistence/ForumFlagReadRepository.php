<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Persistence;

use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Moderation\Internal\Models\ForumFlag;
use Chatom\Messages\MessageVisibility;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Pagination\CursorPaginator;

/**
 * Read side of the forum flag store: the open-flag queue (globally or narrowed to one
 * topic's posts) and the single-flag lookup behind resolve. Opens no transactions and
 * performs no mutations.
 *
 * The queue is the moderator's inbox — only OPEN flags (resolved_at is null) surface;
 * a resolved flag drops out. It is grant-gated at the controller, not here (a
 * repository makes no authorization decision).
 */
final readonly class ForumFlagReadRepository
{
    public function __construct(
        private SpaceDefinitions $spaces,
        private ForumSettings $forumSettings,
    ) {}

    /**
     * A single flag by id, or null when absent — the existence check behind resolve.
     */
    public function find(string $flagId): ?ForumFlag
    {
        $flag = new ForumFlag;

        return $flag->acceptsChatomKey($flagId) ? $flag->newQuery()->whereKey($flagId)->first() : null;
    }

    /**
     * The cursor-paginated OPEN-flag queue, newest first. When $channelId is given the
     * queue is narrowed to the posts of ONE topic channel (the per-topic queue); when null
     * it is the whole open backlog.
     *
     * The topic scope is a JOIN onto the space's messages table on message_id filtered by
     * messages.channel_id — NOT a first-page id list — so a flag on an OLDER post (page 2+)
     * surfaces too. The messages table is resolved through the SpaceDefinitions (never a
     * hardcoded name) so it honours the per-space schema.
     *
     * The joined posts narrow through $visibility: the queue is a moderator read, so the
     * flags of withheld posts stay, and those of deleted posts — shown to nobody — drop out.
     *
     * Cursor-only and cursor-safe: the ordering key stays on the flags table's OWN real
     * columns (forum_flags.created_at DESC, forum_flags.id DESC) — a joined/aliased column
     * is never the cursor key — so cursorPaginate keeps its stable, seekable key.
     *
     * @return CursorPaginator<int, ForumFlag>
     */
    public function openQueue(?string $channelId, MessageVisibility $visibility, ?string $cursor = null, int $limit = 50): CursorPaginator
    {
        $flag = new ForumFlag;
        $flagsTable = $flag->getTable();
        $keyName = $flag->getKeyName();

        $query = ForumFlag::query()
            ->select("{$flagsTable}.*")
            ->open();

        if ($channelId !== null) {
            $messagesTable = $this->messagesTable();

            $query
                ->join(
                    $messagesTable,
                    "{$messagesTable}.id",
                    '=',
                    "{$flagsTable}.message_id",
                )
                ->getQuery()->where("{$messagesTable}.channel_id", $channelId);
            $visibility->constrain($query, $messagesTable);
        }

        return $query
            ->orderByDesc("{$flagsTable}.created_at")
            ->orderByDesc("{$flagsTable}.{$keyName}")
            ->cursorPaginate(perPage: $limit, cursor: $cursor);
    }

    /**
     * Whether a post currently carries any OPEN flag — the "flagged" badge the topic
     * post list shows a moderator. Batched by the caller via openMessageIds; this is the
     * single-post form.
     */
    public function hasOpenFlag(string $messageId): bool
    {
        return ForumFlag::query()->forMessage($messageId)->open()->exists();
    }

    /**
     * The subset of $messageIds that currently carry an OPEN flag, in ONE batched query
     * — the read-path "flagged" badge for a moderator viewing a topic (no per-post N+1).
     *
     * @param  array<int, string>  $messageIds
     * @return array<int, string>
     */
    public function openMessageIds(array $messageIds): array
    {
        $messageIds = array_values(array_unique(array_filter(
            $messageIds,
            static fn (string $id): bool => $id !== '',
        )));

        if ($messageIds === []) {
            return [];
        }

        return ForumFlag::query()
            ->open()
            ->forMessages($messageIds)
            ->distinct()
            ->pluck('message_id')
            ->map(static fn (mixed $id): string => StoredValue::string($id))
            ->values()
            ->all();
    }

    /**
     * The physical name of the forum space's messages table, resolved through the
     * SpaceDefinitions (config('chatom-forum.space')) — the SINGLE source shared with the provider,
     * the per-space models and the side-table migrations, never a hardcoded name.
     */
    private function messagesTable(): string
    {
        return $this->spaces
            ->get(SpaceId::from($this->forumSettings->space))
            ->table('messages');
    }
}
