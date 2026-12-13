<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Messages\Internal\Services\RejectionReasons;
use Chatom\Operations\Exceptions\PipelineViolationException;
use Chatom\Operations\Internal\Pipeline\Contracts\OperationObserver;
use Chatom\Operations\Internal\Pipeline\Contracts\StageResolver;
use Chatom\Operations\Internal\Pipeline\OperationRunner;
use Chatom\Operations\Internal\Pipeline\OperationStart;
use Chatom\Operations\Internal\Pipeline\RunningOperation;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\TenantKey;
use Chatom\Spaces\Exceptions\TenantContextMismatchException;
use Chatom\Tests\Unit\Operations\Pipeline\Support\Resolver;
use Chatom\Tests\Unit\Operations\Pipeline\Support\ScriptedStage;
use Chatom\Tests\Unit\Operations\Pipeline\Support\SendInput;
use Packman\Context\Exceptions\ScopeUnavailableException;

use function Chatom\Tests\Unit\Operations\Pipeline\Support\compile;
use function Chatom\Tests\Unit\Operations\Pipeline\Support\expectedSection;
use function Chatom\Tests\Unit\Operations\Pipeline\Support\initialize;
use function Chatom\Tests\Unit\Operations\Pipeline\Support\plugins;
use function Chatom\Tests\Unit\Operations\Pipeline\Support\run;
use function Chatom\Tests\Unit\Operations\Pipeline\Support\stageClass;
use function Chatom\Tests\Unit\Operations\Pipeline\Support\trace;

require_once __DIR__.'/Support/fixtures.php';

it('preserves the accepted transaction and after-commit traces', function (int $number, string $body, array $changes, ?string $key): void {
    [$db, $receipts] = initialize();
    foreach ($changes as $id => $action) {
        ScriptedStage::$script[stageClass($id)] = $action;
    }
    $actual = trace(fn () => run(compile(plugins()), $db, $receipts, new SendInput(null, $body, $key), 'op-'.$number));
    expect($actual)->toBe(expectedSection($number))->and($db->level('main'))->toBe(0);
})->with([
    'happy path' => [4, '  hello  ', [], null],
    'validate failure' => [5, 'voice-message', ['voice-message.probe' => 'throw'], null],
    'project rollback' => [6, 'with file', ['attachments.persist' => 'throw'], null],
    'receipt rollback and deferred exception' => [7, 'with file', ['attachments.persist' => 'throw'], 'k-7'],
    'isolated after-commit failure' => [9, 'hi', ['broadcasting.message-created' => 'fail'], null],
    'unchanged skips projections and effects' => [10, 'same', [], null],
]);

it('retries a failed receipt and replays a committed receipt without side effects', function (): void {
    [$db, $receipts] = initialize();
    $receipts->receipts['k-7'] = 'rolled_back';
    $actual = trace(function () use ($db, $receipts): void {
        run(compile(plugins()), $db, $receipts, new SendInput(null, 'with file', 'k-7'), 'op-8a');
        run(compile(plugins()), $db, $receipts, new SendInput(null, 'with file', 'k-7'), 'op-8b');
    });
    expect($actual)->toBe(expectedSection(8))->and($receipts->receipts['k-7'])->toBe('committed')->and($db->rows)->toHaveCount(3);
});

it('applies channel type and space conditions', function (): void {
    [$db, $receipts] = initialize();
    ScriptedStage::$script[stageClass('forum.content-limits')] = 'throw';
    ScriptedStage::$script[stageClass('app.reject-blank')] = 'throw';
    $actual = trace(function () use ($db, $receipts): void {
        run(compile(plugins()), $db, $receipts, new SendInput(null, 'chat'), 'op-11a', 'messaging');
        run(compile(plugins()), $db, $receipts, new SendInput(null, 'post'), 'op-11b', 'forum_topic');
        run(compile(plugins()), $db, $receipts, new SendInput('site-a', 'comment'), 'op-11c', 'messaging', 'site-a');
    });
    expect($actual)->toBe(expectedSection(11));
});

it('detects late replacement, target changes and leaked transaction levels', function (string $id, string $action, string $reason): void {
    [$db, $receipts] = initialize();
    ScriptedStage::$script[stageClass($id)] = $action;
    $actual = trace(fn () => run(compile(plugins()), $db, $receipts, new SendInput(null, 'value'), 'violation'));
    expect($actual)->toContain('PipelineViolationException', $reason)->and($db->rows)->toBe([])->and($db->level('main'))->toBe(0);
})->with([
    ['attachments.persist', 'replace-late', 'only prepare and validate may'],
    ['voice-message.probe', 'change-space', 'changed the target space'],
    ['core.attach-nodes', 'open-tx', 'left the transaction level at 2, expected 1'],
]);

it('waits for outer commit and discards after-commit work on outer rollback', function (): void {
    [$db, $receipts] = initialize();
    $actual = trace(function () use ($db, $receipts): void {
        $db->transaction('main', function () use ($db, $receipts): void {
            run(compile(plugins()), $db, $receipts, new SendInput(null, 'nested'), 'op-13a');
            echo "  (outer transaction still open)\n";
        });

        try {
            $db->transaction('main', function () use ($db, $receipts): void {
                run(compile(plugins()), $db, $receipts, new SendInput(null, 'doomed'), 'op-13b');

                throw new RuntimeException('outer failure');
            });
        } catch (RuntimeException $exception) {
            echo '  outer threw: '.$exception->getMessage()."\n";
        }
        echo '  rows after outer rollback: '.implode(', ', $db->rows)."\n";
    });
    expect($actual)->toBe(expectedSection(13));
});

function runningContextFixture(): RunningOperation
{
    return new RunningOperation(new OperationStart('message.send', 'facts', SpaceId::from('site-a'), 'main', ActorRef::of('user', 7), ActorKind::Human, new SendInput('site-a', 'body')));
}

it('protects write-once facts', function (): void {
    $context = runningContextFixture();
    $fact = new stdClass;
    $context->put($fact);
    expect($context->has(stdClass::class))->toBeTrue()->and($context->get(stdClass::class))->toBe($fact);
    $context->put(new stdClass);
})->throws(PipelineViolationException::class, 'overwrote the fact');

it('detects identity changes in nested facts with cycles', function (): void {
    $context = runningContextFixture();
    $nested = (object) ['actor' => ActorRef::of('user', 7)];
    $fact = (object) ['nested' => $nested];
    $nested->parent = $fact;
    $context->put($fact);
    $context->assertIdentityIntact();

    $nested->actor = ActorRef::of('user', 8);
    expect(fn () => $context->assertIdentityIntact())
        ->toThrow(PipelineViolationException::class, 'PIPELINE_IDENTITY_CHANGED');
});

it('refuses absent facts', function (): void {
    runningContextFixture()->get(stdClass::class);
})->throws(PipelineViolationException::class, 'read the absent fact');

it('allows unchanged only during persist', function (Phase $phase): void {
    $context = runningContextFixture();
    $context->enter($phase, 'test.stage');
    $context->markUnchanged();
})->with([Phase::Prepare, Phase::Project])->throws(PipelineViolationException::class, 'only persist may');

it('freezes the command after operation completion', function (): void {
    $context = runningContextFixture();
    $context->finish();
    $context->replaceCommand(new SendInput('site-a', 'new'));
})->throws(PipelineViolationException::class);

it('freezes the change flag after completion even when the last phase was persist', function (): void {
    $context = runningContextFixture();
    $context->enter(Phase::Persist, 'core.persist-message');
    $context->finish();
    expect($context->changed())->toBeTrue()
        ->and(fn () => $context->markUnchanged())->toThrow(PipelineViolationException::class, 'completed operation')
        ->and($context->changed())->toBeTrue();
});

it('continues after-commit stages even when reporting and completion telemetry throw', function (): void {
    [$db, $receipts] = initialize();
    ScriptedStage::$script[stageClass('broadcasting.message-created')] = 'fail';
    $observer = new class implements OperationObserver
    {
        public function completed(OperationContext $context): void
        {
            throw new RuntimeException('trace sink down');
        }

        public function afterCommitFailed(OperationContext $context, string $stage, Throwable $exception): void
        {
            throw new RuntimeException('reporter down');
        }
    };
    $runner = new OperationRunner(compile(plugins()), new Resolver, $db, $receipts, $observer, new RejectionReasons([]), static fn (Closure $work): mixed => $work());
    $actual = trace(fn () => $runner->run(new OperationStart('message.send', 'reporting', SpaceId::from('default'), 'main', ActorRef::of('user', 7), ActorKind::Human, new SendInput(null, 'value'), 'messaging', ['attachments'])));
    expect($actual)->toContain('after_commit: core--notify-offline', 'after_commit: core--dispatch-events', 'network: sent')
        ->and($db->rows)->toHaveCount(3)->and($db->level('main'))->toBe(0);
});

it('cleans up a transaction leaked before the operation transaction begins', function (): void {
    [$db, $receipts] = initialize();
    ScriptedStage::$script[stageClass('core.resolve-document')] = 'open-tx';
    $actual = trace(fn () => run(compile(plugins()), $db, $receipts, new SendInput(null, 'value'), 'prepare-leak'));
    expect($actual)->toContain('PipelineViolationException', 'left the transaction level at 1, expected 0')
        ->and($db->rows)->toBe([])->and($db->level('main'))->toBe(0);
});

it('cleans up after-commit transaction leaks and preserves the committed rows', function (): void {
    [$db, $receipts] = initialize();
    ScriptedStage::$script[stageClass('broadcasting.message-created')] = 'open-tx';
    $actual = trace(fn () => run(compile(plugins()), $db, $receipts, new SendInput(null, 'value'), 'after-leak'));
    expect($actual)->toContain('reported after-commit failure: broadcasting.message-created', 'left the transaction level at 1, expected 0', 'network: sent', 'core--dispatch-events')
        ->and($db->rows)->toHaveCount(3)->and($db->level('main'))->toBe(0);
});

it('rechecks the host before deferred effects without undoing committed rows', function (?string $before, ?string $after): void {
    [$db, $receipts] = initialize();
    $tenants = new class implements TenantContext
    {
        public ?string $key = null;

        public function current(): ?TenantKey
        {
            return $this->key === null ? null : TenantKey::from($this->key);
        }
    };
    $tenants->key = $before;
    $observer = new class implements OperationObserver
    {
        public array $failed = [];

        public function completed(OperationContext $context): void {}

        public function afterCommitFailed(OperationContext $context, string $stage, Throwable $exception): void
        {
            $this->failed[$stage] = $exception::class;
        }
    };
    $runner = new OperationRunner(compile(plugins()), new Resolver, $db, $receipts, $observer, new RejectionReasons([]), static fn (Closure $work): mixed => $work(), tenants: $tenants);
    $actual = trace(fn () => $db->transaction('main', function () use ($runner, $tenants, $after): void {
        $runner->run(new OperationStart('message.send', 'deferred', SpaceId::from('default'), 'main', ActorRef::of('user', 7), ActorKind::Human, new SendInput(null, 'value'), 'messaging', ['attachments']));
        $tenants->key = $after;
    }));

    expect($db->rows)->toHaveCount(3)->and($db->level('main'))->toBe(0);
    if ($before === $after) {
        expect($actual)->toContain('network: sent')->and($observer->failed)->toBe([]);
    } else {
        expect($actual)->not->toContain('network: sent')
            ->and(array_values(array_unique($observer->failed)))->toBe([TenantContextMismatchException::class])
            ->and($observer->failed)->toHaveKey('broadcasting.message-created');
    }
})->with([['007', '7'], ['0', null], [null, '0'], ['0', '0'], [null, null]]);

it('blocks subsequent after-commit handlers when the host context shifts mid-commit or disappears', function (bool $unavailable): void {
    [$db, $receipts] = initialize();
    $tenants = new class implements TenantContext
    {
        public ?string $key = '007';

        public bool $unavailable = false;

        public function current(): ?TenantKey
        {
            if ($this->unavailable) {
                throw new ScopeUnavailableException;
            }

            return $this->key === null ? null : TenantKey::from($this->key);
        }
    };
    $observer = new class implements OperationObserver
    {
        public array $failed = [];

        public function completed(OperationContext $context): void {}

        public function afterCommitFailed(OperationContext $context, string $stage, Throwable $exception): void
        {
            $this->failed[$stage] = $exception::class;
        }
    };
    $inner = new Resolver;
    $firstAfterCommit = stageClass('broadcasting.message-created');
    $resolver = new class($inner, $tenants, $firstAfterCommit, $unavailable) implements StageResolver
    {
        public function __construct(
            private readonly Resolver $inner,
            private readonly object $tenants,
            private readonly string $flipOn,
            private readonly bool $unavailable,
        ) {}

        public function make(string $class): object
        {
            $stage = $this->inner->make($class);
            if ($class !== $this->flipOn || ! $stage instanceof Stage) {
                return $stage;
            }

            return new class($stage, $this->tenants, $this->unavailable) implements Stage
            {
                public function __construct(
                    private readonly Stage $stage,
                    private readonly object $tenants,
                    private readonly bool $unavailable,
                ) {}

                public function handle(OperationContext $context): void
                {
                    $this->stage->handle($context);
                    if ($this->unavailable) {
                        $this->tenants->unavailable = true;
                    } else {
                        $this->tenants->key = 'other';
                    }
                }
            };
        }
    };
    $runner = new OperationRunner(compile(plugins()), $resolver, $db, $receipts, $observer, new RejectionReasons([]), static fn (Closure $work): mixed => $work(), tenants: $tenants);
    $actual = trace(fn () => $runner->run(new OperationStart('message.send', 'mid-commit-shift', SpaceId::from('default'), 'main', ActorRef::of('user', 7), ActorKind::Human, new SendInput(null, 'value'), 'messaging', ['attachments'])));

    expect($db->rows)->toHaveCount(3)
        ->and($actual)->toContain('network: sent')
        ->and($observer->failed)->not->toHaveKey('broadcasting.message-created')
        ->and($observer->failed)->toHaveKey('core.dispatch-events')
        ->and($observer->failed['core.dispatch-events'])->toBe($unavailable ? ScopeUnavailableException::class : TenantContextMismatchException::class);
})->with([false, true]);
