<?php

declare(strict_types=1);

namespace Chatom\Attachments\Tests\Contract;

use Chatom\Attachments\Internal\ImageNode;
use Chatom\Documents\NodeDefinition;
use Chatom\Testkit\Contracts\NodeContractTestCase;

final class ImageNodeContractTest extends NodeContractTestCase
{
    protected function definition(): NodeDefinition
    {
        return ImageNode::definition();
    }

    public static function validPayloads(): iterable
    {
        yield 'current' => [['attachmentIndex' => 0, 'alt' => 'Image']];
    }

    public static function invalidPayloads(): iterable
    {
        yield 'invalid' => [['attachmentIndex' => -1, 'alt' => null], 'content_invalid:extension_payload_invalid:chatom.image:attachmentIndex'];
        yield 'external url' => [['attachmentIndex' => 0, 'url' => 'https://evil.test/tracker.png'], 'content_invalid:extension_payload_invalid:chatom.image:url'];
        yield 'unexpected key' => [['attachmentIndex' => 0, 'src' => 'https://evil.test/tracker.png'], 'content_invalid:extension_payload_invalid:chatom.image:unexpected_key:src'];
    }
}
