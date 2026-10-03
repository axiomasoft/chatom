<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Contracts;

use Chatom\Operations\Pipeline\StageDefinition;

require_once __DIR__.'/StageFixtureContract.php';

final class StageFailureTest extends StageFixtureContract
{
    protected function stage(): StageDefinition
    {
        return parent::stage()->handledBy(IncorrectStage::class);
    }
}
