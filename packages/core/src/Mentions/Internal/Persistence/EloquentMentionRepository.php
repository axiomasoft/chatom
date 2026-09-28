<?php

declare(strict_types=1);

namespace Chatom\Mentions\Internal\Persistence;

use Chatom\Configuration\Config;
use Chatom\Mentions\Contracts\MentionRepository;
use Chatom\Mentions\Models\Mention;
use Chatom\Spaces\PanelRegistry;
use Chatom\Spaces\PanelTransaction;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Pagination\Cursor;

/**
 * Eloquent-backed mention read/store, resolved panel-aware (D3/D13). The model
 * class comes from the panel's model map, so rows always land in the right
 * schema. Opens no transactions and dispatches no events — the write runs inside
 * the send pipeline's surrounding transaction.
 */
final readonly class EloquentMentionRepository implements MentionRepository
{
    public function __construct(
        private PanelRegistry $panels,
    ) {}

    public function storeForMessage(string $messageId, array $userIds, ?string $panel = null): void
    {
        $model = $this->query(panel: $panel);

        foreach (array_unique($userIds) as $userId) {
            $model->newQuery()->firstOrCreate(
                attributes: [
                    'message_id' => $messageId,
                    'user_id' => $userId,
                ],
                values: [
                    'created_at' => now(),
                ],
            );
        }
    }

    public function forUser(
        string|int $userId,
        ?string $cursor = null,
        int $limit = 50,
        ?string $panel = null,
    ): CursorPaginator {
        $limit = min($limit, Config::paginationMax());

        $model = $this->query(panel: $panel);

        return $model->newQuery()
            ->where('user_id', $userId)
            ->with('message')
            ->latest('created_at')
            ->orderByDesc($model->getKeyName())
            ->cursorPaginate(
                perPage: $limit,
                cursor: $cursor !== null ? Cursor::fromEncoded($cursor) : null,
            );
    }

    /**
     * A fresh model instance of the panel's bound mention class. Resolving the
     * class through the panel registry (not a hardcoded ::class) is what makes
     * every operation honour the per-panel table/model map (D3/D13).
     */
    private function query(?string $panel): Mention
    {
        $resolved = $this->panels->get($panel ?? 'default');

        /** @var class-string<Mention> $class */
        $class = $resolved->model('mention');
        $mention = new $class;
        PanelTransaction::assertSame(panel: $resolved, model: $mention);

        return $mention;
    }
}
