<?php

declare(strict_types=1);

namespace Chatom\Reactions\Internal\Persistence;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Models\Message;
use Chatom\Reactions\Internal\Contracts\ReactionRepository;
use Chatom\Reactions\Internal\Data\ReactionTransitionContext;
use Chatom\Reactions\Internal\Data\ReactionTransitionResult;
use Chatom\Reactions\Internal\Enums\ReactionTransitionCode;
use Chatom\Reactions\Models\Reaction;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Internal\SpaceRegistry;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;

/**
 * Eloquent-backed reaction store/read, resolved space-aware (D3/D13). The model
 * class comes from the space's model map, so rows always land in the right
 * schema. Opens no transactions and dispatches no events.
 */
readonly class EloquentReactionRepository implements ReactionRepository
{
    public function __construct(
        private SpaceTransactions $transactions,
        private SpaceRegistry $spaces,
        private ChannelRepository $channels,
    ) {}

    public function lockReactionTransition(
        string $channelId,
        string $messageId,
        ActorRef $userId,
        string $emoji,
        ?string $space = null,
    ): ReactionTransitionContext {
        $channel = $this->channels->lockChannelForSend(channelId: $channelId, space: $space);

        $member = $this->member(space: $space)->newQuery()
            ->where('channel_id', $channelId)
            ->where('user_type', $userId->type)->where('user_id', $userId->id)
            ->lockForUpdate()
            ->first();

        $message = $this->message(space: $space)->newQuery()
            ->whereKey($messageId)
            ->where('channel_id', $channelId)
            ->lockForUpdate()
            ->first();

        $reaction = null;

        if ($message instanceof Message) {
            $reaction = $this->query(space: $space)->newQuery()
                ->where('message_id', $messageId)
                ->where('user_type', $userId->type)->where('user_id', $userId->id)
                ->where('emoji', $emoji)
                ->lockForUpdate()
                ->first();
        }

        return new ReactionTransitionContext(
            channel: $channel,
            member: $member,
            message: $message,
            reaction: $reaction,
            userId: $userId,
            emoji: $emoji,
            space: $space,
        );
    }

    public function transitionReactionAdd(ReactionTransitionContext $context): ReactionTransitionResult
    {
        if (! $context->message instanceof Message) {
            return ReactionTransitionResult::rejected(ReactionTransitionCode::InvalidIntent);
        }

        if ($context->message->trashed()) {
            return ReactionTransitionResult::rejected(ReactionTransitionCode::InvalidIntent);
        }

        if ($context->reaction instanceof Reaction) {
            return ReactionTransitionResult::unchanged($context->reaction);
        }

        $reaction = $this->query(space: $context->space);
        $reaction->fill([
            'message_id' => (string) $context->message->getKey(),
            'user_type' => $context->userId->type, 'user_id' => $context->userId->id,
            'emoji' => $context->emoji,
            'created_at' => now(),
        ]);

        try {
            $reaction->save();
        } catch (UniqueConstraintViolationException $exception) {
            if (! $this->isReactionIdentity($exception)) {
                throw $exception;
            }

            $existing = $this->query(space: $context->space)->newQuery()
                ->where('message_id', (string) $context->message->getKey())
                ->where('user_type', $context->userId->type)->where('user_id', $context->userId->id)
                ->where('emoji', $context->emoji)
                ->first();

            return ReactionTransitionResult::unchanged($existing);
        }

        return ReactionTransitionResult::created($reaction);
    }

    public function transitionReactionRemove(ReactionTransitionContext $context): ReactionTransitionResult
    {
        if (! $context->message instanceof Message) {
            return ReactionTransitionResult::rejected(ReactionTransitionCode::InvalidIntent);
        }

        if (! $context->reaction instanceof Reaction) {
            return ReactionTransitionResult::unchanged();
        }

        $context->reaction->delete();

        return ReactionTransitionResult::created($context->reaction);
    }

    public function projectReactionSummary(ReactionTransitionContext $context): void
    {
        if (! $context->message instanceof Message) {
            return;
        }

        // Only a created transition reaches this projection. The message is already locked;
        // additions had no reaction, removals carry the deleted reaction from the lock context.
        $summary = $context->message->getAttribute('reaction_summary') ?? [];
        $count = ($summary[$context->emoji] ?? 0) + ($context->reaction instanceof Reaction ? -1 : 1);

        if ($count > 0) {
            $summary[$context->emoji] = $count;
        } else {
            unset($summary[$context->emoji]);
        }
        ksort($summary);

        $context->message->forceFill([
            'reaction_summary' => $summary === [] ? null : $summary,
        ])->save();
    }

    public function add(string $messageId, ActorRef $userId, string $emoji, ?string $space = null): Reaction
    {
        return $this->query(space: $space)->newQuery()->firstOrCreate(
            attributes: [
                'message_id' => $messageId,
                'user_type' => $userId->type, 'user_id' => $userId->id,
                'emoji' => $emoji,
            ],
            values: [
                'created_at' => now(),
            ],
        );
    }

    public function remove(string $messageId, ActorRef $userId, string $emoji, ?string $space = null): bool
    {
        $deleted = $this->query(space: $space)->newQuery()
            ->where('message_id', $messageId)
            ->where('user_type', $userId->type)->where('user_id', $userId->id)
            ->where('emoji', $emoji)
            ->delete();

        return $deleted > 0;
    }

    public function forMessage(string $messageId, ?string $space = null): Collection
    {
        return $this->query(space: $space)->newQuery()
            ->where('message_id', $messageId)
            ->get();
    }

    public function summaryFor(string $messageId, ?string $space = null): array
    {
        return $this->query(space: $space)->newQuery()
            ->where('message_id', $messageId)
            ->selectRaw('emoji, count(*) as aggregate')
            ->groupBy('emoji')
            ->pluck('aggregate', 'emoji')
            ->map(fn (int|string $count): int => (int) $count)
            ->all();
    }

    public function ownReactionsForViewer(array $messageIds, ActorRef $userId, ?string $space = null): array
    {
        $messageIds = array_values(array_unique(array_filter(
            array_map(static fn (string $id): string => $id, $messageIds),
            static fn (string $id): bool => $id !== '',
        )));

        if ($messageIds === []) {
            return [];
        }

        $own = [];

        $rows = $this->query(space: $space)->newQuery()
            ->whereIn('message_id', $messageIds)
            ->where('user_type', $userId->type)->where('user_id', $userId->id)
            ->get(['message_id', 'emoji']);

        foreach ($rows as $row) {
            /** @var Reaction $row */
            $own[(string) $row->getAttribute('message_id')][] = (string) $row->getAttribute('emoji');
        }

        return $own;
    }

    private function isReactionIdentity(UniqueConstraintViolationException $exception): bool
    {
        $columns = $this->uniqueViolationColumns($exception);

        if ($columns !== []) {
            sort($columns);

            return $columns === ['emoji', 'message_id', 'user_id'];
        }

        $message = strtolower($exception->getMessage());

        return str_contains($message, 'message_id')
            && str_contains($message, 'user_id')
            && str_contains($message, 'emoji');
    }

    /**
     * @return list<string>
     */
    private function uniqueViolationColumns(UniqueConstraintViolationException $exception): array
    {
        $message = $exception->getPrevious()?->getMessage() ?? $exception->getMessage();

        if (preg_match('#UNIQUE constraint failed: (.+?)(?:\s+\(Connection:|$)#is', $message, $matches) !== 1) {
            return [];
        }

        return array_map(
            static function (string $column): string {
                $parts = explode('.', trim($column));

                return trim($parts[count($parts) - 1]);
            },
            explode(',', $matches[1]),
        );
    }

    /**
     * A fresh model instance of the space's bound reaction class. Resolving the
     * class through the space registry (not a hardcoded ::class) is what makes
     * every operation honour the per-space table/model map (D3/D13).
     */
    private function query(?string $space): Reaction
    {
        $resolved = $this->spaces->get($space ?? 'default');

        /** @var class-string<Reaction> $class */
        $class = $resolved->model('reaction');
        $reaction = new $class;
        $this->transactions->assertSame(space: $resolved->spaceId(), model: $reaction);

        return $reaction;
    }

    private function member(?string $space): ChannelMember
    {
        $resolved = $this->spaces->get($space ?? 'default');

        /** @var class-string<ChannelMember> $class */
        $class = $resolved->model('member');
        $member = new $class;
        $this->transactions->assertSame(space: $resolved->spaceId(), model: $member);

        return $member;
    }

    private function message(?string $space): Message
    {
        $resolved = $this->spaces->get($space ?? 'default');

        /** @var class-string<Message> $class */
        $class = $resolved->model('message');
        $message = new $class;
        $this->transactions->assertSame(space: $resolved->spaceId(), model: $message);

        return $message;
    }
}
