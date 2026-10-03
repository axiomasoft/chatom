<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Contracts;

use Chatom\Documents\NodeDefinition;
use Chatom\Tests\Fixtures\Plugins\BrokenCodecNode;

require_once __DIR__.'/ValidNodeContract.php';

final class RoundTripFailureTest extends ValidNodeContract
{
    protected function definition(): NodeDefinition
    {
        return NodeDefinition::make('tests.node')->codec(BrokenCodecNode::class);
    }
}
