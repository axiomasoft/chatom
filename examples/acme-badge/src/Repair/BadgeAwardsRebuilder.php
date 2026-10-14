<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Repair;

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

/**
 * PRJ-ACME-BADGE-AWARDS: a message drifts when one of its award rows has a blank title; apply drops those rows.
 * The scan lists the messages with awards in id order; its cursor is "<high water>|<last id>", so a message whose
 * first award is written after the scan started never joins it.
 */
final readonly class BadgeAwardsRebuilder implements EnumeratesProjectionTargets, ProjectionRebuilder
{
    public function __construct(private DatabaseManager $database) {}

    public function projection(): Projection
    {
        return BadgeProjection::Awards;
    }

    public function rebuildable(): bool
    {
        return true;
    }

    public function catchUp(): bool
    {
        return true;
    }

    public function inspect(Space $chatSpace, RepairScope $request): RepairManifest
    {
        $ids = $request->remainingIds();
        $drifted = $ids === [] ? 0 : $this->connection($chatSpace)->table($chatSpace->table('badge_awards'))
            ->whereIn('message_id', $ids)->whereRaw("trim(title) = ''")->distinct()->count('message_id');

        return new RepairManifest(
            projection: BadgeProjection::Awards,
            spaceId: $chatSpace->getId(),
            ids: $ids,
            count: count($ids),
            drifted: $drifted,
            digest: RepairManifest::digestForScope($request),
            outcome: RepairOutcome::DryRun,
        );
    }

    public function applyOne(Space $chatSpace, string $messageId): void
    {
        $awards = $this->connection($chatSpace)->table($chatSpace->table('badge_awards'))->where('message_id', $messageId);

        if (! (clone $awards)->exists()) {
            throw RepairRefusedException::forMessage('unknown_id');
        }

        $awards->whereRaw("trim(title) = ''")->delete();
    }

    public function scan(Space $chatSpace, RepairScope $request, int $pageSize, ?string $after): ScanPage
    {
        $awards = $this->connection($chatSpace)->table($chatSpace->table('badge_awards'));
        // max() is not defined for uuid on PostgreSQL; the newest key by order is.
        [$highWater, $last] = $after === null
            ? [(string) (clone $awards)->orderByDesc('message_id')->value('message_id'), null]
            : $this->position($after);
        $ids = $highWater === '' ? [] : (clone $awards)->where('message_id', '<=', $highWater)
            ->when($last !== null, static fn ($query) => $query->where('message_id', '>', $last))
            ->orderBy('message_id')->distinct()->limit($pageSize + 1)->pluck('message_id')
            ->map(static fn (mixed $id): string => (string) $id)->all();
        $page = array_slice($ids, 0, $pageSize);

        return new ScanPage(
            ids: $page,
            nextCursor: count($ids) > $pageSize ? $highWater.'|'.$page[array_key_last($page)] : null,
            highWater: $highWater,
        );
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

    private function connection(Space $chatSpace): ConnectionInterface
    {
        return $this->database->connection($chatSpace->connectionName());
    }
}
