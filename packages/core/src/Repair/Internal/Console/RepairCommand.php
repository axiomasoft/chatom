<?php

declare(strict_types=1);

namespace Chatom\Repair\Internal\Console;

use Chatom\Actors\ActorIdentity;
use Chatom\Repair\Data\RepairScope;
use Chatom\Repair\Internal\Services\RepairService;
use Chatom\Telemetry\Enums\ProjectionCode;
use Illuminate\Console\Command;

/**
 * REC-DRY-RUN / REC-PROJ-REBUILD. Default is dry-run; --apply needs explicit ids.
 */
final class RepairCommand extends Command
{
    protected $signature = 'chatom:repair
        {projection : PRJ-* code}
        {--space=default : Space id}
        {--id=* : Finite channel or message ids}
        {--from= : Resume after this id}
        {--digest= : Manifest digest from dry-run}
        {--actor=operator : Operator actor identifier}
        {--apply : Write the projection; omit for dry-run}';

    protected $description = 'Dry-run or apply a scoped projection repair';

    public function handle(RepairService $repair): int
    {
        $code = ProjectionCode::tryFrom((string) $this->argument('projection'));

        if (! $code instanceof ProjectionCode) {
            $this->components->error('Unknown projection.');

            return self::FAILURE;
        }

        $ids = array_values(array_filter(
            array_map(static fn (mixed $id): string => (string) $id, (array) $this->option('id')),
            static fn (string $id): bool => $id !== '',
        ));
        $from = $this->option('from');
        $digest = $this->option('digest');
        $scope = new RepairScope(
            spaceId: (string) $this->option('space'),
            projection: $code,
            ids: $ids,
            actor: new ActorIdentity(namespace: 'operator', id: (string) $this->option('actor')),
            checkpoint: is_string($from) && $from !== '' ? $from : null,
            expectedDigest: is_string($digest) && $digest !== '' ? $digest : null,
        );

        $manifest = $this->option('apply')
            ? $repair->apply($scope)
            : $repair->dryRun($scope);

        $this->line(json_encode($manifest->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return $manifest->reason === null || $manifest->reason === '' ? self::SUCCESS : self::FAILURE;
    }
}
