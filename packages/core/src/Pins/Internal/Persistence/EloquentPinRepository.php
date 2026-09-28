<?php

declare(strict_types=1);

namespace Chatom\Pins\Internal\Persistence;

use Chatom\Channels\Contracts\ChannelRepository;
use Chatom\Configuration\Config;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Models\Message;
use Chatom\Pins\Contracts\PinRepository;
use Chatom\Pins\Data\PinTransitionContext;
use Chatom\Pins\Data\PinTransitionResult;
use Chatom\Pins\Enums\PinTransitionCode;
use Chatom\Pins\Models\Pin;
use Chatom\Spaces\PanelRegistry;
use Chatom\Spaces\PanelTransaction;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pagination\Cursor;

/**
 * Eloquent-backed pin store/read, resolved panel-aware (D3/D13). The model class
 * comes from the panel's model map, so rows always land in the right schema. Opens
 * no transactions and dispatches no events.
 */
final readonly class EloquentPinRepository implements PinRepository
{
    public function __construct(
        private PanelRegistry $panels,
        private ChannelRepository $channels,
    ) {}

    public function lockPinTransition(
        string $channelId,
        string $messageId,
        string|int $pinnedBy,
        ?string $panel = null,
    ): PinTransitionContext {
        $channel = $this->channels->lockChannelForSend(channelId: $channelId, panel: $panel);

        $member = $this->member(panel: $panel)->newQuery()
            ->where('channel_id', $channelId)
            ->where('user_id', $pinnedBy)
            ->lockForUpdate()
            ->first();

        $message = $this->message(panel: $panel)->newQuery()
            ->whereKey($messageId)
            ->where('channel_id', $channelId)
            ->lockForUpdate()
            ->first();

        $pin = $this->query(panel: $panel)->newQuery()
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
            panel: $panel,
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

        $pin = $this->query(panel: $context->panel);
        $pin->fill([
            'channel_id' => (string) $context->channel->getKey(),
            'message_id' => (string) $context->message->getKey(),
            'pinned_by' => $context->pinnedBy,
            'pinned_at' => now(),
        ]);

        try {
            $pin->save();
        } catch (UniqueConstraintViolationException $exception) {
            if (! $this->isPinIdentity($exception)) {
                throw $exception;
            }

            $existing = $this->query(panel: $context->panel)->newQuery()
                ->where('channel_id', (string) $context->channel->getKey())
                ->where('message_id', (string) $context->message->getKey())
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

    public function pin(string $channelId, string $messageId, string|int $pinnedBy, ?string $panel = null): Pin
    {
        return $this->query(panel: $panel)->newQuery()->firstOrCreate(
            attributes: [
                'channel_id' => $channelId,
                'message_id' => $messageId,
            ],
            values: [
                'pinned_by' => $pinnedBy,
                'pinned_at' => now(),
            ],
        );
    }

    public function unpin(string $channelId, string $messageId, ?string $panel = null): bool
    {
        $deleted = $this->query(panel: $panel)->newQuery()
            ->where('channel_id', $channelId)
            ->where('message_id', $messageId)
            ->delete();

        return $deleted > 0;
    }

    public function paginateForChannel(
        string $channelId,
        ?string $cursor = null,
        int $limit = 50,
        ?string $panel = null,
    ): CursorPaginator {
        $limit = min($limit, Config::paginationMax());

        $model = $this->query(panel: $panel);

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
     * A fresh model instance of the panel's bound pin class. Resolving the class
     * through the panel registry (not a hardcoded ::class) is what makes every
     * operation honour the per-panel table/model map (D3/D13).
     */
    private function query(?string $panel): Pin
    {
        $resolved = $this->panels->get($panel ?? 'default');

        /** @var class-string<Pin> $class */
        $class = $resolved->model('pin');
        $pin = new $class;
        PanelTransaction::assertSame(panel: $resolved, model: $pin);

        return $pin;
    }

    private function member(?string $panel): ChannelMember
    {
        $resolved = $this->panels->get($panel ?? 'default');

        /** @var class-string<ChannelMember> $class */
        $class = $resolved->model('member');
        $member = new $class;
        PanelTransaction::assertSame(panel: $resolved, model: $member);

        return $member;
    }

    private function message(?string $panel): Message
    {
        $resolved = $this->panels->get($panel ?? 'default');

        /** @var class-string<Message> $class */
        $class = $resolved->model('message');
        $message = new $class;
        PanelTransaction::assertSame(panel: $resolved, model: $message);

        return $message;
    }
}
