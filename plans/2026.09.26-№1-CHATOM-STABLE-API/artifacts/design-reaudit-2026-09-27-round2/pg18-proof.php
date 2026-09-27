<?php

declare(strict_types=1);

namespace Chatom\Errors\Enums {
    // P07 cases are planned additions to P04 ErrorCode, as in the existing design harness.
    enum ErrorCode: string {
        case InvalidSchema = 'invalid_schema';
        case SchemaConflict = 'schema_conflict';
        case SpaceDefinitionDrift = 'space_definition_drift';
        case RepairRefused = 'repair_refused';
        public function category(): ErrorCategory { return ErrorCategory::Conflict; }
    }
}

namespace {
    require __DIR__.'/bootstrap.php';

    use Chatom\Schema\Contracts\SchemaStep;
    use Chatom\Schema\Data\SchemaSpace;
    use Chatom\Schema\Enums\IdStrategy;
    use Chatom\Schema\Exceptions\SchemaStateException;
    use Chatom\Schema\Internal\Data\CompiledSchema;
    use Chatom\Schema\Internal\Services\{SchemaStepRunner, SchemaDoctor, SchemaInspector, SchemaComparator, LiveSchemaWriter};
    use Chatom\Schema\SpaceSchema;
    use Illuminate\Database\Schema\Blueprint;

    final class ProofStep implements SchemaStep {
        public static ?string $modifier = null;
        public function up(SpaceSchema $schema): void {
            $schema->create('actors', static function (Blueprint $table) use ($schema): void {
                $table->integer('parent_id');
                $table->integer('score');
                $schema->check($table, 'score_check', 'score >= 0');
                $schema->index($table, ['parent_id'], 'parent_idx');
                $schema->foreign($table, 'parent_id', 'parents', 'parent_fk');
                $fk = array_values(array_filter($table->getCommands(), static fn ($command) => $command->name === 'foreign'))[0];
                if (self::$modifier !== null) { $fk->{self::$modifier}(true); }
            });
        }
        public function down(SpaceSchema $schema): void { $schema->drop('actors'); }
    }

    echo 'PDO drivers: '.implode(',', PDO::getAvailableDrivers())."\n";
    demand(count(array_diff(['pgsql', 'mysql', 'sqlite'], PDO::getAvailableDrivers())) === 0, 'Missing PDO drivers');
    $driver = $argv[1] ?? 'pgsql';
    demand(in_array($driver, ['pgsql', 'mysql'], true), 'Probe allows only own PG/MySQL');
    $db = databaseManager();
    $connection = $db->connection($driver);
    isolated($connection);
    echo 'Server: '.json_encode($connection->selectOne('select version() as version'))."\n";
    $space = new SchemaSpace('proof', false, $driver, '', IdStrategy::Uuid7, 'da03');
    $stepId = '2026_10_01_000001_create_actors';
    $compiled = new CompiledSchema(['proof' => ['tables' => ['actors', 'parents'], 'depends_on' => [], 'steps' => [$stepId => ProofStep::class]]], ['proof' => $space], ['proof' => ['proof']]);
    $runner = new SchemaStepRunner($compiled, $db);
    $doctor = new SchemaDoctor($compiled, $runner, new SchemaInspector, new SchemaComparator);
    $repository = new Illuminate\Database\Migrations\DatabaseMigrationRepository($db, 'da03_migrations');
    $repository->setSource($driver);
    $connection->getSchemaBuilder()->dropIfExists('da03_migrations');
    $repository->createRepository();
    $journal = new Chatom\Schema\Internal\Console\MigrationJournal(
        new Illuminate\Database\Migrations\Migrator($repository, $db, new Illuminate\Filesystem\Filesystem),
        $repository, '/tmp/no-product-migrations',
    );
    $application = new Illuminate\Foundation\Application('/tmp');
    $application->instance('env', 'testing');
    $application->instance(SchemaDoctor::class, $doctor);
    $application->instance(Chatom\Schema\Internal\Console\MigrationJournal::class, $journal);
    $command = new Chatom\Schema\Internal\Console\SchemaRepairCommand;
    $command->setLaravel($application);
    $tester = new Symfony\Component\Console\Tester\CommandTester($command);
    $arguments = ['--space' => 'proof', '--component' => 'proof', '--step' => $stepId];
    $live = new SpaceSchema($space, 'proof', ['actors'], ['actors', 'parents'], new LiveSchemaWriter($connection));
    $step = new ProofStep;
    $fresh = static function () use ($step, $live, $connection): void {
        $connection->getSchemaBuilder()->dropIfExists('da03_actors');
        $step->up($live);
    };
    $expectRefusal = static function (string $case, string $finding) use ($doctor, $stepId, $tester, $arguments, $journal, $connection): void {
        $before = $journal->ran();
        $rowsBefore = json_encode($connection->table('da03_migrations')->orderBy('id')->get()->all(), JSON_THROW_ON_ERROR);
        try {
            $doctor->repairStep('proof', 'proof', $stepId, []);
            throw new RuntimeException("{$case}: unsafe repair accepted");
        } catch (SchemaStateException $e) {
            demand($e->errorCode() === 'repair_refused', 'Wrong error code');
            demand(str_contains($e->getMessage(), $finding), "Missing {$finding}: ".$e->getMessage());
            echo "{$case}: repair_refused ({$finding})\n";
        }
        demand($tester->execute($arguments) === 1, 'Real repair command must fail');
        demand($journal->ran() === $before, 'Refused repair changed migrations journal');
        demand(json_encode($connection->table('da03_migrations')->orderBy('id')->get()->all(), JSON_THROW_ON_ERROR) === $rowsBefore, 'Refused repair changed full journal rows');
        echo 'Full journal rows unchanged sha256='.hash('sha256', $rowsBefore).PHP_EOL;
    };
    $connection->getSchemaBuilder()->dropIfExists('da03_actors');
    $connection->getSchemaBuilder()->create('da03_parents', static function (Blueprint $table): void { $table->integer('id')->primary(); });
    $fresh();
    $debugRecorder = new Chatom\Schema\Internal\Services\RecordingSchemaWriter($connection);
    $step->up(new SpaceSchema($space, 'proof', ['actors'], ['actors', 'parents'], $debugRecorder));
    echo json_encode(['expected' => $debugRecorder->schema, 'actual' => (new SchemaInspector)->actual($connection, ['da03_actors'], $debugRecorder->schema)]).PHP_EOL;
    demand(str_starts_with($connection->getServerVersion(), '18.'), 'Expected isolated PG18');
    $repository->log('independent_pg18_sentinel', 7);
    $expectRefusal('PG18 ordinary FK outside bounded version proof', 'foreign-key-definition-unverified');
    $expectRefusal('PG18 ordinary CHECK outside bounded version proof', 'object-definition-unverified');
    $connection->statement('ALTER TABLE da03_actors DROP CONSTRAINT da03_actors_score_check');
    $connection->statement('ALTER TABLE da03_actors ADD CONSTRAINT da03_actors_score_check CHECK (score >= 0) NOT ENFORCED');
    $connection->statement('ALTER TABLE da03_actors ALTER CONSTRAINT da03_actors_parent_fk NOT ENFORCED');
    $catalog = $connection->select("select conname, convalidated, conenforced, conperiod from pg_constraint where conrelid = 'da03_actors'::regclass and contype in ('c', 'f') order by conname");
    foreach ($catalog as $row) { demand($row->conenforced === false && $row->convalidated === false, 'Expected disabled real constraint'); }
    $connection->statement('INSERT INTO da03_actors (parent_id, score) VALUES (999, -1)');
    demand($connection->table('da03_actors')->count() === 1, 'Violation insert should demonstrate disabled constraints');
    echo json_encode(['catalog'=>$catalog, 'violation_insert_succeeded'=>true, 'actual'=>(new SchemaInspector)->actual($connection, ['da03_actors'], $debugRecorder->schema)]).PHP_EOL;
    $expectRefusal('PG18 same-name NOT ENFORCED FK', 'foreign-key-definition-unverified');
    $expectRefusal('PG18 same-name/expr NOT ENFORCED CHECK', 'object-definition-unverified');
    demand($journal->ran() === ['independent_pg18_sentinel'], 'PG18 journal changed');
    echo "PG18 bounded version proof refuses ordinary and disabled constraints; journal unchanged\n";
}
