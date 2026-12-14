<?php

declare(strict_types=1);

namespace Acme\Threads\Internal\Persistence;

use Acme\Threads\Contracts\ThreadTree;
use Acme\Threads\Data\ThreadNode;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;

final readonly class DatabaseThreadTree implements ThreadTree
{
    public function __construct(
        private SpaceDefinitions $spaces,
        private DatabaseManager $database,
        private ThreadNodes $nodes,
    ) {}

    public function roots(SpaceId $space, string $channelId, ?string $afterPath, int $limit): array
    {
        [$definition, $db] = $this->target($space);

        return $this->page($definition, $db, $this->query($definition, $db, $afterPath, $limit)
            ->where('m.channel_id', $channelId)->where('n.depth', 0));
    }

    public function subtree(SpaceId $space, string $rootId, ?string $afterPath, int $limit): array
    {
        [$definition, $db] = $this->target($space);

        return $this->page($definition, $db, $this->query($definition, $db, $afterPath, $limit)->where('n.root_id', $rootId));
    }

    public function depthOf(SpaceId $space, string $messageId): ?int
    {
        [$definition, $db] = $this->target($space);

        return $this->nodes->depth($definition, $db, $messageId);
    }

    /** @return array{Space, ConnectionInterface} */
    private function target(SpaceId $space): array
    {
        $definition = $this->spaces->get($space);

        return [$definition, $this->database->connection($definition->connectionName())];
    }

    private function query(Space $space, ConnectionInterface $db, ?string $afterPath, int $limit): Builder
    {
        $query = $db->table($space->table('acme_thread_nodes').' as n')
            ->join($space->table('messages').' as m', 'm.id', '=', 'n.message_id')
            ->orderBy('n.path')->limit($limit);

        return $afterPath === null ? $query : $query->where('n.path', '>', $afterPath);
    }

    /**
     * A message the stream does not show (deleted, hidden, pending) keeps its node and loses its text; "shown" is
     * decided by the one predicate of core, applied to the messages of the page.
     *
     * @return list<ThreadNode>
     */
    private function page(Space $space, ConnectionInterface $db, Builder $query): array
    {
        $rows = $query->get(['n.message_id', 'n.root_id', 'n.path', 'n.depth', 'n.reply_count', 'n.last_reply_at', 'm.parent_id', 'm.body'])->all();

        if ($rows === []) {
            return [];
        }
        $shown = $db->table($space->table('messages'))
            ->whereIn('id', array_map(static fn (object $row): string => (string) $row->message_id, $rows))
            ->where('status', MessageStatus::Sent->value)
            ->whereNull('deleted_at');
        $shown = array_flip(array_map(strval(...), $shown->pluck('id')->all()));

        return array_map(static function (object $row) use ($shown): ThreadNode {
            $visible = isset($shown[(string) $row->message_id]);

            return new ThreadNode(
                messageId: (string) $row->message_id,
                parentId: $row->parent_id === null ? null : (string) $row->parent_id,
                rootId: (string) $row->root_id,
                path: (string) $row->path,
                depth: (int) $row->depth,
                replyCount: (int) $row->reply_count,
                lastReplyAt: $row->last_reply_at === null ? null : (string) $row->last_reply_at,
                tombstone: ! $visible,
                body: $visible ? (string) $row->body : null,
            );
        }, $rows);
    }
}
