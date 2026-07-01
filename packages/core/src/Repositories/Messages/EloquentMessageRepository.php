<?php

declare(strict_types=1);

namespace Chatom\Repositories\Messages;

use Chatom\Contracts\Messages\MessageRepository;
use Chatom\Models\Messages\Message;
use Chatom\Panels\PanelRegistry;
use Chatom\Support\Config;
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
    ) {}

    public function create(array $attributes, ?string $panel = null): Message
    {
        $message = $this->query(panel: $panel);
        $message->fill($attributes);
        $message->save();

        return $message;
    }

    public function find(string $id, ?string $panel = null): ?Message
    {
        return $this->query(panel: $panel)->newQuery()->find($id);
    }

    public function findByClientMessageId(string $channelId, string $clientMessageId, ?string $panel = null): ?Message
    {
        return $this->query(panel: $panel)->newQuery()
            ->where('channel_id', $channelId)
            ->where('client_message_id', $clientMessageId)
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

    public function getHistory(string $channelId, ?string $cursor = null, int $limit = 50, ?string $panel = null): CursorPaginator
    {
        $limit = min($limit, Config::paginationMax());

        $model = $this->query(panel: $panel);

        return $model->newQuery()
            ->with('attachments')
            ->where('channel_id', $channelId)
            ->latest('created_at')
            ->orderByDesc($model->getKeyName())
            ->cursorPaginate(
                perPage: $limit,
                cursor: $cursor !== null ? Cursor::fromEncoded($cursor) : null,
            );
    }

    public function latestInChannel(string $channelId, ?string $panel = null): ?Message
    {
        $model = $this->query(panel: $panel);

        return $model->newQuery()
            ->where('channel_id', $channelId)
            ->latest('created_at')
            ->orderByDesc($model->getKeyName())
            ->first();
    }

    public function countUnread(
        string $channelId,
        string|int $readerId,
        ?string $afterMessageId,
        ?string $panel = null,
    ): int {
        $model = $this->query(panel: $panel);

        return $model->newQuery()
            ->where('channel_id', $channelId)
            ->where('sender_id', '!=', $readerId)
            ->where('silent', false)
            ->when($afterMessageId !== null, function ($query) use ($afterMessageId, $panel): void {
                $cursor = $this->find(id: $afterMessageId, panel: $panel);

                if ($cursor === null) {
                    return;
                }

                $query->where('created_at', '>', $cursor->getAttribute('created_at'));
            })
            ->count();
    }

    /**
     * A fresh model instance of the panel's bound message class. Resolving the
     * class through the panel registry (not a hardcoded ::class) is what makes
     * every operation honour the per-panel table/model map (D3/D13).
     */
    private function query(?string $panel): Message
    {
        /** @var class-string<Message> $class */
        $class = $this->panels->get($panel ?? 'default')->model('message');

        return new $class;
    }
}
