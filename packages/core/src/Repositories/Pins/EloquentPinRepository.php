<?php

declare(strict_types=1);

namespace Chatom\Repositories\Pins;

use Chatom\Contracts\Pins\PinRepository;
use Chatom\Models\Pins\Pin;
use Chatom\Panels\PanelRegistry;
use Chatom\Support\Config;
use Illuminate\Contracts\Pagination\CursorPaginator;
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
    ) {}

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

    /**
     * A fresh model instance of the panel's bound pin class. Resolving the class
     * through the panel registry (not a hardcoded ::class) is what makes every
     * operation honour the per-panel table/model map (D3/D13).
     */
    private function query(?string $panel): Pin
    {
        /** @var class-string<Pin> $class */
        $class = $this->panels->get($panel ?? 'default')->model('pin');

        return new $class;
    }
}
