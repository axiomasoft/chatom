<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Persistence;

use Chatom\Actors\Data\ActorRef;
use Chatom\Forum\Internal\Services\ForumCompanionContext;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Moderation\Internal\Models\ForumFlag;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Messages\Contracts\MessageListingScope;
use Chatom\Messages\Data\MessageReference;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\CursorPaginator;

/** Forum owns flags; core owns the viewer-aware correlated message visibility predicate. */
final readonly class ForumFlagReadRepository
{
    public function __construct(
        private MessageListingScope $messages,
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
     * The open queue of one visible topic. Its derived channel reference is Forum-owned;
     * core correlates both message and channel before flags are cursor-paginated.
     *
     * @return CursorPaginator<int, ForumFlag>
     */
    public function openQueue(string $channelId, ActorRef $viewer, ?string $cursor = null, int $limit = 50): CursorPaginator
    {
        $flag = new ForumFlag;
        $flagsTable = $flag->getTable();
        $keyName = $flag->getKeyName();

        $query = ForumFlag::query()
            ->select("{$flagsTable}.*")
            ->open();

        // Take the reference's SQL type from the owning topic. A derived bound string is not a UUID on PostgreSQL.
        // Limit the scan to message ids in that topic before visibility. Withheld posts stay in the set;
        // constrain() still decides which of them a moderator sees. The cursor stays (created_at, id).
        $messages = resolve(ForumCompanionContext::class)->space()->table('messages');
        $source = ForumFlag::query()->select($flagsTable.'.*')
            ->whereIn($flagsTable.'.message_id', function (Builder $query) use ($messages, $channelId): void {
                $query->from($messages)->select('id')->whereIn(
                    'channel_id',
                    ForumTopic::query()->select('channel_id')->whereKey($channelId),
                );
            })
            ->crossJoinSub(ForumTopic::query()->select('channel_id')->whereKey($channelId), 'forum_flag_topic')
            ->addSelect('forum_flag_topic.channel_id')->toBase();
        $query->fromSub($source, $flagsTable);
        $this->messages->constrain($query->getQuery(), SpaceId::from($this->forumSettings->space), $viewer,
            new MessageReference($flagsTable, 'message_id', 'channel_id'));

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
}
