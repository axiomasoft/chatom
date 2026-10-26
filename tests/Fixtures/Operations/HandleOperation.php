<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Operations;

use Chatom\Actors\Enums\ActorKind;
use Chatom\Authorization\Internal\SenderAuthorization;
use Chatom\Messages\Internal\Services\RejectionReasons;
use Chatom\Operations\Internal\Contracts\OperationTransactions;
use Chatom\Operations\Internal\OperationHandles;
use Chatom\Operations\Internal\Pipeline\Contracts\ReceiptGate;
use Chatom\Operations\Internal\Pipeline\Contracts\StageResolver;
use Chatom\Operations\Internal\Pipeline\OperationChain;
use Chatom\Operations\Internal\Pipeline\OperationRunner;
use Chatom\Operations\Internal\Pipeline\OperationStart;
use Chatom\Operations\Internal\Pipeline\PipelineCompiler;
use Chatom\Operations\Internal\Pipeline\RunningOperation;
use Chatom\Operations\Internal\Pipeline\SignalsOperationObserver;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Tests\Fixtures\Composition\PortRows;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

final readonly class HandleOperation implements Stage, StageResolver
{
    /** @param array<string, Closure> $phases */
    public function __construct(private array $phases) {}

    public function handle(OperationContext $context): void
    {
        ($this->phases[$context->phase()->value] ?? static fn () => null)($context);
    }

    public function make(string $class): object
    {
        return $class === self::class ? $this : app($class);
    }

    public static function run(array $phases, ?object $command = null, ?string $receipts = null, string $operation = 'probe.write'): RunningOperation
    {
        $stages = [];
        foreach ([Phase::Authorize, Phase::Validate, Phase::Lock, Phase::Reauthorize, Phase::Persist, Phase::Project, Phase::Record] as $phase) {
            $stages[] = StageDefinition::make('core.probe-'.$phase->value)->in($phase)
                ->effects(in_array($phase, [Phase::Lock, Phase::Persist, Phase::Project, Phase::Record], true) ? Effects::Db : Effects::None)
                ->handledBy(self::class);
        }
        $pipelines = (new PipelineCompiler)->compile([new OperationChain($operation, $stages, $receipts)], [], []);
        $runner = new OperationRunner($pipelines, new self($phases), app(OperationTransactions::class), app(ReceiptGate::class), app(SignalsOperationObserver::class), new RejectionReasons([]),
            fn (Closure $work) => app(SenderAuthorization::class)->deciding($work), app(OperationHandles::class));

        return $runner->run(new OperationStart($operation, (string) Str::uuid(), SpaceId::from('default'), DB::getDefaultConnection(), PortRows::viewer(), ActorKind::Human, $command ?? new stdClass));
    }
}
