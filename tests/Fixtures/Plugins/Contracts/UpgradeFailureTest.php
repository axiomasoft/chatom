<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Contracts;

use Chatom\Documents\NodeDefinition;
use Chatom\Tests\Fixtures\Plugins\BrokenUpgrade;

require_once __DIR__.'/ValidNodeContract.php';

final class UpgradeFailureTest extends ValidNodeContract
{
    protected function definition(): NodeDefinition
    {
        return parent::definition()->version(2)->upgraders(BrokenUpgrade::class);
    }

    public static function upgradeCases(): iterable
    {
        return ['v1' => [1, ['label' => 'old'], ['label' => 'upgraded']]];
    }
}
