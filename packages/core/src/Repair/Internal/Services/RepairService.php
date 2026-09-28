<?php

declare(strict_types=1);

namespace Chatom\Repair\Internal\Services;

use Chatom\Audit\Audits;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Repair\Data\RepairManifest;
use Chatom\Repair\Data\RepairScope;
use Chatom\Repair\Enums\RepairOutcome;
use Chatom\Repair\Exceptions\RepairRefusedException;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelRegistry;
use Chatom\Spaces\PanelTransaction;
use Chatom\Telemetry\Enums\ProjectionCode;
use Chatom\Telemetry\Signals;
use Illuminate\Support\Str;

/**
 * REC-DRY-RUN / REC-PROJ-REBUILD. Dry-run is write-free. Apply needs the manifest digest.
 */
final readonly class RepairService
{
    public function __construct(
        private PanelRegistry $panels,
        private ProjectionRepairRegistry $rebuilders,
        private Audits $audits,
        private Signals $signals,
    ) {}

    public function dryRun(RepairScope $scope): RepairManifest
    {
        $panel = $this->panels->get($scope->panelId);
        $rebuilder = $this->rebuilder($scope->projection);
        $manifest = $this->inspect($panel, $scope, $rebuilder);

        if ($manifest->drifted > 0) {
            $this->signals->drift($scope->projection);
        }

        $this->audit($scope, $manifest, RepairOutcome::DryRun);

        return $manifest;
    }

    public function apply(RepairScope $scope): RepairManifest
    {
        $panel = $this->panels->get($scope->panelId);
        $rebuilder = $this->rebuilder($scope->projection);
        $preview = $this->inspect($panel, $scope, $rebuilder);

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

        if ($preview->reason === 'wrong_panel') {
            return $this->refuse($scope, $preview, 'wrong_panel');
        }

        $checkpoint = $preview->checkpoint;
        $applied = 0;

        try {
            foreach ($preview->ids as $id) {
                PanelTransaction::run($panel, function () use ($panel, $rebuilder, $id): void {
                    $rebuilder->applyOne(panel: $panel, id: $id);
                });
                $checkpoint = $id;
                $applied++;
            }
        } catch (RepairRefusedException $exception) {
            $manifest = new RepairManifest(
                projection: $scope->projection,
                panelId: $panel->getId(),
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
            panelId: $panel->getId(),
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

    private function inspect(Panel $panel, RepairScope $scope, ProjectionRebuilder $rebuilder): RepairManifest
    {
        if ($panel->getId() !== $scope->panelId) {
            throw new RepairRefusedException('wrong_panel');
        }

        return $rebuilder->inspect(panel: $panel, scope: $scope);
    }

    private function rebuilder(ProjectionCode $projection): ProjectionRebuilder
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
            panelId: $preview->panelId,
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
                'panel_id' => $manifest->panelId,
                'range_digest' => $manifest->digest,
                'checkpoint' => $manifest->checkpoint ?? '',
                'reason_code' => (string) ($manifest->reason ?? $outcome->value),
                'count' => (string) $manifest->count,
            ],
            outcome: $outcome->value,
            correlationId: $correlation,
        );
        $this->signals->corr($correlation, 'repair.'.$outcome->value);
    }
}
