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
    $migration = $doctor->repairStep('proof', 'proof', $stepId, []);
    demand($migration === $compiled->plan()[0]->migration, 'Positive proof returned wrong migration');
    echo "exact ordinary FK: repair allowed {$migration}\n";
    demand($tester->execute($arguments) === 0, 'Positive repair command failed');
    demand($journal->ran() === [$migration], 'Positive command did not record exactly one migration');
    $journal->forget($migration);
    $repository->log('round2_unrelated_sentinel', 7);
    echo "ordinary FK: real command records exactly one migration\n";
    $change = static function (string $tail, string $delete = 'CASCADE', string $match = '') use ($connection, $driver): void {
        $connection->statement('ALTER TABLE da03_actors DROP '.($driver === 'pgsql' ? 'CONSTRAINT' : 'FOREIGN KEY').' da03_actors_parent_fk');
        $connection->statement('ALTER TABLE da03_actors ADD CONSTRAINT da03_actors_parent_fk FOREIGN KEY (parent_id) REFERENCES da03_parents(id) '.$match.' ON DELETE '.$delete.' '.$tail);
    };
    if ($driver === 'pgsql') {
        $connection->statement('CREATE SCHEMA audit_other');
        $connection->statement('CREATE TABLE audit_other.da03_parents (id integer primary key)');
        $connection->statement('ALTER TABLE da03_actors DROP CONSTRAINT da03_actors_parent_fk');
        $connection->statement('ALTER TABLE da03_actors ADD CONSTRAINT da03_actors_parent_fk FOREIGN KEY (parent_id) REFERENCES audit_other.da03_parents(id) ON DELETE CASCADE');
        $expectRefusal('same-name FK other target schema', 'foreign-key-definition-unverified');
    }
    $change('ON UPDATE CASCADE');
    $expectRefusal('same-name FK ON UPDATE CASCADE vs NO ACTION', 'foreign-key-shape');
    $change('ON UPDATE NO ACTION', 'RESTRICT');
    $expectRefusal('same-name FK ON DELETE drift', 'foreign-key-shape');
    if ($driver === 'pgsql') {
        $change('ON UPDATE NO ACTION', 'CASCADE', 'MATCH FULL');
        $expectRefusal('MATCH FULL', 'foreign-key-definition-unverified');
        $change('ON UPDATE NO ACTION', 'SET NULL (parent_id)');
        $expectRefusal('delete-column subset', 'foreign-key-definition-unverified');
        foreach (['DEFERRABLE', 'DEFERRABLE INITIALLY DEFERRED', 'NOT VALID'] as $modifier) {
            $change('ON UPDATE NO ACTION '.$modifier);
            $expectRefusal('FK '.$modifier, 'foreign-key-definition-unverified');
        }
        $change('ON UPDATE RESTRICT');
        $expectRefusal('PG RESTRICT differs from NO ACTION', 'foreign-key-shape');
    }
    $change('ON UPDATE NO ACTION');
    $connection->statement('CREATE INDEX da03_temp_idx ON da03_actors (parent_id)');
    $connection->statement('DROP INDEX da03_actors_parent_idx'.($driver === 'mysql' ? ' ON da03_actors' : ''));
    $connection->statement('CREATE UNIQUE INDEX da03_actors_parent_idx ON da03_actors (parent_id)');
    $connection->statement('DROP INDEX da03_temp_idx'.($driver === 'mysql' ? ' ON da03_actors' : ''));
    $expectRefusal('UNIQUE modifiers outside proof', 'index-definition-unverified');
    // MySQL keeps its FK index dependency: restore a second index before dropping UNIQUE.
    $connection->statement('CREATE INDEX da03_temp_idx ON da03_actors (parent_id)');
    $connection->statement('DROP INDEX da03_actors_parent_idx'.($driver === 'mysql' ? ' ON da03_actors' : ''));
    $connection->statement('CREATE INDEX da03_actors_parent_idx ON da03_actors (parent_id)');
    $connection->statement('DROP INDEX da03_temp_idx'.($driver === 'mysql' ? ' ON da03_actors' : ''));
    ProofStep::$modifier = 'deferrable';
    $expectRefusal('unsupported expected definition attrs', 'foreign-key-definition-unverified');
    ProofStep::$modifier = null;
    $recorded = new Chatom\Schema\Internal\Services\RecordingSchemaWriter($connection);
    $step->up(new SpaceSchema($space, 'proof', ['actors'], ['actors', 'parents'], $recorded));
    $inspector = new SchemaInspector;
    $actual = $inspector->actual($connection, ['da03_actors'], $recorded->schema);
    foreach (['on_delete', 'on_update', 'definition_verified'] as $missing) {
        $incomplete = $actual;
        unset($incomplete['da03_actors']['foreign_keys'][0][$missing]);
        $findings = (new SchemaComparator)->compare($recorded->schema, $incomplete, $driver);
        demand(in_array('foreign-key-definition-unverified', array_column($findings, 'kind'), true), 'Missing metadata accepted: '.$missing);
        echo 'Missing '.$missing.': unverified'.PHP_EOL;
    }
    demand($journal->ran() === ['round2_unrelated_sentinel'], 'Final journal changed');
    echo "FK proof finished; journal unchanged after every negative command\n";
}
