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
        public static string $expression = 'score >= 0';
        public function up(SpaceSchema $schema): void {
            $schema->create('actors', static function (Blueprint $table) use ($schema): void {
                $table->string('actor_id', 64);
                $table->decimal('amount', 12, 4);
                $table->dateTime('at', 3);
                $table->integer('score');
                $schema->check($table, 'score_check', self::$expression);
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
    $compiled = new CompiledSchema(['proof' => ['tables' => ['actors'], 'depends_on' => [], 'steps' => [$stepId => ProofStep::class]]], ['proof' => $space], ['proof' => ['proof']]);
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
    $live = new SpaceSchema($space, 'proof', ['actors'], ['actors'], new LiveSchemaWriter($connection));
    $step = new ProofStep;
    $fresh = static function () use ($step, $live, $connection): void {
        $connection->getSchemaBuilder()->dropIfExists('da03_actors');
        $step->up($live);
    };
    $expectRefusal = static function (string $case, string $finding) use ($doctor, $stepId, $tester, $arguments, $journal): void {
        $before = $journal->ran();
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
    };
    $fresh();
    $migration = $doctor->repairStep('proof', 'proof', $stepId, []);
    demand($migration === $compiled->plan()[0]->migration, 'Positive proof returned wrong migration');
    echo "exact length/decimal/datetime/CHECK: repair allowed {$migration}\n";
    demand($tester->execute($arguments) === 0, 'Positive repair command failed');
    demand($journal->ran() === [$migration], 'Positive command did not record exactly one migration');
    $journal->forget($migration);
    $connection->statement($driver === 'pgsql' ? 'ALTER TABLE da03_actors ALTER COLUMN actor_id TYPE varchar(1)' : 'ALTER TABLE da03_actors MODIFY actor_id varchar(1) NOT NULL');
    $expectRefusal('varchar(64) vs varchar(1)', 'column-type');
    $fresh();
    $connection->statement($driver === 'pgsql' ? 'ALTER TABLE da03_actors ALTER COLUMN actor_id TYPE varchar(64) COLLATE "C"' : 'ALTER TABLE da03_actors MODIFY actor_id varchar(64) COLLATE utf8mb4_bin NOT NULL');
    $expectRefusal('changed collation', 'column-collation');
    $fresh();
    $connection->statement($driver === 'pgsql' ? 'ALTER TABLE da03_actors ALTER COLUMN amount TYPE numeric(12,2)' : 'ALTER TABLE da03_actors MODIFY amount decimal(12,2) NOT NULL');
    $expectRefusal('decimal scale 4 vs 2', 'column-type');
    $fresh();
    $connection->statement($driver === 'pgsql' ? 'ALTER TABLE da03_actors ALTER COLUMN at TYPE timestamp(0)' : 'ALTER TABLE da03_actors MODIFY at datetime NOT NULL');
    $expectRefusal('datetime precision 3 vs 0', 'column-type');
    $fresh();
    $connection->statement('ALTER TABLE da03_actors '.($driver === 'pgsql' ? 'DROP CONSTRAINT' : 'DROP CHECK').' da03_actors_score_check');
    $connection->statement('ALTER TABLE da03_actors ADD CONSTRAINT da03_actors_score_check CHECK (true)');
    $expectRefusal('same-name CHECK(true)', 'object-definition-unverified');
    $fresh();
    $connection->statement('ALTER TABLE da03_actors '.($driver === 'pgsql' ? 'DROP CONSTRAINT' : 'DROP CHECK').' da03_actors_score_check');
    $connection->statement('ALTER TABLE da03_actors ADD CONSTRAINT da03_actors_score_check CHECK (score >= -1)');
    $expectRefusal('same-name CHECK(score >= -1)', 'object-definition');
    if ($driver === 'mysql') {
        $fresh();
        $connection->statement('ALTER TABLE da03_actors MODIFY score int unsigned NOT NULL');
        $expectRefusal('signed vs unsigned', 'column-type');
        $fresh();
        $connection->statement('ALTER TABLE da03_actors ALTER CHECK da03_actors_score_check NOT ENFORCED');
        $expectRefusal('not enforced CHECK', 'object-definition');
    } else {
        $fresh();
        $connection->statement('ALTER TABLE da03_actors DROP CONSTRAINT da03_actors_score_check');
        $connection->statement('ALTER TABLE da03_actors ADD CONSTRAINT da03_actors_score_check CHECK (score >= 0) NOT VALID');
        $expectRefusal('NOT VALID CHECK', 'object-definition');
    }
    ProofStep::$expression = 'abs(score) >= 0';
    $fresh();
    $expectRefusal('identical unsupported CHECK definition', 'object-definition-unverified');
    ProofStep::$expression = 'score >= 0';
    $fresh();
    $expected = $runner->record($space, $compiled->plan(), $connection);
    $actual = (new SchemaInspector)->actual($connection, $expected->tableNames(), $expected);
    unset($actual['da03_actors']['columns'][0]['type']);
    $findings = (new SchemaComparator)->compare($expected, $actual, $driver);
    demand(count(array_filter($findings, static fn ($f) => $f->kind === 'column-definition-unverified')) > 0, 'Missing metadata must refuse');
    echo "missing full type metadata: unverified\n";
    $connection->getSchemaBuilder()->drop('da03_actors');
    $connection->getSchemaBuilder()->drop('da03_migrations');
    if ($driver === 'pgsql') {
        ProofStep::$expression = 'score >= 0';
        $fresh();
        $connection->statement('ALTER TABLE da03_actors DROP CONSTRAINT da03_actors_score_check');
        $connection->statement('ALTER TABLE da03_actors ADD CONSTRAINT da03_actors_score_check CHECK (score >= 0) NO INHERIT');
        $expectRefusal('CHECK NO INHERIT modifier', 'object-definition-unverified');
    }
    echo "{$driver}: real recorder/inspector/comparator/doctor/command, journal unchanged on refusal OK\n";
}
