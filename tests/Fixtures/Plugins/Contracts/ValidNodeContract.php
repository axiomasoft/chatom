<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Contracts;

use Chatom\ChatomServiceProvider;
use Chatom\Documents\NodeDefinition;
use Chatom\Testkit\Contracts\NodeContractTestCase;
use Chatom\Tests\Fixtures\Plugins\ContractCodec;

require_once __DIR__.'/../BrokenCodecNode.php';

require_once __DIR__.'/Support.php';

abstract class ValidNodeContract extends NodeContractTestCase
{
    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class, FixtureProvider::class];
    }

    protected function definition(): NodeDefinition
    {
        return NodeDefinition::make('tests.node')->codec(ContractCodec::class);
    }

    public static function validPayloads(): iterable
    {
        return ['valid' => [['label' => 'kept']]];
    }

    public static function invalidPayloads(): iterable
    {
        return ['missing' => [[], 'content_invalid:extension_payload_invalid:tests.node:label']];
    }
}
