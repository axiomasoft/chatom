<?php

declare(strict_types=1);

namespace Chatom\Diagnostics;

use Chatom\Configuration\RuntimeDefinitions;
use Chatom\Enums\Telemetry\ProjectionCode;
use Chatom\Panels\Panel;
use Chatom\Panels\PanelRegistry;
use Chatom\Schema\PanelTablesBuilder;
use Chatom\Support\PanelTransaction;
use Chatom\Telemetry\Signals;
use DateTimeImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use Throwable;

/**
 * Read-only operator doctor (D25 E-DOCTOR). Zero writes. Secrets stay out of
 * findings. CAP-* rows from ConfigurationDiagnostics are the config slice.
 */
final readonly class DoctorReportBuilder
{
    public function __construct(
        private PanelRegistry $panels,
        private RuntimeDefinitions $definitions,
        private PanelTablesBuilder $tables,
        private Signals $signals,
        private Repository $config,
    ) {}

    public function build(?string $panelId = null): DoctorReport
    {
        $panel = $this->panels->get($panelId ?? 'default');
        $findings = [];
        $slices = [];

        foreach ([
            'DOC-CONFIG' => $this->configSlice(...),
            'DOC-CONNECT' => $this->connectSlice(...),
        ] as $code => $slice) {
            [$sliceFindings, $payload] = $slice($panel);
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
            [$sliceFindings, $payload] = $slice($panel);
            $findings = [...$findings, ...$sliceFindings];
            $slices[$code] = $payload;
        }

        $ok = true;

        foreach ($findings as $finding) {
            if ($finding->severity === 'error') {
                $ok = false;

                break;
            }
        }

        return new DoctorReport(
            ok: $ok,
            findings: $findings,
            slices: $slices,
            panel: $panel->getId(),
            generatedAt: (new DateTimeImmutable)->format('c'),
        );
    }

    /**
     * @return array{0: list<DoctorFinding>, 1: array<string, mixed>}
     */
    private function configSlice(Panel $panel): array
    {
        $findings = array_map(
            DoctorFinding::fromCapability(...),
            ConfigurationDiagnostics::collect($this->definitions),
        );

        $signalClass = (string) $this->config->get('chatom.operations.signal_recorder', '');
        $auditClass = (string) $this->config->get('chatom.operations.audit_recorder', '');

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

        return [$findings, ['capability_rows' => count($findings), 'panel' => $panel->getId()]];
    }

    /**
     * @return array{0: list<DoctorFinding>, 1: array<string, mixed>}
     */
    private function connectSlice(Panel $panel): array
    {
        $findings = [];
        $name = $panel->connectionName();
        $default = (string) $this->config->get('database.default');

        if ($name === $default) {
            $findings[] = new DoctorFinding(
                code: 'DOC-CONNECT-010',
                severity: 'info',
                slice: 'DOC-CONNECT',
                message: "Panel [{$panel->getId()}] uses the application default connection.",
                remediation: 'Declare a dedicated connection when isolating panel storage (STORE-001).',
            );
        }

        try {
            PanelTransaction::assertDeclared($name);
            PanelTransaction::connection($panel)->select('select 1 as ok');
        } catch (Throwable) {
            $findings[] = new DoctorFinding(
                code: 'DOC-CONNECT-001',
                severity: 'error',
                slice: 'DOC-CONNECT',
                message: "Panel [{$panel->getId()}] connection probe failed.",
                remediation: 'Declare the compiled connection and confirm the database is reachable.',
            );
        }

        return [$findings, ['connection' => $name, 'default' => $default]];
    }

    /**
     * @return array{0: list<DoctorFinding>, 1: array<string, mixed>}
     */
    private function schemaSlice(Panel $panel): array
    {
        $schema = PanelTransaction::schema($panel);
        $expected = $this->tables->expectedTables($panel);
        $missing = [];

        foreach ($expected as $table) {
            if (! $schema->hasTable($table)) {
                $missing[] = $table;
            }
        }

        $findings = array_map(
            static fn (string $table): DoctorFinding => new DoctorFinding(
                code: 'DOC-SCHEMA-001',
                severity: 'error',
                slice: 'DOC-SCHEMA',
                message: "Expected table [{$table}] is missing.",
                remediation: 'Run panel migrations for the compiled feature set.',
            ),
            $missing,
        );

        return [$findings, ['expected' => $expected, 'missing' => $missing]];
    }

    /**
     * @return array{0: list<DoctorFinding>, 1: array<string, mixed>}
     */
    private function indexSlice(Panel $panel): array
    {
        $schema = PanelTransaction::schema($panel);
        $findings = [];
        $missing = [];

        foreach ($this->tables->operationalIndexes($panel) as $index) {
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

            if ($this->hasIndex(schema: $schema, table: $index['table'], columns: $index['columns'], name: $index['name'] ?? null)) {
                continue;
            }

            $missing[] = $index['query'];
            $findings[] = new DoctorFinding(
                code: 'DOC-INDEX-001',
                severity: 'error',
                slice: 'DOC-INDEX',
                message: "Operational index for [{$index['query']}] is missing.",
                remediation: 'Apply the panel schema (including members roster_idx) and companion indexes.',
            );
        }

        return [$findings, ['missing_queries' => $missing]];
    }

    /**
     * @return array{0: list<DoctorFinding>, 1: array<string, mixed>}
     */
    private function backlogSlice(Panel $panel): array
    {
        $connection = PanelTransaction::connection($panel);
        $schema = $connection->getSchemaBuilder();
        $deliveries = $panel->table('webhook_deliveries');
        $outbox = $panel->table('outbox');

        if (! $schema->hasTable($deliveries)) {
            return [[new DoctorFinding(
                code: 'DOC-BACKLOG-010',
                severity: 'info',
                slice: 'DOC-BACKLOG',
                message: 'Delivery tables are absent; backlog counts are skipped.',
                remediation: 'Install the delivery companion when webhook fan-out is required.',
            )], ['due' => 0, 'leased' => 0, 'dead' => 0, 'suppressed' => 0, 'outbox_age_seconds' => 0]];
        }

        $now = now();
        $due = $connection->table($deliveries)
            ->whereIn('status', ['pending', 'retryable', 'failed'])
            ->where('next_retry_at', '<=', $now)
            ->count();
        $leased = $connection->table($deliveries)
            ->where('status', 'leased')
            ->where('lease_expires_at', '>', $now)
            ->count();
        $dead = $connection->table($deliveries)->where('status', 'dead')->count();
        $suppressed = $connection->table($deliveries)->where('status', 'suppressed')->count();

        $age = 0.0;

        if ($schema->hasTable($outbox)) {
            $oldest = $connection->table($outbox)
                ->whereIn('status', ['open', 'pending'])
                ->where('available_at', '<=', $now)
                ->min('available_at');

            if (is_string($oldest) && $oldest !== '') {
                $age = $now->diffInSeconds($oldest);
            }
        }

        $this->signals->outboxAge(seconds: $age, due: $due);

        $findings = [];

        if ($dead > 0) {
            $findings[] = new DoctorFinding(
                code: 'DOC-BACKLOG-001',
                severity: 'warning',
                slice: 'DOC-BACKLOG',
                message: 'Dead-letter deliveries are present.',
                remediation: 'Inspect SIG-DLQ and use P10.4 redrive; do not auto-replay.',
            );
        }

        return [$findings, [
            'due' => $due,
            'leased' => $leased,
            'dead' => $dead,
            'suppressed' => $suppressed,
            'outbox_age_seconds' => $age,
        ]];
    }

    /**
     * @return array{0: list<DoctorFinding>, 1: array<string, mixed>}
     */
    private function driftSlice(Panel $panel): array
    {
        $connection = PanelTransaction::connection($panel);
        $schema = $connection->getSchemaBuilder();
        $channels = $panel->table('channels');
        $members = $panel->table('members');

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
                remediation: 'Confirm the members table matches the compiled panel schema.',
            )], ['projection' => ProjectionCode::MemberCount->value, 'drifted_channels' => 0]];
        }

        $drifted = 0;

        foreach ($connection->table($channels)->select(['id', 'member_count'])->get() as $row) {
            $actual = (int) ($seats[$row->id] ?? 0);

            if ((int) $row->member_count !== $actual) {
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
                remediation: 'Run a dry-run repair for PRJ-MEMBER-COUNT in P10.4; do not rewrite source rows.',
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
    private function workerSlice(Panel $panel): array
    {
        $timeout = (int) $this->config->get('chatom.webhooks.timeout', 10);
        $lease = (int) $this->config->get('chatom.webhooks.lease_seconds', 40);
        $findings = [];

        if ($timeout < 1 || $lease <= $timeout) {
            $findings[] = new DoctorFinding(
                code: 'DOC-WORKER-001',
                severity: 'error',
                slice: 'DOC-WORKER',
                message: 'Webhook lease_seconds does not outlive timeout.',
                remediation: 'Set chatom.webhooks.lease_seconds greater than chatom.webhooks.timeout.',
            );
        }

        $scheduled = [];

        if (app()->bound(Schedule::class)) {
            foreach (app(Schedule::class)->events() as $event) {
                $command = (string) ($event->command ?? $event->description ?? '');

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
            'timeout' => $timeout,
            'lease_seconds' => $lease,
            'scheduled' => array_values(array_unique($scheduled)),
            'panel' => $panel->getId(),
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
