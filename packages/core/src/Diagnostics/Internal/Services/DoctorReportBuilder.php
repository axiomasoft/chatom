<?php

declare(strict_types=1);

namespace Chatom\Diagnostics\Internal\Services;

use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Internal\Settings\OperationRecorders;
use Chatom\Diagnostics\Data\DoctorFinding;
use Chatom\Diagnostics\Data\DoctorReport;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Internal\Console\MigrationJournal;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Services\SchemaDoctor;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Support\Internal\Values;
use Chatom\Telemetry\Enums\ProjectionCode;
use Chatom\Telemetry\Signals;
use DateTimeImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use Throwable;

/**
 * Read-only operator doctor (E-DOCTOR). Zero writes. Secrets stay out of
 * findings. CAP-* rows from ConfigurationDiagnostics are the config slice.
 */
final readonly class DoctorReportBuilder
{
    public function __construct(
        private SpaceTransactions $transactions,
        private SpaceRegistry $spaces,
        private RuntimeDefinitions $definitions,
        private CompiledSchema $compiledSchema,
        private Signals $signals,
        private OperationRecorders $recorders,
        private DatabaseManager $database,
        private SchemaDoctor $schemaDoctor,
        private MigrationJournal $journal,
    ) {}

    public function build(?string $spaceId = null): DoctorReport
    {
        $space = $this->spaces->get($spaceId ?? 'default');
        $findings = [];
        $slices = [];

        foreach ([
            'DOC-CONFIG' => $this->configSlice(...),
            'DOC-CONNECT' => $this->connectSlice(...),
        ] as $code => $slice) {
            [$sliceFindings, $payload] = $slice($space);
            $findings = [...$findings, ...$sliceFindings];
            $slices[$code] = $payload;
        }

        $connectionFailed = false;

        foreach ($findings as $finding) {
            if ($finding->code === 'DOC-CONNECT-001') {
                $connectionFailed = true;

                break;
            }
        }

        foreach ([
            'DOC-SCHEMA' => $this->schemaSlice(...),
            'DOC-INDEX' => $this->indexSlice(...),
            'DOC-BACKLOG' => $this->backlogSlice(...),
            'DOC-DRIFT' => $this->driftSlice(...),
            'DOC-WORKER' => $this->workerSlice(...),
        ] as $code => $slice) {
            if ($connectionFailed && $code !== 'DOC-WORKER') {
                $slices[$code] = ['status' => 'skipped_connection_failed'];

                continue;
            }
            [$sliceFindings, $payload] = $slice($space);
            $findings = [...$findings, ...$sliceFindings];
            $slices[$code] = $payload;
        }
        foreach (resolve(PluginContributions::class)->healthChecks() as $contributor) {
            $code = $contributor->code();

            if ($connectionFailed && $code !== 'DOC-WORKER') {
                continue;
            }
            [$extraFindings, $payload] = $contributor->slice($space);

            if ($code === 'DOC-BACKLOG') {
                $findings = array_values(array_filter($findings, fn (DoctorFinding $f): bool => $f->code !== 'DOC-BACKLOG-010'));
            }
            $findings = [...$findings, ...$extraFindings];
            $slices[$code] = [...($slices[$code] ?? []), ...$payload];
        }
        $ok = array_all($findings, fn (DoctorFinding $finding): bool => $finding->severity !== 'error');

        return new DoctorReport(
            ok: $ok,
            findings: $findings,
            slices: $slices,
            space: $space->getId(),
            generatedAt: (new DateTimeImmutable)->format('c'),
        );
    }

    /**
     * @return array{0: list<DoctorFinding>, 1: array<string, mixed>}
     */
    private function configSlice(Space $space): array
    {
        $findings = array_map(
            DoctorFinding::fromCapability(...),
            ConfigurationDiagnostics::collect($this->definitions),
        );

        $signalClass = $this->recorders->signalRecorder;
        $auditClass = $this->recorders->auditRecorder;

        if ($signalClass !== '' && ! class_exists($signalClass)) {
            $findings[] = new DoctorFinding(
                code: 'DOC-CONFIG-001',
                severity: 'error',
                slice: 'DOC-CONFIG',
                message: 'Configured signal recorder class is missing.',
                remediation: 'Set chatom.operations.signal_recorder to an existing FQCN.',
            );
        }

        if ($auditClass !== '' && ! class_exists($auditClass)) {
            $findings[] = new DoctorFinding(
                code: 'DOC-CONFIG-002',
                severity: 'error',
                slice: 'DOC-CONFIG',
                message: 'Configured audit recorder class is missing.',
                remediation: 'Set chatom.operations.audit_recorder to an existing FQCN.',
            );
        }

        return [$findings, ['capability_rows' => count($findings), 'space' => $space->getId()]];
    }

    /**
     * @return array{0: list<DoctorFinding>, 1: array<string, mixed>}
     */
    private function connectSlice(Space $space): array
    {
        $findings = [];
        $name = $space->connectionName();
        $default = $this->database->getDefaultConnection();

        if ($name === $default) {
            $findings[] = new DoctorFinding(
                code: 'DOC-CONNECT-010',
                severity: 'info',
                slice: 'DOC-CONNECT',
                message: "Space [{$space->getId()}] uses the application default connection.",
                remediation: 'Declare a dedicated connection when isolating space storage (STORE-001).',
            );
        }

        try {

            $this->transactions->connection($space->spaceId())->select('select 1 as ok');
        } catch (Throwable) {
            $findings[] = new DoctorFinding(
                code: 'DOC-CONNECT-001',
                severity: 'error',
                slice: 'DOC-CONNECT',
                message: "Space [{$space->getId()}] connection probe failed.",
                remediation: 'Declare the compiled connection and confirm the database is reachable.',
            );
        }

        return [$findings, ['connection' => $name, 'default' => $default]];
    }

    /**
     * @return array{0: list<DoctorFinding>, 1: array<string, mixed>}
     */
    private function schemaSlice(Space $space): array
    {
        $schemaSpace = $this->compiledSchema->space($space->aliasOfId() ?? $space->getId());

        if (! $schemaSpace instanceof SchemaSpace) {
            return [[], ['expected' => [], 'missing' => []]];
        }

        $expected = [];
        $missing = [];
        $findings = [];

        foreach ($this->schemaDoctor->inspect($schemaSpace->id, $this->journal->ran()) as $finding) {
            if ($finding->kind === 'missing-table') {
                $missing[] = $finding->table;
            }

            $findings[] = new DoctorFinding(
                code: 'schema.'.$finding->kind,
                severity: str_ends_with($finding->kind, '-unverified') ? 'warning' : 'error',
                slice: 'DOC-SCHEMA',
                message: $finding->line(),
                remediation: 'Run chatom:schema:status, then chatom:schema:repair after fixing the objects by hand.',
            );
        }

        foreach ($this->compiledSchema->applicable[$schemaSpace->id] ?? [] as $component) {
            foreach ($this->compiledSchema->components[$component]['tables'] as $logical) {
                $expected[] = $schemaSpace->table($logical);
            }
        }

        return [$findings, ['expected' => $expected, 'missing' => $missing]];
    }

    /**
     * @return array{0: list<DoctorFinding>, 1: array<string, mixed>}
     */
    private function indexSlice(Space $space): array
    {
        $schema = $this->transactions->schema($space->spaceId());
        $findings = [];
        $missing = [];

        foreach ([
            ['table' => $space->table('members'), 'columns' => ['channel_id', 'id'], 'name' => null, 'query' => 'member roster'],
            ['table' => $space->table('messages'), 'columns' => ['channel_id', 'position'], 'name' => null, 'query' => 'message history'],
        ] as $index) {
            if (! $schema->hasTable($index['table'])) {
                $findings[] = new DoctorFinding(
                    code: 'DOC-INDEX-010',
                    severity: 'info',
                    slice: 'DOC-INDEX',
                    message: "Index owner table [{$index['table']}] is absent (capability off or companion not installed).",
                    remediation: 'Enable the capability and provision schema before relying on '.$index['query'].'.',
                );

                continue;
            }

            if ($this->hasIndex(schema: $schema, table: $index['table'], columns: $index['columns'], name: $index['name'])) {
                continue;
            }

            $missing[] = $index['query'];
            $findings[] = new DoctorFinding(
                code: 'DOC-INDEX-001',
                severity: 'error',
                slice: 'DOC-INDEX',
                message: "Operational index for [{$index['query']}] is missing.",
                remediation: 'Apply the space schema (including members roster_idx) and companion indexes.',
            );
        }

        return [$findings, ['missing_queries' => $missing]];
    }

    /**
     * @return array{0: list<DoctorFinding>, 1: array<string, mixed>}
     */
    private function backlogSlice(): array
    {
        return [[new DoctorFinding(
            code: 'DOC-BACKLOG-010', severity: 'info', slice: 'DOC-BACKLOG',
            message: 'Delivery tables are absent; backlog counts are skipped.',
            remediation: 'Install the outbound companion when fan-out is required.',
        )], ['due' => 0, 'leased' => 0, 'dead' => 0, 'suppressed' => 0, 'outbox_age_seconds' => 0]];
    }

    /**
     * @return array{0: list<DoctorFinding>, 1: array<string, mixed>}
     */
    private function driftSlice(Space $space): array
    {
        $connection = $this->transactions->connection($space->spaceId());
        $schema = $connection->getSchemaBuilder();
        $channels = $space->table('channels');
        $members = $space->table('members');

        if (! $schema->hasTable($channels) || ! $schema->hasTable($members)) {
            return [[], ['projection' => ProjectionCode::MemberCount->value, 'drifted_channels' => 0]];
        }

        try {
            $seats = $connection->table($members)
                ->select('channel_id')
                ->selectRaw('count(*) as seats')
                ->whereNull('left_at')
                ->groupBy('channel_id')
                ->pluck('seats', 'channel_id');
        } catch (QueryException) {
            return [[new DoctorFinding(
                code: 'DOC-DRIFT-010',
                severity: 'warning',
                slice: 'DOC-DRIFT',
                message: 'Member-count checksum could not be read.',
                remediation: 'Confirm the members table matches the compiled space schema.',
            )], ['projection' => ProjectionCode::MemberCount->value, 'drifted_channels' => 0]];
        }

        $drifted = 0;

        foreach ($connection->table($channels)->select(['id', 'member_count'])->get() as $row) {
            $actual = Values::integer($seats[$row->id] ?? 0);

            if (Values::integer($row->member_count) !== $actual) {
                $drifted++;
            }
        }

        if ($drifted > 0) {
            $this->signals->drift(ProjectionCode::MemberCount);
        }

        $findings = $drifted > 0
            ? [new DoctorFinding(
                code: 'DOC-DRIFT-001',
                severity: 'warning',
                slice: 'DOC-DRIFT',
                message: 'PRJ-MEMBER-COUNT diverges from active seats.',
                remediation: 'Run chatom:repair PRJ-MEMBER-COUNT for the affected space and ids in dry-run mode; do not rewrite source rows.',
            )]
            : [];

        return [$findings, [
            'projection' => ProjectionCode::MemberCount->value,
            'drifted_channels' => $drifted,
            'status' => $drifted > 0 ? 'drift' : 'ok',
        ]];
    }

    /**
     * @return array{0: list<DoctorFinding>, 1: array<string, mixed>}
     */
    private function workerSlice(Space $space): array
    {
        $findings = [];

        $scheduled = [];

        if (app()->bound(Schedule::class)) {
            foreach (resolve(Schedule::class)->events() as $event) {
                $command = $event->command ?? $event->description ?? '';

                if (str_contains($command, 'chatom:relay') || str_contains($command, 'chatom:prune')) {
                    $scheduled[] = str_contains($command, 'chatom:relay') ? 'chatom:relay' : 'chatom:prune';
                }
            }
        }

        if (! in_array('chatom:relay', $scheduled, true)) {
            $findings[] = new DoctorFinding(
                code: 'DOC-WORKER-010',
                severity: 'info',
                slice: 'DOC-WORKER',
                message: 'chatom:relay is not on the scheduler (L0 does not require a relay tick).',
                remediation: 'Schedule chatom:relay when L2 delivery is compiled.',
            );
        }

        return [$findings, [
            'scheduled' => array_values(array_unique($scheduled)),
            'space' => $space->getId(),
        ]];
    }

    /**
     * @param  list<string>  $columns
     */
    private function hasIndex(SchemaBuilder $schema, string $table, array $columns, ?string $name): bool
    {
        foreach ($schema->getIndexes($table) as $index) {
            $indexName = $index['name'];
            $indexColumns = $index['columns'];

            if ($name !== null && $indexName === $name) {
                return true;
            }

            if ($indexColumns === $columns) {
                return true;
            }

            if (array_slice($indexColumns, 0, count($columns)) === $columns) {
                return true;
            }
        }

        return false;
    }
}
