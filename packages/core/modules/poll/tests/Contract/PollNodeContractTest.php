<?php

declare(strict_types=1);

namespace Chatom\Poll\Tests\Contract;

use Chatom\Documents\NodeDefinition;
use Chatom\Poll\Internal\PollNode;
use Chatom\Testkit\Contracts\NodeContractTestCase;

final class PollNodeContractTest extends NodeContractTestCase
{
    protected function definition(): NodeDefinition
    {
        return PollNode::definition();
    }

    public static function validPayloads(): iterable
    {
        yield 'current' => [['question' => 'Lunch?', 'options' => [['id' => 'a', 'label' => 'A'], ['id' => 'b', 'label' => 'B']], 'allowMultiselect' => false]];
    }

    public static function invalidPayloads(): iterable
    {
        yield 'invalid' => [['question' => '', 'options' => [], 'allowMultiselect' => false], 'content_invalid:extension_payload_invalid:chatom.poll:question'];
    }
}
