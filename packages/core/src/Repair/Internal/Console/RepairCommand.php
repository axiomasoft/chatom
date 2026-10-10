<?php

declare(strict_types=1);

namespace Chatom\Repair\Internal\Console;

use Chatom\Actors\Data\ActorRef;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Repair\Data\RepairManifest;
use Chatom\Repair\Data\RepairScope;
use Chatom\Repair\Enums\RepairOutcome;
use Chatom\Repair\Internal\Services\ProjectionRepairRegistry;
use Chatom\Repair\Internal\Services\RepairService;
use Illuminate\Console\Command;

/**
 * Checks (dry-run, the default) or rebuilds one projection for an explicit list of channel or message ids. A run
 * without ids is refused: the repair never scans a whole space, and a silent "0 checked" would read as "no drift".
 */
final class RepairCommand extends Command
{
    protected $signature = 'chatom:repair
        {projection : PRJ-* code}
        {--space=default : Space id}
        {--id=* : Channel or message ids to check (required, repeatable)}
        {--from= : Resume after this id}
        {--digest= : Manifest digest from dry-run}
        {--actor=operator : Operator actor identifier}
        {--apply : Write the projection; omit for dry-run}
        {--json : Print the manifest as JSON}';

    protected $description = 'Dry-run or apply a scoped projection repair';

    public function handle(RepairService $repair, ProjectionRepairRegistry $projections): int
    {
        $rebuilder = $projections->find($this->argument('projection'));

        if (! $rebuilder instanceof ProjectionRebuilder) {
            $this->components->error('Unknown projection. Known: '.implode(', ', $projections->values()).'.');

            return self::INVALID;
        }

        $code = $rebuilder->projection();

        $ids = array_values(array_filter(
            array_map(static fn (mixed $id): string => (string) $id, $this->option('id')),
            static fn (string $id): bool => $id !== '',
        ));

        if ($ids === []) {
            $this->components->error('Pass the channel or message ids to check with --id (repeatable); a repair never scans a whole space.');

            return self::INVALID;
        }

        $from = $this->option('from');
        $digest = $this->option('digest');
        $scope = new RepairScope(
            spaceId: (string) $this->option('space'),
            projection: $code,
            ids: $ids,
            actor: ActorRef::of(type: 'operator', id: (string) $this->option('actor')),
            checkpoint: is_string($from) && $from !== '' ? $from : null,
            expectedDigest: is_string($digest) && $digest !== '' ? $digest : null,
        );

        $manifest = $this->option('apply') === true
            ? $repair->apply($scope)
            : $repair->dryRun($scope);

        if ($this->option('json') === true) {
            $this->line(json_encode($manifest->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } else {
            $this->report($manifest, $scope);
        }

        return $manifest->reason === null || $manifest->reason === '' ? self::SUCCESS : self::FAILURE;
    }

    private function report(RepairManifest $manifest, RepairScope $scope): void
    {
        $subject = "{$manifest->projection->value} in space [{$manifest->spaceId}]";

        if ($manifest->outcome === RepairOutcome::Refused) {
            $this->components->error("{$subject}: refused ({$manifest->reason}).");

            if (str_starts_with((string) $manifest->reason, 'digest_')) {
                $this->line('  Run a dry-run with the same ids and pass its digest with --digest.');
            }

            return;
        }

        if ($manifest->outcome === RepairOutcome::Applied) {
            $applied = $manifest->extra['applied'] ?? $manifest->count;
            $this->components->info("{$subject}: rebuilt ".(is_int($applied) ? $applied : $manifest->count)." of {$manifest->count} id(s).");

            return;
        }

        $summary = "{$subject}: {$manifest->count} id(s) checked, {$manifest->drifted} drifted.";
        $manifest->drifted > 0 ? $this->components->warn($summary) : $this->components->info($summary);
        $this->components->twoColumnDetail('Digest', $manifest->digest);

        if ($manifest->drifted > 0) {
            $options = array_map(static fn (string $id): string => '--id='.escapeshellarg($id), $scope->canonicalIds());

            if ($scope->checkpoint !== null) {
                $options[] = '--from='.escapeshellarg($scope->checkpoint);
            }

            $this->line("  Apply with: php artisan chatom:repair {$manifest->projection->value} --space={$manifest->spaceId} ".implode(' ', $options)." --digest={$manifest->digest} --apply");
        }
    }
}
