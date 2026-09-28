<?php

declare(strict_types=1);

namespace Chatom\Reactions\Internal\Persistence;

use Chatom\Channels\Contracts\ChannelRepository;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Models\Message;
use Chatom\Reactions\Contracts\ReactionRepository;
use Chatom\Reactions\Data\ReactionTransitionContext;
use Chatom\Reactions\Data\ReactionTransitionResult;
use Chatom\Reactions\Enums\ReactionTransitionCode;
use Chatom\Reactions\Models\Reaction;
use Chatom\Spaces\PanelRegistry;
use Chatom\Spaces\PanelTransaction;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;

/**
 * Eloquent-backed reaction store/read, resolved panel-aware (D3/D13). The model
 * class comes from the panel's model map, so rows always land in the right
 * schema. Opens no transactions and dispatches no events.
 */
readonly class EloquentReactionRepository implements ReactionRepository
{
    public function __construct(
        private PanelRegistry $panels,
        private ChannelRepository $channels,
    ) {}

    public function lockReactionTransition(
        string $channelId,
        string $messageId,
        string|int $userId,
        string $emoji,
        ?string $panel = null,
    ): ReactionTransitionContext {
        $channel = $this->channels->lockChannelForSend(channelId: $channelId, panel: $panel);

        $member = $this->member(panel: $panel)->newQuery()
            ->where('channel_id', $channelId)
            ->where('user_id', $userId)
            ->lockForUpdate()
            ->first();

        $message = $this->message(panel: $panel)->newQuery()
            ->whereKey($messageId)
            ->where('channel_id', $channelId)
            ->lockForUpdate()
            ->first();

        $reaction = null;

        if ($message instanceof Message) {
            $reaction = $this->query(panel: $panel)->newQuery()
                ->where('message_id', $messageId)
                ->where('user_id', $userId)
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
            panel: $panel,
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

        $reaction = $this->query(panel: $context->panel);
        $reaction->fill([
            'message_id' => (string) $context->message->getKey(),
            'user_id' => $context->userId,
            'emoji' => $context->emoji,
            'created_at' => now(),
        ]);

        try {
            $reaction->save();
        } catch (UniqueConstraintViolationException $exception) {
            if (! $this->isReactionIdentity($exception)) {
                throw $exception;
            }

            $existing = $this->query(panel: $context->panel)->newQuery()
                ->where('message_id', (string) $context->message->getKey())
                ->where('user_id', $context->userId)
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

        $messageId = (string) $context->message->getKey();
        $summary = $this->summaryFor(messageId: $messageId, panel: $context->panel);

        $context->message->forceFill([
            'reaction_summary' => $summary === [] ? null : $summary,
        ])->save();
    }

    public function add(string $messageId, string|int $userId, string $emoji, ?string $panel = null): Reaction
    {
        return $this->query(panel: $panel)->newQuery()->firstOrCreate(
            attributes: [
                'message_id' => $messageId,
                'user_id' => $userId,
                'emoji' => $emoji,
            ],
            values: [
                'created_at' => now(),
            ],
        );
    }

    public function remove(string $messageId, string|int $userId, string $emoji, ?string $panel = null): bool
    {
        $deleted = $this->query(panel: $panel)->newQuery()
            ->where('message_id', $messageId)
            ->where('user_id', $userId)
            ->where('emoji', $emoji)
            ->delete();

        return $deleted > 0;
    }

    public function forMessage(string $messageId, ?string $panel = null): Collection
    {
        return $this->query(panel: $panel)->newQuery()
            ->where('message_id', $messageId)
            ->get();
    }

    public function summaryFor(string $messageId, ?string $panel = null): array
    {
        return $this->query(panel: $panel)->newQuery()
            ->where('message_id', $messageId)
            ->selectRaw('emoji, count(*) as aggregate')
            ->groupBy('emoji')
            ->pluck('aggregate', 'emoji')
            ->map(fn (int|string $count): int => (int) $count)
            ->all();
    }

    public function ownReactionsForViewer(array $messageIds, string|int $userId, ?string $panel = null): array
    {
        $messageIds = array_values(array_unique(array_filter(
            array_map(static fn (string $id): string => $id, $messageIds),
            static fn (string $id): bool => $id !== '',
        )));

        if ($messageIds === []) {
            return [];
        }

        $own = [];

        $rows = $this->query(panel: $panel)->newQuery()
            ->whereIn('message_id', $messageIds)
            ->where('user_id', $userId)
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
     * A fresh model instance of the panel's bound reaction class. Resolving the
     * class through the panel registry (not a hardcoded ::class) is what makes
     * every operation honour the per-panel table/model map (D3/D13).
     */
    private function query(?string $panel): Reaction
    {
        $resolved = $this->panels->get($panel ?? 'default');

        /** @var class-string<Reaction> $class */
        $class = $resolved->model('reaction');
        $reaction = new $class;
        PanelTransaction::assertSame(panel: $resolved, model: $reaction);

        return $reaction;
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
