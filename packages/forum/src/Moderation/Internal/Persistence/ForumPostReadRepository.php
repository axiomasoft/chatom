<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Persistence;

use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Messages\MessageVisibility;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\CursorPaginator;

/**
 * The post reads of a topic that depend on who reads: the post history and which of a set of posts a viewer is not
 * shown. Both narrow through MessageVisibility — the stream for a member, the stream plus withheld posts (Hidden, the
 * approval-held Pending) for a moderator of the topic channel — the one rule core's history and every other read use.
 *
 * Cursor-stability: the history keeps core's cursor query shape (channel_id filter, latest('created_at') then key
 * DESC, cursorPaginate) and only narrows rows, so a moderator's page is a superset of a member's page over the SAME
 * cursor key and hiding or restoring a post never desyncs the cursor.
 *
 * Opens no transactions and performs no mutations. It resolves the space-bound message model through the registry
 * (never a hardcoded ::class), so it honours the per-space table/model map exactly as the core repository does.
 */
final readonly class ForumPostReadRepository
{
    public function __construct(
        private SpaceDefinitions $spaces,
    ) {}

    /**
     * The cursor-paginated post history of a topic channel, newest first, of the posts $visibility shows.
     *
     * @return CursorPaginator<int, Message>
     */
    public function history(
        string $channelId,
        MessageVisibility $visibility,
        ?string $cursor = null,
        int $limit = 50,
        ?string $space = null,
    ): CursorPaginator {
        $model = $this->messageModel($space);
        $query = $model->newQuery()->where('channel_id', $channelId);
        $visibility->constrain($query);

        return $query
            ->latest('created_at')
            ->orderByDesc($model->getKeyName())
            ->cursorPaginate(
                perPage: $limit,
                cursor: $cursor,
            );
    }

    /**
     * Which of $messageIds are deleted or held out of the stream, split by reason, in ONE query:
     * `deleted` (soft-deleted, withheld from every viewer) and `withheld` (Pending/Hidden, still
     * shown to a moderator). A visible or unknown id is in neither list.
     *
     * @param  list<string>  $messageIds
     * @return array{deleted: list<string>, withheld: list<string>}
     */
    public function withheldAmong(array $messageIds, ?string $space = null): array
    {
        $result = ['deleted' => [], 'withheld' => []];
        $model = $this->messageModel($space);
        $messageIds = array_values(array_filter(array_unique($messageIds), $model->acceptsChatomKey(...)));

        if ($messageIds === []) {
            return $result;
        }

        $rows = $model->getConnection()->table($model->getTable())
            ->whereIn($model->getKeyName(), $messageIds)
            ->whereNot(static function (QueryBuilder $query): void {
                MessageVisibility::stream()->constrain($query);
            })
            ->get([$model->getKeyName().' as id', 'deleted_at']);

        foreach ($rows as $row) {
            $result[$row->deleted_at !== null ? 'deleted' : 'withheld'][] = StoredValue::string($row->id);
        }

        return $result;
    }

    /**
     * A fresh instance of the space's bound message model — resolved through the space
     * registry, not a hardcoded ::class, so the read lands in the right per-space schema.
     */
    private function messageModel(?string $space): Message
    {
        /** @var class-string<Message> $class */
        $class = $this->spaces->get(SpaceId::from($space ?? 'default'))->model('message');

        return new $class;
    }
}
