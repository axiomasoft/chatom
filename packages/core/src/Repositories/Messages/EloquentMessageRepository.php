<?php

declare(strict_types=1);

namespace Chatom\Repositories\Messages;

use Chatom\Capabilities\Capability;
use Chatom\Capabilities\CapabilityRegistry;
use Chatom\Contracts\Channels\ChannelRepository;
use Chatom\Contracts\Messages\MessageRepository;
use Chatom\Enums\Messages\MessageStatus;
use Chatom\Enums\Messages\MessageTransitionCode;
use Chatom\Enums\Messages\PositionSource;
use Chatom\Exceptions\Channels\ChannelNotFoundException;
use Chatom\Models\Messages\Message;
use Chatom\Operations\MessageTransitionContext;
use Chatom\Operations\MessageTransitionResult;
use Chatom\Panels\PanelRegistry;
use Chatom\Support\Config;
use Chatom\Support\PanelTransaction;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Pagination\Cursor;

/**
 * Eloquent-backed message store/read, resolved panel-aware (D3/D13). The model
 * class comes from the panel's model map (a per-panel subclass on its own tables,
 * or the shared default Message on chatom_*), so queries and inserts always land
 * in the right schema. Opens no transactions and dispatches no events — that is
 * the Action/Service layer's job.
 */
final readonly class EloquentMessageRepository implements MessageRepository
{
    public function __construct(
        private PanelRegistry $panels,
        private CapabilityRegistry $capabilities,
        private ChannelRepository $channels,
    ) {}

    public function create(array $attributes, ?string $panel = null): Message
    {
        $channelId = (string) ($attributes['channel_id'] ?? '');

        if ($channelId === '') {
            throw new ChannelNotFoundException('Message create requires channel_id.');
        }

        $channel = $this->channels->lockChannelForSend(channelId: $channelId, panel: $panel);
        $next = (int) $channel->getAttribute('next_message_position') + 1;

        $message = $this->query(panel: $panel);
        $message->fill([
            ...$attributes,
            'position' => $next,
            'position_source' => PositionSource::Commit,
            'revision' => 1,
        ]);
        $message->save();

        $channel->forceFill(['next_message_position' => $next])->save();
        $this->channels->projectLastMessageIfNewer(channel: $channel, message: $message);

        return $message;
    }

    public function find(string $id, ?string $panel = null): ?Message
    {
        return $this->query(panel: $panel)->newQuery()->find($id);
    }

    public function findWithTrashed(string $id, ?string $panel = null): ?Message
    {
        return $this->query(panel: $panel)->newQuery()->withTrashed()->find($id);
    }

    public function findByClientMessageId(
        string $channelId,
        string $clientMessageId,
        ?string $panel = null,
        string|int|null $senderId = null,
    ): ?Message {
        return $this->query(panel: $panel)->newQuery()
            ->where('channel_id', $channelId)
            ->where('client_message_id', $clientMessageId)
            ->when($senderId !== null, fn ($query) => $query->where('sender_id', $senderId))
            ->first();
    }

    public function update(Message $message, array $attributes): Message
    {
        $message->fill($attributes);
        $message->save();

        return $message;
    }

    public function softDelete(Message $message): void
    {
        $message->delete();
    }

    public function lockMessageTransition(
        string $channelId,
        string $messageId,
        ?string $panel = null,
    ): MessageTransitionContext {
        $channel = $this->channels->lockChannelForSend(channelId: $channelId, panel: $panel);
        $message = $this->query(panel: $panel)->newQuery()
            ->withTrashed()
            ->whereKey($messageId)
            ->where('channel_id', $channelId)
            ->lockForUpdate()
            ->first();

        return new MessageTransitionContext(
            channel: $channel,
            message: $message,
            panel: $panel,
        );
    }

    public function transitionMessageUpdate(
        MessageTransitionContext $context,
        array $attributes,
        int $expectedRevision,
    ): MessageTransitionResult {
        $message = $context->message;

        if (! $message instanceof Message || $message->trashed()) {
            return MessageTransitionResult::rejected(MessageTransitionCode::InvalidIntent);
        }

        if ((int) $message->revision !== $expectedRevision) {
            return MessageTransitionResult::rejected(MessageTransitionCode::StaleRevision);
        }

        if ($this->alreadyMatches(message: $message, attributes: $attributes)) {
            return MessageTransitionResult::unchanged($message);
        }

        $message->forceFill([
            ...$attributes,
            'revision' => $expectedRevision + 1,
        ]);

        $updated = $message->newQuery()
            ->whereKey($message->getKey())
            ->where('revision', $expectedRevision)
            ->update($message->getAttributes());

        if ($updated !== 1) {
            return MessageTransitionResult::rejected(MessageTransitionCode::StaleRevision);
        }

        return MessageTransitionResult::created($message->fresh() ?? $message);
    }

    public function transitionMessageDelete(MessageTransitionContext $context, int $expectedRevision): MessageTransitionResult
    {
        $message = $context->message;

        if (! $message instanceof Message) {
            return MessageTransitionResult::rejected(MessageTransitionCode::InvalidIntent);
        }

        if ($message->trashed()) {
            return MessageTransitionResult::unchanged($message);
        }

        if ((int) $message->revision !== $expectedRevision) {
            return MessageTransitionResult::rejected(MessageTransitionCode::StaleRevision);
        }

        $updated = $message->newQuery()
            ->whereKey($message->getKey())
            ->where('revision', $expectedRevision)
            ->whereNull('deleted_at')
            ->update([
                'body' => null,
                'content' => null,
                'deleted_at' => now(),
                'revision' => $expectedRevision + 1,
                'updated_at' => now(),
            ]);

        if ($updated !== 1) {
            return MessageTransitionResult::rejected(MessageTransitionCode::StaleRevision);
        }

        return MessageTransitionResult::created($message->newQuery()->withTrashed()->find($message->getKey()) ?? $message);
    }

    public function getHistory(string $channelId, ?string $cursor = null, int $limit = 50, ?string $panel = null): CursorPaginator
    {
        $limit = min($limit, Config::paginationMax());

        $model = $this->query(panel: $panel);
        $resolvedPanel = $this->panels->get($panel ?? 'default');

        $query = $model->newQuery()
            ->where('channel_id', $channelId)
            ->whereNotIn('status', [MessageStatus::Pending->value, MessageStatus::Hidden->value])
            ->orderByDesc('position')
            ->orderByDesc($model->getKeyName());

        if ($this->capabilities->forPanel($resolvedPanel->getId())->allowsRead(Capability::Attachments)) {
            $query->with('attachments');
        }

        return $query->cursorPaginate(
            perPage: $limit,
            cursor: $cursor !== null ? Cursor::fromEncoded($cursor) : null,
        );
    }

    public function latestInChannel(string $channelId, ?string $panel = null): ?Message
    {
        $model = $this->query(panel: $panel);

        return $model->newQuery()
            ->where('channel_id', $channelId)
            ->whereNotIn('status', [MessageStatus::Pending->value, MessageStatus::Hidden->value])
            ->orderByDesc('position')
            ->orderByDesc($model->getKeyName())
            ->first();
    }

    public function countUnread(
        string $channelId,
        string|int $readerId,
        ?int $afterPosition,
        ?string $panel = null,
    ): int {
        $model = $this->query(panel: $panel);

        return $model->newQuery()
            ->where('channel_id', $channelId)
            ->where('sender_id', '!=', $readerId)
            ->where('silent', false)
            ->whereNotIn('status', [MessageStatus::Pending->value, MessageStatus::Hidden->value])
            ->where('position_source', PositionSource::Commit->value)
            ->when($afterPosition !== null, function ($query) use ($afterPosition): void {
                $query->where('position', '>', $afterPosition);
            })
            ->count();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function alreadyMatches(Message $message, array $attributes): bool
    {
        foreach ($attributes as $key => $value) {
            $current = $message->getAttribute($key);

            if (is_array($value) && is_array($current)) {
                if ($value != $current) {
                    return false;
                }

                continue;
            }

            if ($current != $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * A fresh model instance of the panel's bound message class. Resolving the
     * class through the panel registry (not a hardcoded ::class) is what makes
     * every operation honour the per-panel table/model map (D3/D13).
     */
    private function query(?string $panel): Message
    {
        $resolved = $this->panels->get($panel ?? 'default');

        /** @var class-string<Message> $class */
        $class = $resolved->model('message');
        $message = new $class;
        PanelTransaction::assertSame(panel: $resolved, model: $message);

        return $message;
    }
}
