<?php

declare(strict_types=1);

namespace Chatom\Repair\Internal\Services;

use Chatom\Audit\Audits;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Errors\Enums\ErrorCode;
use Chatom\Repair\Contracts\EnumeratesProjectionTargets;
use Chatom\Repair\Contracts\Projection;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Repair\Data\RepairManifest;
use Chatom\Repair\Data\RepairScope;
use Chatom\Repair\Enums\RepairOutcome;
use Chatom\Repair\Exceptions\RepairRefusedException;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Telemetry\Signals;
use Illuminate\Support\Str;

/**
 * REC-DRY-RUN / REC-PROJ-REBUILD. Dry-run is write-free. Apply needs the manifest digest. Both refuse an empty id
 * range (`empty_range`): a repair covers an explicit, finite set of ids.
 */
final readonly class RepairService
{
    /** Most ids one scan page carries; a larger limit is cut to it. */
    public const int SCAN_LIMIT_CAP = 500;

    public function __construct(
        private SpaceTransactions $transactions,
        private SpaceRegistry $spaces,
        private ProjectionRepairRegistry $rebuilders,
        private Audits $audits,
        private Signals $signals,
    ) {}

    public function dryRun(RepairScope $scope): RepairManifest
    {
        $space = $this->spaces->get($scope->spaceId);
        $rebuilder = $this->rebuilder($scope->projection);
        $manifest = $this->inspect($space, $scope, $rebuilder);

        if ($scope->canonicalIds() === []) {
            return $this->refuse($scope, $manifest, 'empty_range');
        }

        if ($manifest->drifted > 0) {
            $this->signals->drift($scope->projection);
        }

        $this->audit($scope, $manifest, RepairOutcome::DryRun);

        return $manifest;
    }

    /**
     * REC-SCAN: one bounded, write-free page of the ids a projection covers, inspected like a dry-run so the operator
     * gets a manifest and digest to apply from. It never refuses a space it merely lists, and records no audit row:
     * a scan writes nothing. A rebuilder that cannot enumerate is an error, not an empty page.
     */
    public function scan(RepairScope $scope, int $limit, ?string $cursor): RepairManifest
    {
        $rebuilder = $this->rebuilder($scope->projection);

        if (! $rebuilder instanceof EnumeratesProjectionTargets) {
            throw new RepairRefusedException(
                ErrorCode::RepairScanUnsupported->value,
                ErrorCode::RepairScanUnsupported->category(),
                'projection_not_enumerable',
                ['projection' => $scope->projection->value],
            );
        }

        $space = $this->spaces->get($scope->spaceId);
        $limit = max(1, min($limit, self::SCAN_LIMIT_CAP));
        $page = $rebuilder->scan(space: $space, scope: $scope, limit: $limit, cursor: $cursor);
        $found = new RepairScope(spaceId: $scope->spaceId, projection: $scope->projection, ids: $page->ids, actor: $scope->actor);
        $manifest = $this->inspect($space, $found, $rebuilder);

        if ($manifest->drifted > 0) {
            $this->signals->drift($scope->projection);
        }

        return new RepairManifest(
            projection: $manifest->projection,
            spaceId: $manifest->spaceId,
            ids: $manifest->ids,
            count: $manifest->count,
            drifted: $manifest->drifted,
            digest: $manifest->digest,
            outcome: RepairOutcome::DryRun,
            checkpoint: $manifest->checkpoint,
            reason: $manifest->reason,
            extra: [...$manifest->extra, 'scan' => [
                'limit' => $limit,
                'next_cursor' => $page->nextCursor,
                'high_water' => $page->highWater,
            ]],
        );
    }

    public function apply(RepairScope $scope): RepairManifest
    {
        $space = $this->spaces->get($scope->spaceId);
        $rebuilder = $this->rebuilder($scope->projection);
        $preview = $this->inspect($space, $scope, $rebuilder);

        if (! $rebuilder->rebuildable()) {
            return $this->refuse($scope, $preview, 'verify_only');
        }

        if ($scope->ids === []) {
            return $this->refuse($scope, $preview, 'empty_range');
        }

        if ($scope->expectedDigest === null) {
            return $this->refuse($scope, $preview, 'digest_required');
        }

        if ($scope->expectedDigest !== $preview->digest) {
            return $this->refuse($scope, $preview, 'digest_mismatch');
        }

        if ($scope->checkpoint !== null && ! in_array($scope->checkpoint, $scope->canonicalIds(), true)) {
            return $this->refuse($scope, $preview, 'unknown_checkpoint');
        }

        if ($preview->reason === 'wrong_space') {
            return $this->refuse($scope, $preview, 'wrong_space');
        }

        $checkpoint = $preview->checkpoint;
        $applied = 0;

        try {
            foreach ($preview->ids as $id) {
                $this->transactions->run($space->spaceId(), function () use ($space, $rebuilder, $id): void {
                    $rebuilder->applyOne(space: $space, id: $id);
                });
                $checkpoint = $id;
                $applied++;
            }
        } catch (RepairRefusedException $exception) {
            $manifest = new RepairManifest(
                projection: $scope->projection,
                spaceId: $space->getId(),
                ids: $preview->ids,
                count: $preview->count,
                drifted: $preview->drifted,
                digest: $preview->digest,
                outcome: RepairOutcome::Refused,
                checkpoint: $checkpoint,
                reason: $exception->getMessage(),
                extra: ['applied' => $applied],
            );
            $this->audit($scope, $manifest, RepairOutcome::Refused);

            return $manifest;
        }

        $manifest = new RepairManifest(
            projection: $scope->projection,
            spaceId: $space->getId(),
            ids: $preview->ids,
            count: $preview->count,
            drifted: $preview->drifted,
            digest: $preview->digest,
            outcome: RepairOutcome::Applied,
            checkpoint: $checkpoint,
            extra: ['applied' => $applied],
        );
        $this->audit($scope, $manifest, RepairOutcome::Applied);

        return $manifest;
    }

    private function inspect(Space $space, RepairScope $scope, ProjectionRebuilder $rebuilder): RepairManifest
    {
        if ($space->getId() !== $scope->spaceId) {
            throw RepairRefusedException::forMessage('wrong_space');
        }

        return $rebuilder->inspect(space: $space, scope: $scope);
    }

    private function rebuilder(Projection $projection): ProjectionRebuilder
    {
        $rebuilder = $this->rebuilders->get($projection);

        if ($rebuilder instanceof ProjectionRebuilder) {
            return $rebuilder;
        }

        return new VerifyOnlyRebuilder($projection);
    }

    private function refuse(RepairScope $scope, RepairManifest $preview, string $reason): RepairManifest
    {
        $manifest = new RepairManifest(
            projection: $preview->projection,
            spaceId: $preview->spaceId,
            ids: $preview->ids,
            count: $preview->count,
            drifted: $preview->drifted,
            digest: $preview->digest,
            outcome: RepairOutcome::Refused,
            checkpoint: $preview->checkpoint,
            reason: $reason,
        );
        $this->audit($scope, $manifest, RepairOutcome::Refused);

        return $manifest;
    }

    private function audit(RepairScope $scope, RepairManifest $manifest, RepairOutcome $outcome): void
    {
        $correlation = (string) Str::uuid();
        $this->audits->record(
            action: AuditAction::Repair,
            actor: $scope->actor,
            target: [
                'projection' => $manifest->projection->value,
                'space' => $manifest->spaceId,
                'range_digest' => $manifest->digest,
                'checkpoint' => $manifest->checkpoint ?? '',
                'reason_code' => $manifest->reason ?? $outcome->value,
                'count' => (string) $manifest->count,
            ],
            outcome: $outcome->value,
            correlationId: $correlation,
        );
        $this->signals->corr($correlation, 'repair.'.$outcome->value);
    }
}
