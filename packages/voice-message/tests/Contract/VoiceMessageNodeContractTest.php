<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage\Tests\Contract;

use Chatom\Documents\NodeDefinition;
use Chatom\Testkit\Contracts\NodeContractTestCase;
use Chatom\VoiceMessage\Internal\VoiceMessageNode;

final class VoiceMessageNodeContractTest extends NodeContractTestCase
{
    protected function definition(): NodeDefinition
    {
        return VoiceMessageNode::definition();
    }

    public static function validPayloads(): iterable
    {
        yield 'current' => [['attachmentIndex' => 0]];
    }

    public static function invalidPayloads(): iterable
    {
        yield 'invalid' => [['attachmentIndex' => -1], 'content_invalid:extension_payload_invalid:chatom.voice-message:attachmentIndex'];
    }
}
