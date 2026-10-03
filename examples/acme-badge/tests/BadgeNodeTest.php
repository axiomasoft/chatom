<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Tests;

use Acme\ChatomBadge\BadgePlugin;
use Chatom\Documents\NodeDefinition;
use Chatom\Testkit\Contracts\NodeContractTestCase;

final class BadgeNodeTest extends NodeContractTestCase
{
    protected function definition(): NodeDefinition
    {
        return BadgePlugin::node();
    }

    public static function validPayloads(): iterable
    {
        yield 'gold' => [['title' => 'Gold']];
        yield 'unicode' => [['title' => 'Спасибо']];
    }

    public static function invalidPayloads(): iterable
    {
        $reason = 'content_invalid:extension_payload_invalid:acme.badge:badge_payload_invalid';
        yield 'missing' => [[], $reason];
        yield 'wrong type' => [['title' => 42], $reason];
        yield 'long' => [['title' => str_repeat('a', 81)], $reason];
        yield 'unknown key' => [['title' => 'Gold', 'admin' => true], $reason];
    }

    public static function upgradeCases(): iterable
    {
        yield 'label becomes title' => [1, ['label' => 'Gold'], ['title' => 'Gold']];
    }
}
