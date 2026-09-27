<?php
declare(strict_types=1);
namespace Chatom\Errors\Enums {
    // Planned P07 enum additions; no recorder/inspector/comparator/doctor/journal doubles.
    enum ErrorCode: string {
        case InvalidSchema='invalid_schema'; case SchemaConflict='schema_conflict';
        case SpaceDefinitionDrift='space_definition_drift'; case RepairRefused='repair_refused';
        public function category(): ErrorCategory { return ErrorCategory::Conflict; }
    }
}
namespace {
    require dirname(__DIR__).'/design-remediation-2026-09-27/bootstrap.php';
    use Chatom\Schema\Contracts\SchemaStep;
    use Chatom\Schema\Data\SchemaSpace;
    use Chatom\Schema\Enums\IdStrategy;
    use Chatom\Schema\Exceptions\SchemaStateException;
    use Chatom\Schema\Internal\Data\{CompiledSchema,ExpectedSchema,SchemaObject};
    use Chatom\Schema\Internal\Services\{LiveSchemaWriter,RecordingSchemaWriter,SchemaStepRunner,SchemaDoctor,SchemaInspector,SchemaComparator,ObjectDefinition};
    use Chatom\Schema\SpaceSchema;
    use Illuminate\Database\Schema\Blueprint;

    final class AuditSchemaStep implements SchemaStep {
        public static bool $withString = false;
        public function up(SpaceSchema $s): void {
            $s->create('proof', static function(Blueprint $t): void {
                $t->integer('score');
                if (self::$withString) { $t->string('label',64); }
            });
        }
        public function down(SpaceSchema $s): void { $s->drop('proof'); }
    }
    $db=databaseManager(); $connection=$db->connection('sqlite'); isolated($connection);
    $space=new SchemaSpace('audit',false,'sqlite','',IdStrategy::Uuid7,'reaudit');
    $stepId='2026_10_01_000001_audit';
    $compiled=new CompiledSchema(['audit'=>['tables'=>['proof'],'depends_on'=>[],'steps'=>[$stepId=>AuditSchemaStep::class]]],['audit'=>$space],['audit'=>['audit']]);
    $runner=new SchemaStepRunner($compiled,$db);
    $doctor=new SchemaDoctor($compiled,$runner,new SchemaInspector,new SchemaComparator);
    $repository=new Illuminate\Database\Migrations\DatabaseMigrationRepository($db,'audit_migrations');
    $repository->setSource('sqlite'); $repository->createRepository();
    $journal=new Chatom\Schema\Internal\Console\MigrationJournal(new Illuminate\Database\Migrations\Migrator($repository,$db,new Illuminate\Filesystem\Filesystem),$repository,'/tmp/no-product-migrations');
    $application=new Illuminate\Foundation\Application('/tmp');
    $application->instance('env','testing'); $application->instance(SchemaDoctor::class,$doctor);
    $application->instance(Chatom\Schema\Internal\Console\MigrationJournal::class,$journal);
    $command=new Chatom\Schema\Internal\Console\SchemaRepairCommand; $command->setLaravel($application);
    $tester=new Symfony\Component\Console\Tester\CommandTester($command);
    $arguments=['--space'=>'audit','--component'=>'audit','--step'=>$stepId];
    $live=new SpaceSchema($space,'audit',['proof'],['proof'],new LiveSchemaWriter($connection));
    (new AuditSchemaStep)->up($live);
    $expected=$runner->record($space,$compiled->plan(),$connection);
    $actual=(new SchemaInspector)->actual($connection,$expected->tableNames(),$expected);
    demand((new SchemaComparator)->compare($expected,$actual,'sqlite')===[],'Exact integer shape disagrees');
    demand($tester->execute($arguments)===0,'Exact repair refused');
    demand(count($journal->ran())===1,'Exact repair did not record migration');
    $journal->forget($journal->ran()[0]);
    echo "SQLite real inspector + comparator + repair command: exact integer schema accepted, one migration recorded\n";
    $connection->getSchemaBuilder()->drop('reaudit_proof'); AuditSchemaStep::$withString=true; (new AuditSchemaStep)->up($live);
    $before=$journal->ran();
    try { $doctor->repairStep('audit','audit',$stepId,[]); throw new RuntimeException('Unsafe SQLite varchar proof accepted'); }
    catch(SchemaStateException $ex) { demand($ex->errorCode()==='repair_refused','Wrong refusal'); }
    demand($tester->execute($arguments)===1,'Unproven length command accepted');
    demand($journal->ran()===$before,'Refusal changed journal');
    echo "SQLite varchar length unprovable: repair_refused, command exit1, journal unchanged\n";

    // Real Laravel recording, then explicitly synthetic server metadata: no PG/MySQL connection is opened.
    foreach(['pgsql','mysql'] as $driver) {
        $recorder=new RecordingSchemaWriter($db->connection($driver));
        $recorder->create('shape',static function(Blueprint $t): void {
            $t->string('name',64); $t->decimal('amount',12,4); $t->dateTime('at',3); $t->unsignedInteger('score');
        });
        $recorder->createObject(new SchemaObject(kind:'check',name:'score_check',table:'shape',expression:'score >= 0'));
        $cols=$recorder->schema->tables['shape']['columns'];
        demand($cols['name']['length']===64 && $cols['amount']['total']===12 && $cols['amount']['places']===4 && $cols['at']['precision']===3 && $cols['score']['unsigned']===true,'Recorder lost attributes');
        $table=['columns'=>[], 'indexes'=>[], 'foreign_keys'=>[], 'objects'=>['score_check'=>['kind'=>'check','definition'=>$driver==='pgsql'?'(score >= 0)':'(`score` >= 0)','enforced'=>true]]];
        $types=$driver==='pgsql'?['character varying(64)','numeric(12,4)','timestamp(3) without time zone','integer']:['varchar(64)','decimal(12,4)','datetime(3)','int unsigned'];
        foreach(array_keys($cols) as $i=>$name) {
            $table['columns'][]=['name'=>$name,'type'=>$types[$i],'nullable'=>false,'auto_increment'=>false,'collation'=>'utf8mb4_unicode_ci','collation_identity'=>'pg_catalog.default'];
        }
        $cmp=new SchemaComparator;
        demand($cmp->compare($recorder->schema,['shape'=>$table],$driver)===[],'Exact synthetic shape rejected');
        foreach([0=>str_replace('64','1',$types[0]),1=>str_replace('12,4','12,2',$types[1]),2=>str_replace('(3)','(0)',$types[2])] as $index=>$type) {
            $bad=$table; $bad['columns'][$index]['type']=$type;
            demand(count($cmp->compare($recorder->schema,['shape'=>$bad],$driver))>0,'Comparator hid parameter drift');
        }
        if($driver==='mysql') { $bad=$table; $bad['columns'][3]['type']='int'; demand($cmp->compare($recorder->schema,['shape'=>$bad],$driver)!==[],'Unsigned drift hidden'); }
        foreach(['score >= -1','score > 0','score <= 0',"score >= '0'",'score >= 0 OR true','abs(score) >= 0','TRUE',"score >= 0 /*comment*/"] as $expression) {
            $bad=$table; $bad['objects']['score_check']['definition']=$expression;
            demand($cmp->compare($recorder->schema,['shape'=>$bad],$driver)!==[],'CHECK drift hidden: '.$expression);
        }
        foreach(['function','trigger'] as $kind) {
            $unknown=clone $recorder->schema; $unknown->tables['shape']['objects']['score_check']=['kind'=>$kind,'definition'=>'identical'];
            $bad=$table; $bad['objects']['score_check']=['kind'=>$kind,'definition'=>'identical'];
            demand($cmp->compare($unknown,['shape'=>$bad],$driver)!==[],'Unsupported object accepted');
        }
        echo "$driver real recorder + comparator on synthetic full-type/server-rendering fixtures: length/scale/precision/unsigned and literal/operator/CHECK drift refused; functions/triggers unverified\n";
    }
    foreach(["status = 'A'","status = 'a'",'score::int >= 0','(score >= 0) OR (score < -1)','score IN (0,1)','score >= +0'] as $sql) {
        demand(ObjectDefinition::check($sql)===null,'Unsupported CHECK was normalized: '.$sql);
    }
    echo "Unsupported CHECK strings/casts/boolean forms remain unverified; defaults outside the stated contract\n";
}
