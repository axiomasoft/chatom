<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Contracts;

use Chatom\Documents\NodeDefinition;
use Chatom\Tests\Fixtures\Plugins\PermissiveCodec;

require_once __DIR__.'/ValidNodeContract.php';

final class InvalidFailureTest extends ValidNodeContract
{
    protected function definition(): NodeDefinition
    {
        return NodeDefinition::make('tests.node')->codec(PermissiveCodec::class);
    }
}
