<?php

declare(strict_types=1);

namespace Chatom\Pins\Internal\Persistence;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Configuration\Data\PaginationLimits;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Models\Message;
use Chatom\Pins\Internal\Contracts\PinRepository;
use Chatom\Pins\Internal\Data\PinTransitionContext;
use Chatom\Pins\Internal\Data\PinTransitionResult;
use Chatom\Pins\Internal\Enums\PinTransitionCode;
use Chatom\Pins\Models\Pin;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Support\Internal\Values;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pagination\Cursor;

/**
 * Eloquent-backed pin store/read, resolved space-aware (D3/D13). The model class
 * comes from the space's model map, so rows always land in the right schema. Opens
 * no transactions and dispatches no events.
 */
final readonly class EloquentPinRepository implements PinRepository
{
    public function __construct(
        private SpaceTransactions $transactions,
        private PaginationLimits $pagination,
        private SpaceRegistry $spaces,
        private ChannelRepository $channels,
    ) {}

    public function lockPinTransition(
        string $channelId,
        string $messageId,
        ActorRef $pinnedBy,
        ?string $space = null,
    ): PinTransitionContext {
        $channel = $this->channels->lockChannelForSend(channelId: $channelId, space: $space);

        $member = $this->member(space: $space)->newQuery()
            ->where('channel_id', $channelId)
            ->where('user_type', $pinnedBy->type)->where('user_id', $pinnedBy->id)
            ->lockForUpdate()
            ->first();

        $message = $this->message(space: $space)->newQuery()
            ->whereKey($messageId)
            ->where('channel_id', $channelId)
            ->lockForUpdate()
            ->first();

        $pin = $this->query(space: $space)->newQuery()
            ->where('channel_id', $channelId)
            ->where('message_id', $messageId)
            ->lockForUpdate()
            ->first();

        return new PinTransitionContext(
            channel: $channel,
            member: $member,
            message: $message,
            pin: $pin,
            pinnedBy: $pinnedBy,
            space: $space,
        );
    }

    public function transitionPin(PinTransitionContext $context): PinTransitionResult
    {
        if (! $context->message instanceof Message) {
            return PinTransitionResult::rejected(PinTransitionCode::InvalidIntent);
        }

        if ($context->message->trashed()) {
            return PinTransitionResult::rejected(PinTransitionCode::InvalidIntent);
        }

        if ($context->pin instanceof Pin) {
            return PinTransitionResult::unchanged($context->pin);
        }

        $pin = $this->query(space: $context->space);
        $pin->fill([
            'channel_id' => Values::string($context->channel->getKey()),
            'message_id' => Values::string($context->message->getKey()),
            'pinned_by_type' => $context->pinnedBy->type, 'pinned_by_id' => $context->pinnedBy->id,
            'pinned_at' => now(),
        ]);

        try {
            $pin->save();
        } catch (UniqueConstraintViolationException $exception) {
            if (! $this->isPinIdentity($exception)) {
                throw $exception;
            }

            $existing = $this->query(space: $context->space)->newQuery()
                ->where('channel_id', Values::string($context->channel->getKey()))
                ->where('message_id', Values::string($context->message->getKey()))
                ->first();

            return PinTransitionResult::unchanged($existing);
        }

        return PinTransitionResult::created($pin);
    }

    public function transitionUnpin(PinTransitionContext $context): PinTransitionResult
    {
        if (! $context->message instanceof Message) {
            return PinTransitionResult::rejected(PinTransitionCode::InvalidIntent);
        }

        if (! $context->pin instanceof Pin) {
            return PinTransitionResult::unchanged();
        }

        $context->pin->delete();

        return PinTransitionResult::created($context->pin);
    }

    public function pin(string $channelId, string $messageId, ActorRef $pinnedBy, ?string $space = null): Pin
    {
        return $this->query(space: $space)->newQuery()->firstOrCreate(
            attributes: [
                'channel_id' => $channelId,
                'message_id' => $messageId,
            ],
            values: [
                'pinned_by_type' => $pinnedBy->type, 'pinned_by_id' => $pinnedBy->id,
                'pinned_at' => now(),
            ],
        );
    }

    public function unpin(string $channelId, string $messageId, ?string $space = null): bool
    {
        $deleted = $this->query(space: $space)->newQuery()
            ->where('channel_id', $channelId)
            ->where('message_id', $messageId)
            ->delete();

        return $deleted > 0;
    }

    public function paginateForChannel(
        string $channelId,
        ?string $cursor = null,
        int $limit = 50,
        ?string $space = null,
    ): CursorPaginator {
        $limit = min($limit, $this->pagination->maxLimit);

        $model = $this->query(space: $space);

        return $model->newQuery()
            ->where('channel_id', $channelId)
            ->with('message')
            ->latest('pinned_at')
            ->orderByDesc($model->getKeyName())
            ->cursorPaginate(
                perPage: $limit,
                cursor: $cursor !== null ? Cursor::fromEncoded($cursor) : null,
            );
    }

    private function isPinIdentity(UniqueConstraintViolationException $exception): bool
    {
        $columns = $this->uniqueViolationColumns($exception);

        if ($columns !== []) {
            sort($columns);

            return $columns === ['channel_id', 'message_id'];
        }

        $message = strtolower($exception->getMessage());

        return str_contains($message, 'channel_id') && str_contains($message, 'message_id');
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
     * A fresh model instance of the space's bound pin class. Resolving the class
     * through the space registry (not a hardcoded ::class) is what makes every
     * operation honour the per-space table/model map (D3/D13).
     */
    private function query(?string $space): Pin
    {
        $resolved = $this->spaces->get($space ?? 'default');

        /** @var class-string<Pin> $class */
        $class = $resolved->model('pin');
        $pin = new $class;
        $this->transactions->assertSame(space: $resolved->spaceId(), model: $pin);

        return $pin;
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
