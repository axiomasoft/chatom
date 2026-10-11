<?php

declare(strict_types=1);

namespace Chatom\Mentions\Internal\Persistence;

use Chatom\Actors\Data\ActorRef;
use Chatom\Configuration\Data\PaginationLimits;
use Chatom\Members\Models\ChannelMember;
use Chatom\Mentions\Internal\Contracts\MentionRepository;
use Chatom\Mentions\Models\Mention;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Internal\SpaceRegistry;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\Cursor;

/**
 * Eloquent-backed mention read/store, resolved space-aware. The model
 * class comes from the space's model map, so rows always land in the right
 * schema. Opens no transactions and dispatches no events — the write runs inside
 * the send pipeline's surrounding transaction.
 */
final readonly class EloquentMentionRepository implements MentionRepository
{
    public function __construct(
        private SpaceTransactions $transactions,
        private PaginationLimits $pagination,
        private SpaceRegistry $spaces,
    ) {}

    public function storeForMessage(string $messageId, array $userIds, ?string $space = null): void
    {
        $model = $this->query(space: $space);

        foreach (array_unique($userIds) as $userId) {
            $model->newQuery()->firstOrCreate(
                attributes: [
                    'message_id' => $messageId,
                    'actor_type' => $userId->type, 'actor_id' => $userId->id,
                ],
                values: [
                    'created_at' => now(),
                ],
            );
        }
    }

    public function forUser(
        ActorRef $userId,
        ?string $cursor = null,
        int $limit = 50,
        ?string $space = null,
    ): CursorPaginator {
        $limit = min($limit, $this->pagination->maxLimit);

        $model = $this->query(space: $space);

        return $model->newQuery()
            ->where('actor_type', $userId->type)->where('actor_id', $userId->id)
            ->whereIn('message_id', $this->visibleMessageIds(userId: $userId, space: $space))
            ->with('message')
            ->latest('created_at')
            ->orderByDesc($model->getKeyName())
            ->cursorPaginate(
                perPage: $limit,
                cursor: $cursor !== null ? Cursor::fromEncoded($cursor) : null,
            );
    }

    /**
     * A fresh model instance of the space's bound mention class. Resolving the
     * class through the space registry (not a hardcoded::class) is what makes
     * every operation honour the per-space table/model map.
     */
    /**
     * The messages of the channels where the actor holds an active seat — the channels the channel policy lets it
     * view — as a subquery, so the inbox is bounded in SQL and its cursor stays exact. A deleted message stays in, as
     * before: its mention renders without the body.
     *
     * @return Builder<Message>
     */
    private function visibleMessageIds(ActorRef $userId, ?string $space): Builder
    {
        $resolved = $this->spaces->get($space ?? 'default');

        /** @var class-string<Message> $messageClass */
        $messageClass = $resolved->model('message');
        /** @var class-string<ChannelMember> $memberClass */
        $memberClass = $resolved->model('member');
        $message = new $messageClass;

        return $message->newQuery()->withTrashed()->select($message->getKeyName())->whereIn(
            'channel_id',
            (new $memberClass)->newQuery()->select('channel_id')
                ->where('actor_type', $userId->type)->where('actor_id', $userId->id)
                ->whereNull('left_at'),
        );
    }

    private function query(?string $space): Mention
    {
        $resolved = $this->spaces->get($space ?? 'default');

        /** @var class-string<Mention> $class */
        $class = $resolved->model('mention');
        $mention = new $class;
        $this->transactions->assertSame(space: $resolved->spaceId(), model: $mention);

        return $mention;
    }
}
