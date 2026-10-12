<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Persistence;

use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\CursorPaginator;

/**
 * The visibility-aware post-history read for a topic. It exists ONLY to add the
 * moderation VISIBILITY filter (exclude the hidden-from-stream posts — Hidden AND the
 * approval-held Pending — for a non-moderator viewer, keep them for a moderator) that
 * core's MessageService::history — a generic, moderation-agnostic read — deliberately
 * does not carry.
 *
 * Pending joins Hidden as a withheld status (both MessageStatus::isHiddenFromStream):
 * a Pending post is out of the public list exactly like a moderator-hidden one, and
 * surfaces to moderators the same way. Core never assigns Pending itself and the forum
 * approval-hold gate that would is DEFERRED (see the config('chatom-forum.moderation')
 * docblock), so with the shipped defaults nothing is ever Pending — this widening
 * changes NO existing behaviour and is a forward-compatible read.
 *
 * Cursor-stability is the whole point: this mirrors core's EloquentMessageRepository
 * cursor query EXACTLY (channel_id filter, latest('created_at') then key DESC,
 * cursorPaginate) and adds ONLY a `where status` predicate. The cursor KEY is
 * unchanged (created_at + id), so hiding/showing posts filters ROWS without shifting
 * the paging key — a hidden post simply drops out of a page, it never desyncs the
 * cursor.
 *
 * Opens no transactions and performs no mutations. It resolves the space-bound message
 * model through the registry (never a hardcoded ::class), so it honours the per-space
 * table/model map exactly as the core repository does.
 */
final readonly class ForumPostReadRepository
{
    public function __construct(
        private SpaceDefinitions $spaces,
    ) {}

    /**
     * The cursor-paginated post history of a topic channel, newest first, with the
     * hidden-from-stream posts (Hidden AND approval-held Pending) EXCLUDED unless
     * $includeHidden (a moderator sees them). A moderator's page is a superset of a
     * member's page over the SAME cursor key, so paging stays consistent for each viewer.
     *
     * @return CursorPaginator<int, Message>
     */
    public function history(
        string $channelId,
        bool $includeHidden,
        ?string $cursor = null,
        int $limit = 50,
        ?string $space = null,
    ): CursorPaginator {
        $model = $this->messageModel($space);

        return $model->newQuery()
            ->where('channel_id', $channelId)
            ->unless(
                $includeHidden,
                fn (Builder $query) => $query->whereNotIn('status', $this->hiddenStatuses()),
            )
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
            ->where(function (QueryBuilder $query): void {
                $query->whereNotNull('deleted_at')->orWhereIn('status', $this->hiddenStatuses());
            })
            ->get([$model->getKeyName().' as id', 'deleted_at']);

        foreach ($rows as $row) {
            $result[$row->deleted_at !== null ? 'deleted' : 'withheld'][] = StoredValue::string($row->id);
        }

        return $result;
    }

    /**
     * The message statuses withheld from the public stream — Hidden and the
     * approval-held Pending, derived from MessageStatus::isHiddenFromStream so a new
     * moderation-gate status is excluded by construction.
     *
     * @return array<int, string>
     */
    private function hiddenStatuses(): array
    {
        return array_values(array_map(
            static fn (MessageStatus $status): string => $status->value,
            array_filter(
                MessageStatus::cases(),
                static fn (MessageStatus $status): bool => $status->isHiddenFromStream(),
            ),
        ));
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
