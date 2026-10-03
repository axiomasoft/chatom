<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Contracts;

use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\ChatomServiceProvider;
use Chatom\Operations\Internal\Pipeline\OperationStart;
use Chatom\Operations\Internal\Pipeline\RunningOperation;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\Contracts\StageContractTestCase;
use stdClass;

require_once __DIR__.'/Support.php';

abstract class StageFixtureContract extends StageContractTestCase
{
    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class, FixtureProvider::class];
    }

    protected function stage(): StageDefinition
    {
        return StageDefinition::make('tests.stage')->handledBy(CorrectStage::class);
    }

    protected function context(): OperationContext
    {
        return new RunningOperation(new OperationStart(
            'tests.operation', 'contract-run', SpaceId::from('default'), 'testing',
            ActorRef::of('user', 'alice'), ActorKind::Human, new stdClass,
        ));
    }

    protected function expectedFact(): object
    {
        return new StageFact('expected');
    }
}
