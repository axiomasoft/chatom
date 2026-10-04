<?php

// Laravel harness of the P07 kernel + baseline steps (design evidence, not a suite test). Runs inside a Testbench
// checkout with vendor/ (Laravel 12 or 13): copy to tests/Feature/, set P07_CODE to this plan's
// artifacts/P07-design/code and P04_CODE to artifacts/P04-design/code, run
//   P07_CODE=… P04_CODE=… vendor/bin/pest tests/Feature/SchemaHarnessTest.php
// Writes p07-out/{harness.out,baseline-sqlite.txt,ddl-pgsql.sql,ddl-mysql.sql} at the checkout root.
// DA-03 round2: SQLite lengths, FK deferrability and index/PK/UNIQUE modifiers are unverified; repair refuses.
// SQLite executes for real; PostgreSQL/MySQL DDL is produced with Connection::pretend() (no server needed).

declare(strict_types=1);

namespace Chatom\Errors\Enums {
    if (! enum_exists(ErrorCode::class, false)) {
        enum ErrorCode: string
        {
            case InvalidSchema = 'invalid_schema';
            case SchemaConflict = 'schema_conflict';
            case SpaceDefinitionDrift = 'space_definition_drift';
            case RepairRefused = 'repair_refused';

            public function category(): ErrorCategory
            {
                return $this === self::InvalidSchema ? ErrorCategory::Invalid : ErrorCategory::Conflict;
            }
        }
    }
}

namespace {
    use Chatom\Attachments\Internal\Schema\AttachmentsSchemaComponent;
    use Chatom\Forum\Internal\Schema\ForumSchemaComponent;
    use Chatom\Poll\Internal\Schema\PollSchemaComponent;
    use Chatom\Schema\Data\SchemaSpace;
    use Chatom\Schema\Enums\IdStrategy;
    use Chatom\Schema\Exceptions\SchemaStateException;
    use Chatom\Schema\Internal\Components\AuditSchemaComponent;
    use Chatom\Schema\Internal\Components\CoreSchemaComponent;
    use Chatom\Schema\Internal\Data\CompiledSchema;
    use Chatom\Schema\Internal\Services\ConnectionIdentity;
    use Chatom\Schema\Internal\Services\LiveSchemaWriter;
    use Chatom\Schema\Internal\Services\SchemaComparator;
    use Chatom\Schema\Internal\Services\SchemaCompiler;
    use Chatom\Schema\Internal\Services\SchemaDoctor;
    use Chatom\Schema\Internal\Services\SchemaInspector;
    use Chatom\Schema\Internal\Services\SchemaMigrationFiles;
    use Chatom\Schema\Internal\Services\SchemaStepRunner;
    use Chatom\Webhooks\Internal\Schema\WebhooksSchemaComponent;
    use Illuminate\Database\Connection;
    use Illuminate\Filesystem\Filesystem;
    use Illuminate\Support\Facades\Artisan;
    use Illuminate\Support\Facades\DB;

    spl_autoload_register(static function (string $class): void {
        $p07 = rtrim((string) getenv('P07_CODE'), '/');
        $p04 = rtrim((string) getenv('P04_CODE'), '/');
        $roots = [
            'Chatom\\Schema\\' => "{$p07}/packages/core/src/Schema/",
            'Chatom\\Attachments\\Internal\\Schema\\' => "{$p07}/packages/attachments/src/Internal/Schema/",
            'Chatom\\Webhooks\\Internal\\Schema\\' => "{$p07}/packages/webhooks/src/Internal/Schema/",
            'Chatom\\Poll\\Internal\\Schema\\' => "{$p07}/packages/poll/src/Internal/Schema/",
            'Chatom\\Forum\\Internal\\Schema\\' => "{$p07}/packages/forum/src/Internal/Schema/",
            'Chatom\\Attributes\\' => "{$p04}/packages/core/src/Attributes/",
            'Chatom\\Errors\\' => "{$p04}/packages/core/src/Errors/",
        ];
        foreach ($roots as $prefix => $dir) {
            if (str_starts_with($class, $prefix)) {
                $file = $dir.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
                if (is_file($file)) {
                    require $file;
                }

                return;
            }
        }
    }, prepend: true);

    function p07Out(string $line = ''): void
    {
        $GLOBALS['p07'][] = $line;
    }

    function p07Components(): array
    {
        return [new CoreSchemaComponent, new AuditSchemaComponent, new AttachmentsSchemaComponent, new WebhooksSchemaComponent, new PollSchemaComponent, new ForumSchemaComponent('forum')];
    }

    /** @param  list<SchemaSpace>  $spaces */
    function p07Compile(array $spaces): CompiledSchema
    {
        $identities = [];
        foreach (config('database.connections') as $name => $config) {
            $identities[$name] = ConnectionIdentity::of($name, $config);
        }

        return (new SchemaCompiler)->compile(p07Components(), $spaces, $identities);
    }

    function p07Doctor(CompiledSchema $schema): SchemaDoctor
    {
        return new SchemaDoctor($schema, new SchemaStepRunner($schema, app('db')), new SchemaInspector, new SchemaComparator);
    }

    /** @param  list<string>  $journal */
    function p07Findings(CompiledSchema $schema, string $space, array $journal): void
    {
        $findings = p07Doctor($schema)->inspect($space, $journal);
        p07Out("doctor[{$space}] findings=".count($findings));
        foreach ($findings as $finding) {
            p07Out('  '.$finding->line());
        }
    }

    /** Live DDL without the data work (space_state insert): the golden DDL files contain schema only. */
    function p07DdlOnly(Connection $connection): Chatom\Schema\Internal\Contracts\SchemaWriter
    {
        return new class(new LiveSchemaWriter($connection)) implements Chatom\Schema\Internal\Contracts\SchemaWriter
        {
            public function __construct(private LiveSchemaWriter $live) {}

            public function connection(): Connection
            {
                return $this->live->connection();
            }

            public function create(string $table, Closure $define): void
            {
                $this->live->create($table, $define);
            }

            public function alter(string $table, Closure $define): void
            {
                $this->live->alter($table, $define);
            }

            public function drop(string $table): void
            {
                $this->live->drop($table);
            }

            public function createObject(Chatom\Schema\Internal\Data\SchemaObject $object): void
            {
                $this->live->createObject($object);
            }

            public function dropObject(Chatom\Schema\Internal\Data\SchemaObject $object): void
            {
                $this->live->dropObject($object);
            }

            public function backfill(Closure $work): void {}
        };
    }

    function p07Dump(Connection $connection): array
    {
        $out = [];
        $schema = $connection->getSchemaBuilder();
        $prefix = $connection->getTablePrefix();
        foreach ($schema->getTableListing(schemaQualified: false) as $table) {
            if ($table === 'migrations' || str_starts_with($table, 'sqlite_')) {
                continue;
            }
            $local = substr($table, strlen($prefix));
            $lines = [];
            foreach ($schema->getColumns($local) as $c) {
                $lines[] = '  C '.$c['name'].':'.$c['type'].($c['nullable'] ? '?' : '').($c['default'] !== null ? '='.$c['default'] : '').($c['auto_increment'] ? ' ai' : '');
            }
            $indexes = $schema->getIndexes($local);
            usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
            foreach ($indexes as $i) {
                $lines[] = '  I '.($i['primary'] ? '(primary)' : $i['name']).' ('.implode(',', $i['columns']).')'.($i['unique'] && ! $i['primary'] ? ' unique' : '');
            }
            foreach ($schema->getForeignKeys($local) as $f) {
                $lines[] = '  F ('.implode(',', $f['columns']).') -> '.$f['foreign_table'].'('.implode(',', $f['foreign_columns']).') '.$f['on_delete'];
            }
            $out[$table] = $lines;
        }
        ksort($out);

        return $out;
    }

    it('runs the P07 kernel and baseline end to end', function (): void {
        $root = realpath(__DIR__.'/../../');
        @mkdir("{$root}/p07-out");
        $GLOBALS['p07'] = [];
        config()->set('database.connections.second', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'x_', 'foreign_key_constraints' => true]);
        config()->set('database.connections.pg', ['driver' => 'pgsql', 'host' => 'pg.invalid', 'database' => 'chat', 'search_path' => 'public', 'prefix' => '']);
        config()->set('database.connections.my', ['driver' => 'mysql', 'host' => 'my.invalid', 'database' => 'chat', 'prefix' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci']);

        $spaces = [
            new SchemaSpace('default', true, 'testing', '', IdStrategy::Uuid7, 'chatom'),
            new SchemaSpace('crm', false, 'testing', '', IdStrategy::Bigint, 'crm_chat', ['attachments' => 'crm_files']),
            new SchemaSpace('forum', false, 'testing', '', IdStrategy::Uuid7, 'chatom_forum'),
            new SchemaSpace('eu', false, 'second', 'x_', IdStrategy::Ulid, 'chatom'),
        ];
        $schema = p07Compile($spaces);
        $runner = new SchemaStepRunner($schema, app('db'));
        $journal = [];

        p07Out('## 1 migrate every space (runner->up in migration order)');
        foreach ($schema->plan() as $step) {
            $runner->up($step->space, $step->component, $step->step);
            $journal[] = $step->migration;
        }
        p07Out('applied '.count($journal).' steps');
        foreach (array_keys($schema->spaces) as $space) {
            p07Findings($schema, $space, $journal);
        }
        $state = DB::connection('testing')->table('crm_chat_space_state')->first();
        p07Out("space_state[crm] id_strategy={$state->id_strategy} table_prefix={$state->table_prefix} table_map={$state->table_map} fingerprint=".substr($state->fingerprint, 0, 16));

        $dump = [];
        foreach (['testing', 'second'] as $connection) {
            foreach (p07Dump(DB::connection($connection)) as $table => $lines) {
                $dump[] = "== {$connection}:{$table}";
                array_push($dump, ...$lines);
            }
        }
        file_put_contents("{$root}/p07-out/baseline-sqlite.txt", implode("\n", $dump)."\n");
        p07Out('baseline-sqlite.txt tables='.count(array_filter($dump, static fn (string $l): bool => str_starts_with($l, '=='))));

        p07Out('');
        p07Out('## 2 negative controls (doctor must report each injected defect)');
        $db = DB::connection('testing');
        $db->statement('drop index crm_chat_messages_reply_to_id_idx');
        $db->getSchemaBuilder()->table('crm_chat_reactions', fn ($t) => $t->text('emoji')->change());
        $db->getSchemaBuilder()->create('crm_chat_extra', fn ($t) => $t->id());
        $db->getSchemaBuilder()->table('crm_chat_mentions', fn ($t) => $t->string('legacy')->nullable());
        p07Findings($schema, 'crm', $journal);

        p07Out('');
        p07Out('## 3 partial failure: step not journaled but its table exists');
        try {
            $runner->up('crm', 'core', '2026_10_01_000006_create_pins');
        } catch (SchemaStateException $e) {
            p07Out($e->errorCode().': '.$e->getMessage());
        }

        p07Out('');
        p07Out('## 4 repair');
        $withoutPins = array_values(array_diff($journal, ['2026_10_01_000006_chatom_crm_core_create_pins', '2026_10_01_000004_chatom_crm_core_create_messages']));
        try {
            p07Doctor($schema)->repairStep('crm', 'core', '2026_10_01_000006_create_pins', $withoutPins);
            throw new \RuntimeException('DA-03: SQLite actor lengths are unverified');
        } catch (SchemaStateException $e) {
            if ($e->errorCode() !== 'repair_refused' || ! str_contains($e->getMessage(), 'column-definition-unverified')) {
                throw $e;
            }
            p07Out('repair pins -> repair_refused (unverified SQLite actor lengths)');
        }
        try {
            p07Doctor($schema)->repairStep('crm', 'core', '2026_10_01_000004_create_messages', $withoutPins);
        } catch (SchemaStateException $e) {
            p07Out($e->errorCode().': '.$e->getMessage());
        }
        try {
            p07Doctor($schema)->repairStep('crm', 'core', '2026_10_01_000002_create_channels', $journal);
        } catch (SchemaStateException $e) {
            p07Out($e->errorCode().': '.$e->getMessage());
        }

        p07Out('');
        p07Out('## 5 drift: crm definition changed after the first migrate');
        $changed = p07Compile([$spaces[0], new SchemaSpace('crm', false, 'testing', '', IdStrategy::Uuid7, 'crm_chat', ['attachments' => 'crm_files']), $spaces[2], $spaces[3]]);
        $runner2 = new SchemaStepRunner($changed, app('db'));
        try {
            $runner2->up('crm', 'poll', '2026_10_01_000302_create_poll_votes');
        } catch (SchemaStateException $e) {
            p07Out($e->errorCode().': '.$e->getMessage());
        }
        $renamed = p07Compile([$spaces[0], new SchemaSpace('crm', false, 'testing', '', IdStrategy::Bigint, 'crm_chat', ['attachments' => 'crm_files', 'outbox' => 'crm_events']), $spaces[2], $spaces[3]]);
        try {
            p07Doctor($renamed)->acceptDefinition('crm', $journal);
        } catch (SchemaStateException $e) {
            p07Out($e->errorCode().' (before rename): '.strtok($e->getMessage(), "\n").' … '.substr_count($e->getMessage(), "\n - ").' difference(s)');
        }
        $db->statement('drop index crm_chat_outbox_event_id_unique');
        $db->statement('drop index crm_chat_outbox_status_available_at_idx');
        $db->getSchemaBuilder()->rename('crm_chat_outbox', 'crm_events');
        $db->getSchemaBuilder()->table('crm_events', function ($t): void {
            $t->unique(['event_id'], 'crm_events_event_id_unique');
            $t->index(['status', 'available_at'], 'crm_events_status_available_at_idx');
        });
        $db->getSchemaBuilder()->drop('crm_chat_extra');
        $db->getSchemaBuilder()->table('crm_chat_mentions', fn ($t) => $t->dropColumn('legacy'));
        $db->getSchemaBuilder()->table('crm_chat_reactions', fn ($t) => $t->string('emoji', 64)->change());
        $db->getSchemaBuilder()->table('crm_chat_messages', fn ($t) => $t->index(['reply_to_id'], 'crm_chat_messages_reply_to_id_idx'));
        try {
            p07Doctor($renamed)->acceptDefinition('crm', $journal);
            throw new \RuntimeException('DA-03: SQLite baseline lengths cannot prove accept-definition safe');
        } catch (SchemaStateException $e) {
            if ($e->errorCode() !== 'repair_refused' || ! str_contains($e->getMessage(), 'column-definition-unverified')) {
                throw $e;
            }
            p07Out('accept-definition after rename: repair_refused (unverified SQLite lengths); state unchanged');
        }
        p07Findings($renamed, 'crm', $journal);

        p07Out('');
        p07Out('## 6 uninstall');
        try {
            p07Doctor($renamed)->uninstallPlan('crm', 'core', $journal);
        } catch (SchemaStateException $e) {
            p07Out($e->errorCode().': '.$e->getMessage());
        }
        $plan = p07Doctor($renamed)->uninstallPlan('crm', 'poll', $journal);
        p07Out('uninstall poll: '.implode(', ', array_map(static fn ($s) => $s->step, $plan)));
        $runner3 = new SchemaStepRunner($renamed, app('db'));
        foreach ($plan as $step) {
            $runner3->down($step->space, $step->component, $step->step);
            $journal = array_values(array_diff($journal, [$step->migration]));
        }
        p07Out('crm poll tables left: '.count(array_filter($db->getSchemaBuilder()->getTableListing(schemaQualified: false), static fn ($t) => str_starts_with($t, 'crm_chat_poll'))));
        p07Findings($renamed, 'crm', $journal);

        p07Out('');
        p07Out('## 7 real migrator: thin files for a new space, migrate, rerun, partial failure, repair');
        $sales = new SchemaSpace('sales', false, 'testing', '', IdStrategy::Ulid, 'sales');
        $withSales = p07Compile([...$spaces, $sales]);
        app()->instance(SchemaStepRunner::class, new SchemaStepRunner($withSales, app('db')));
        $dir = "{$root}/p07-out/migrations";
        (new Filesystem)->deleteDirectory($dir);
        $report = (new SchemaMigrationFiles(new Filesystem))->sync($withSales, $dir, [], false, 'sales');
        p07Out('sync sales: '.json_encode(array_count_values(array_column($report, 'action'))));
        p07Out('sample file:');
        foreach (explode("\n", trim(file_get_contents($dir.'/2026_10_01_000002_chatom_sales_core_create_channels.php'))) as $line) {
            p07Out('  | '.$line);
        }
        $again = (new SchemaMigrationFiles(new Filesystem))->sync($withSales, $dir, (new Illuminate\Database\Migrations\Migrator(app('migration.repository'), app('db'), new Filesystem))->getMigrationFiles([$dir]), true, 'sales');
        p07Out('sync --check after writing: '.json_encode(array_count_values(array_column($again, 'action'))));
        Artisan::call('migrate', ['--path' => $dir, '--realpath' => true, '--force' => true]);
        $ran = DB::table('migrations')->orderBy('id')->pluck('migration')->all();
        p07Out('migrate: journal rows='.count($ran).' first='.$ran[0].' last='.$ran[count($ran) - 1]);
        p07Findings($withSales, 'sales', $ran);
        Artisan::call('migrate', ['--path' => $dir, '--realpath' => true, '--force' => true]);
        p07Out('second migrate: '.trim(Artisan::output()));
        DB::table('migrations')->where('migration', '2026_10_01_000005_chatom_sales_core_create_reactions')->delete();
        try {
            Artisan::call('migrate', ['--path' => $dir, '--realpath' => true, '--force' => true]);
            p07Out('UNEXPECTED: migrate succeeded');
        } catch (SchemaStateException $e) {
            p07Out('migrate after lost journal row: '.$e->errorCode());
        }
        $journalBefore = DB::table('migrations')->pluck('migration')->all();
        try {
            p07Doctor($withSales)->repairStep('sales', 'core', '2026_10_01_000005_create_reactions', $journalBefore);
            throw new \RuntimeException('DA-03: SQLite lengths must not be silently accepted');
        } catch (SchemaStateException $e) {
            expect($e->errorCode())->toBe('repair_refused');
            expect(DB::table('migrations')->pluck('migration')->all())->toBe($journalBefore);
            p07Out('repair after lost journal row: repair_refused; journal unchanged');
        }
        // Explicit manual cleanup in this isolated fixture, not automatic repair behavior.
        DB::connection('testing')->getSchemaBuilder()->drop('sales_reactions');
        Artisan::call('migrate', ['--path' => $dir, '--realpath' => true, '--force' => true]);
        p07Out('after manual fixture cleanup: migrate restored missing step');
        Artisan::call('migrate:rollback', ['--path' => $dir, '--realpath' => true, '--force' => true]);
        p07Out('rollback removed sales tables: '.var_export(! DB::connection('testing')->getSchemaBuilder()->hasTable('sales_reactions'), true));

        p07Out('');
        p07Out('## 8 DDL for PostgreSQL and MySQL (pretend) + recorded objects');
        foreach (['pg' => 'pgsql', 'my' => 'mysql'] as $connectionName => $driver) {
            $ddlSpaces = [
                new SchemaSpace('default', true, $connectionName, '', IdStrategy::Uuid7, 'chatom'),
                new SchemaSpace('forum', false, $connectionName, '', IdStrategy::Uuid7, 'chatom_forum'),
                new SchemaSpace('crm', false, $connectionName, '', IdStrategy::Bigint, 'crm_chat'),
            ];
            $ddlSchema = p07Compile($ddlSpaces);
            $connection = DB::connection($connectionName);
            $queries = $connection->pretend(static function () use ($ddlSchema, $connection): void {
                foreach ($ddlSchema->plan() as $step) {
                    $class = $step->class;
                    (new $class)->up(new Chatom\Schema\SpaceSchema($ddlSchema->space($step->space), $step->component, $ddlSchema->components[$step->component]['tables'], $ddlSchema->referenceable($step->component), p07DdlOnly($connection)));
                }
            });
            $sql = array_map(static fn (array $q): string => rtrim($q['query'], ';').';', $queries);
            file_put_contents("{$root}/p07-out/ddl-{$driver}.sql", implode("\n", $sql)."\n");
            $recorded = (new SchemaStepRunner($ddlSchema, app('db')))->record($ddlSpaces[1], $ddlSchema->plan('forum'), $connection);
            $objects = [];
            foreach ($recorded->tables as $table => $definition) {
                foreach ($definition['objects'] as $name => $object) {
                    $objects[] = "{$object['kind']}:{$name}";
                }
            }
            sort($objects);
            p07Out("{$driver}: statements=".count($sql).' max identifier='.max(array_map('strlen', array_merge(...array_map(static fn ($q) => preg_match_all('/"([^"]+)"|`([^`]+)`/', $q, $m) ? array_filter([...$m[1], ...$m[2]]) : [], $sql)))).' forum objects='.count($objects));
            foreach ($objects as $object) {
                p07Out("  {$object}");
            }
        }

        file_put_contents("{$root}/p07-out/harness.out", implode("\n", $GLOBALS['p07'])."\n");
        expect(true)->toBeTrue();
    });
}
