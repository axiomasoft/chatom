<?php

declare(strict_types=1);

namespace Chatom\Tests\Feature\Testkit;

use Chatom\Documents\NodeDefinition;
use Chatom\Tests\Fixtures\Plugins\Contracts\ValidNodeContract;
use Chatom\Tests\Fixtures\Plugins\CorrectUpgrade;

require_once __DIR__.'/../../Fixtures/Plugins/Contracts/ValidNodeContract.php';

final class NodeContractSmokeTest extends ValidNodeContract
{
    protected function definition(): NodeDefinition
    {
        return parent::definition()->version(2)->upgraders(CorrectUpgrade::class);
    }

    public static function upgradeCases(): iterable
    {
        return ['v1' => [1, ['oldLabel' => 'old'], ['label' => 'old']]];
    }
}
