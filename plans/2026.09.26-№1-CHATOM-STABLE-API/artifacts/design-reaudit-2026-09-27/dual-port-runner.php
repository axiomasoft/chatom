<?php
declare(strict_types=1);

// Loads the inspected real dual-port adapter and exercises both ports on :memory:.
require dirname(__DIR__).'/design-remediation-2026-09-27/dual-port.php';

use Chatom\Operations\Internal\Pipeline\{CompiledPipeline,CompiledPipelines,CompiledStage,OperationRunner,OperationStart,ReceiptOutcome};
use Chatom\Operations\Internal\Pipeline\Contracts\{OperationCommand,OperationObserver,ReceiptGate,ReceiptPolicy,StageResolver};
use Chatom\Operations\Pipeline\{Effects,OperationContext,Phase,Stage};

final class AuditAfterCommit implements Stage {
    public static array $seen = [];
    public function handle(OperationContext $context): void { self::$seen[] = $context->operationId(); }
}
final class AuditPersist implements Stage {
    public function handle(OperationContext $context): void {
        if ($context->operationId() === 'persist-throws') { throw new RuntimeException('persist-failure'); }
    }
}
$pipeline = new CompiledPipeline('audit.operation', [
    new CompiledStage('persist',Phase::Persist,AuditPersist::class,Effects::Db,null,[],[],true),
    new CompiledStage('notify',Phase::AfterCommit,AuditAfterCommit::class,Effects::External,null,[],[],true),
],null);
$resolver = new class implements StageResolver { public function make(string $class): object { return new $class; } };
$receipt = new class implements ReceiptGate {
    public function execute(ReceiptPolicy $policy,OperationContext $context,Closure $work): ReceiptOutcome { throw new RuntimeException('Unexpected receipt path'); }
};
$observer = new class implements OperationObserver {
    public function completed(OperationContext $context): void {}
    public function afterCommitFailed(OperationContext $context,string $stage,Throwable $exception): void { throw $exception; }
};
$runner = new OperationRunner(new CompiledPipelines(['audit.operation'=>$pipeline]),$resolver,$adapter,$receipt,$observer);
$command = new class implements OperationCommand { public function targetSpace(): ?string { return 'a-space-not-a-connection'; } };
$start = static fn(string $op): OperationStart => new OperationStart('audit.operation',$op,$id,'sqlite',Chatom\Actors\Data\ActorRef::of('user','42'),Chatom\Actors\Enums\ActorKind::Human,$command);
$adapter->run($id,function() use ($runner,$start): void {
    $runner->run($start('outer-commit'));
    demand(AuditAfterCommit::$seen === [],'Runner fired before outer commit');
});
demand(AuditAfterCommit::$seen === ['outer-commit'],'Runner did not call real connection port on commit');
try {
    $adapter->run($id,function() use ($runner,$start): void { $runner->run($start('outer-rollback')); throw new RuntimeException('outer'); });
} catch (RuntimeException $ex) { demand($ex->getMessage()==='outer','Unexpected outer failure'); }
try { $runner->run($start('persist-throws')); }
catch (RuntimeException $ex) { demand($ex->getMessage()==='persist-failure','Unexpected persist failure'); }
demand(AuditAfterCommit::$seen === ['outer-commit'],'Rolled-back runner callback survived');
$runner->run($start('standalone-commit'));
demand(AuditAfterCommit::$seen === ['outer-commit','standalone-commit'],'Standalone callback failed');
demand($adapter->level('sqlite')===0,'Leaked transaction');
echo "sqlite: actual OperationRunner -> actual dual-port adapter; outer commit/rollback, persist rollback, standalone commit OK\n";
