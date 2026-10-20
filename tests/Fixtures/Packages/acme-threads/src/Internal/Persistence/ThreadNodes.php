<?php

declare(strict_types=1);

namespace Acme\Threads\Internal\Persistence;

use Chatom\Spaces\Space;
use Illuminate\Database\ConnectionInterface;

/**
 * The only writer of `acme_thread_nodes`. A node follows from the messages alone (its position and the positions of its
 * ancestors), so the live stage and the rebuilder run the same code and cannot disagree.
 */
final class ThreadNodes
{
    public const int MAX_DEPTH = 8;

    private const int SEGMENT = 20;

    /** Zero-padded to 20 digits, so a path sorts as the tree on any collation. */
    public static function segment(int $position): string
    {
        return str_pad((string) $position, self::SEGMENT, '0', STR_PAD_LEFT);
    }

    /**
     * The node of a message. A missing or stale one is written first, together with the nodes of its ancestors; null
     * when the message does not exist or sits deeper than a node can record.
     *
     * @param  object|null  $head  the id, parent_id and position of the message itself when the caller holds them (the
     *                             row Persist stored), so they are not read again
     */
    public function ensure(Space $space, ConnectionInterface $db, string $messageId, ?object $head = null): ?object
    {
        $node = $this->node($space, $db, $messageId);

        if ($node !== null && ! $this->drifted($space, $db, $messageId)) {
            return $node;
        }

        return $this->store($space, $db, $messageId, $head);
    }

    /** Whether the stored node differs from the one the messages imply; a message that cannot have a node never drifts. */
    public function drifted(Space $space, ConnectionInterface $db, string $messageId): bool
    {
        $expected = $this->expected($space, $db, $messageId);

        if ($expected === null) {
            return false;
        }
        $node = $this->node($space, $db, $messageId);

        return $node === null
            || (string) $node->path !== $expected['path']
            || (int) $node->depth !== $expected['depth']
            || (string) $node->root_id !== $expected['root_id']
            || (int) $node->reply_count !== $this->replies($space, $db, $messageId)['count'];
    }

    /** Depth of the message in its tree, from its node or else from its parent chain; MAX_DEPTH + 1 stands for "deeper". */
    public function depth(Space $space, ConnectionInterface $db, string $messageId): ?int
    {
        $depth = $db->table($space->table('acme_thread_nodes'))->where('message_id', $messageId)->value('depth');

        if ($depth !== null) {
            return (int) $depth;
        }
        $lineage = $this->lineage($space, $db, $messageId);

        return $lineage === null ? null : min(count($lineage) - 1, self::MAX_DEPTH + 1);
    }

    /** The reply counter and the last reply time of a node, counted from the messages that name it as parent. */
    public function refresh(Space $space, ConnectionInterface $db, string $messageId): void
    {
        $replies = $this->replies($space, $db, $messageId);

        $db->table($space->table('acme_thread_nodes'))->where('message_id', $messageId)->update([
            'reply_count' => $replies['count'],
            'last_reply_at' => $replies['last'],
        ]);
    }

    /** @return object|null the stored node row */
    private function node(Space $space, ConnectionInterface $db, string $messageId): ?object
    {
        return $db->table($space->table('acme_thread_nodes'))->where('message_id', $messageId)->first();
    }

    /**
     * What the node of a message must hold; null when the message has no node to hold (it does not exist, its chain is
     * deeper than MAX_DEPTH or one of its rows has no position).
     *
     * @return array{path: string, depth: int, root_id: string}|null
     */
    private function expected(Space $space, ConnectionInterface $db, string $messageId): ?array
    {
        $lineage = $this->lineage($space, $db, $messageId);

        return $lineage === null ? null : $this->expectation($lineage);
    }

    /**
     * @param  list<object>  $lineage  the message and its ancestors, top-level first
     * @return array{path: string, depth: int, root_id: string}|null
     */
    private function expectation(array $lineage): ?array
    {
        if (count($lineage) > self::MAX_DEPTH + 1 || $lineage[0]->parent_id !== null
            || in_array(null, array_column($lineage, 'position'), true)) {
            return null;
        }

        return [
            'path' => implode('', array_map(static fn (object $row): string => self::segment((int) $row->position), $lineage)),
            'depth' => count($lineage) - 1,
            'root_id' => (string) $lineage[0]->id,
        ];
    }

    /** Writes the nodes of the chain down to the message (idempotent: every value is derived) and their counters. */
    private function store(Space $space, ConnectionInterface $db, string $messageId, ?object $head = null): ?object
    {
        $lineage = $this->lineage($space, $db, $messageId, $head);
        $expected = $lineage === null ? null : $this->expectation($lineage);

        if ($lineage === null || $expected === null) {
            return null;
        }
        $path = '';

        foreach ($lineage as $depth => $row) {
            $path .= self::segment((int) $row->position);
            $db->table($space->table('acme_thread_nodes'))->upsert(
                [['message_id' => (string) $row->id, 'root_id' => $expected['root_id'], 'path' => $path, 'depth' => $depth, 'reply_count' => 0, 'last_reply_at' => null]],
                ['message_id'],
                ['root_id', 'path', 'depth'],
            );
        }

        foreach ($lineage as $row) {
            $this->refresh($space, $db, (string) $row->id);
        }

        return $this->node($space, $db, $messageId);
    }

    /** @return array{count: int, last: string|null} */
    private function replies(Space $space, ConnectionInterface $db, string $messageId): array
    {
        $stats = $db->table($space->table('messages'))->where('parent_id', $messageId)
            ->selectRaw('count(*) as replies, max(created_at) as last_reply')->first();

        return ['count' => (int) ($stats->replies ?? 0), 'last' => $stats->last_reply ?? null];
    }

    /**
     * The message and its ancestors, top-level first, as far as MAX_DEPTH + 2 rows: enough to tell a chain that fits
     * from one that does not. Null when a message of the chain does not exist.
     *
     * @return list<object>|null
     */
    private function lineage(Space $space, ConnectionInterface $db, string $messageId, ?object $head = null): ?array
    {
        $rows = [];
        $current = $messageId;

        for ($rowsRead = 0; $rowsRead < self::MAX_DEPTH + 2; $rowsRead++) {
            $row = $rowsRead === 0 && $head !== null
                ? $head
                : $db->table($space->table('messages'))->where('id', $current)->first(['id', 'parent_id', 'position']);

            if ($row === null) {
                return null;
            }
            array_unshift($rows, $row);

            if ($row->parent_id === null) {
                break;
            }
            $current = (string) $row->parent_id;
        }

        return $rows;
    }
}
