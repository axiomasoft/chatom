<?php

declare(strict_types=1);

namespace Chatom\Core\Tests\Contract;

use Chatom\Documents\Internal\LinkCardCodec;
use Chatom\Documents\NodeDefinition;
use Chatom\Testkit\Contracts\NodeContractTestCase;

final class LinkCardNodeContractTest extends NodeContractTestCase
{
    protected function definition(): NodeDefinition
    {
        return NodeDefinition::make('chatom.link-card')->codec(LinkCardCodec::class);
    }

    public static function validPayloads(): iterable
    {
        yield 'current' => [['url' => 'https://example.test', 'title' => 'Title', 'description' => null, 'imageUrl' => null]];
    }

    public static function invalidPayloads(): iterable
    {
        yield 'invalid' => [['url' => 'javascript:alert(1)'], 'content_invalid:extension_payload_invalid:chatom.link-card:url'];
    }
}
