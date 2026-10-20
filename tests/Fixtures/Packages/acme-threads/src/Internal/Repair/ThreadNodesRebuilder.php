<?php

declare(strict_types=1);

namespace Acme\Threads\Internal\Repair;

use Acme\Threads\Internal\Persistence\ThreadNodes;
use Acme\Threads\Internal\Settings\ThreadsSettings;
use Chatom\Repair\Contracts\EnumeratesProjectionTargets;
use Chatom\Repair\Contracts\Projection;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Repair\Data\RepairManifest;
use Chatom\Repair\Data\RepairScope;
use Chatom\Repair\Data\ScanPage;
use Chatom\Repair\Enums\RepairOutcome;
use Chatom\Repair\Exceptions\RepairRefusedException;
use Chatom\Spaces\Space;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;

/**
 * Builds the nodes of messages that were stored before the package listed their channel type (or before it was
 * installed): a node follows from parent_id and position alone. The scan lists the messages of the listed channel types in
 * id order; its cursor is "<high water>|<last id>", so a message stored after the scan started never joins it.
 */
final readonly class ThreadNodesRebuilder implements EnumeratesProjectionTargets, ProjectionRebuilder
{
    public function __construct(
        private DatabaseManager $database,
        private ThreadsSettings $settings,
        private ThreadNodes $nodes,
    ) {}

    public function projection(): Projection
    {
        return ThreadsProjection::Nodes;
    }

    public function rebuildable(): bool
    {
        return true;
    }

    public function catchUp(): bool
    {
        return true;
    }

    public function inspect(Space $space, RepairScope $scope): RepairManifest
    {
        $ids = $scope->remainingIds();
        $db = $this->connection($space);
        $drifted = count(array_filter($ids, fn (string $id): bool => $this->tracked($space, $db, $id) && $this->nodes->drifted($space, $db, $id)));

        return new RepairManifest(
            projection: ThreadsProjection::Nodes,
            spaceId: $space->getId(),
            ids: $ids,
            count: count($ids),
            drifted: $drifted,
            digest: RepairManifest::digestForScope($scope),
            outcome: RepairOutcome::DryRun,
        );
    }

    public function applyOne(Space $space, string $id): void
    {
        $db = $this->connection($space);

        if (! $this->tracked($space, $db, $id)) {
            throw RepairRefusedException::forMessage('unknown_id');
        }
        $this->nodes->ensure($space, $db, $id);
    }

    public function scan(Space $space, RepairScope $scope, int $limit, ?string $cursor): ScanPage
    {
        $messages = $this->messages($space, $this->connection($space));
        // max() is not defined for uuid on PostgreSQL; the newest key by order is.
        [$highWater, $last] = $cursor === null
            ? [(string) (clone $messages)->orderByDesc('m.id')->value('m.id'), null]
            : $this->position($cursor);
        $ids = $highWater === '' ? [] : (clone $messages)->where('m.id', '<=', $highWater)
            ->when($last !== null, static fn (Builder $query) => $query->where('m.id', '>', $last))
            ->orderBy('m.id')->limit($limit + 1)->pluck('m.id')
            ->map(static fn (mixed $id): string => (string) $id)->all();
        $page = array_values(array_slice($ids, 0, $limit));

        return new ScanPage(
            ids: $page,
            nextCursor: count($ids) > $limit ? $highWater.'|'.$page[$limit - 1] : null,
            highWater: $highWater,
        );
    }

    /** The messages of the channel types the host lists. */
    private function messages(Space $space, ConnectionInterface $db): Builder
    {
        return $db->table($space->table('messages').' as m')
            ->join($space->table('channels').' as c', 'c.id', '=', 'm.channel_id')
            ->whereIn('c.type', $this->settings->channelTypes);
    }

    private function tracked(Space $space, ConnectionInterface $db, string $messageId): bool
    {
        return $this->messages($space, $db)->where('m.id', $messageId)->exists();
    }

    /** @return array{string, string} high water and last id of a cursor this scan issued */
    private function position(string $cursor): array
    {
        $parts = explode('|', $cursor);

        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw RepairRefusedException::forMessage('invalid_cursor');
        }

        return [$parts[0], $parts[1]];
    }

    private function connection(Space $space): ConnectionInterface
    {
        return $this->database->connection($space->connectionName());
    }
}
