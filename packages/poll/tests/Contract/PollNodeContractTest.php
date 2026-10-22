<?php

declare(strict_types=1);

namespace Chatom\Poll\Tests\Contract;

use Chatom\Documents\NodeDefinition;
use Chatom\Documents\Testing\DocumentTesting;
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
        yield 'maximum bounds' => [[
            'question' => str_repeat('q', 255),
            'options' => array_map(static fn (int $index): array => [
                'id' => str_pad((string) $index, 64, 'x'), 'label' => str_repeat('l', 255),
            ], range(1, 10)),
            'allowMultiselect' => false,
        ]];
    }

    public function test_valid_payload_bounds_pass_document_validation(): void
    {
        foreach (self::validPayloads() as [$data]) {
            $document = $this->document($data);
            DocumentTesting::validate($document, [$this->definition()->slug => $this->definition()]);
            self::assertSame($document, DocumentTesting::validateEdit($document, $document, [$this->definition()->slug => $this->definition()]));
        }
    }

    public static function invalidPayloads(): iterable
    {
        yield 'invalid' => [['question' => '', 'options' => [], 'allowMultiselect' => false], 'content_invalid:extension_payload_invalid:chatom.poll:question'];

        $valid = ['question' => 'Lunch?', 'options' => [['id' => 'a', 'label' => 'A'], ['id' => 'b', 'label' => 'B']], 'allowMultiselect' => false];
        foreach ([
            'question missing' => ['options' => $valid['options']],
            'question type' => [...$valid, 'question' => 12],
            'question too long' => [...$valid, 'question' => str_repeat('q', 256)],
        ] as $name => $data) {
            yield $name => [$data, 'content_invalid:extension_payload_invalid:chatom.poll:question'];
        }

        foreach ([
            'options missing' => ['question' => 'Lunch?'],
            'options type' => [...$valid, 'options' => 'a,b'],
            'one option' => [...$valid, 'options' => [$valid['options'][0]]],
            'eleven options' => [...$valid, 'options' => array_map(
                static fn (int $index): array => ['id' => (string) $index, 'label' => 'Choice'], range(1, 11),
            )],
        ] as $name => $data) {
            yield $name => [$data, 'content_invalid:extension_payload_invalid:chatom.poll:options'];
        }

        foreach ([
            'id missing' => [['label' => 'A'], 'id'],
            'id blank' => [['id' => '', 'label' => 'A'], 'id'],
            'id type' => [['id' => 12, 'label' => 'A'], 'id'],
            'id too long' => [['id' => str_repeat('i', 65), 'label' => 'A'], 'id'],
            'label missing' => [['id' => 'a'], 'label'],
            'label blank' => [['id' => 'a', 'label' => ''], 'label'],
            'label type' => [['id' => 'a', 'label' => 12], 'label'],
            'label too long' => [['id' => 'a', 'label' => str_repeat('l', 256)], 'label'],
        ] as $name => [$option, $field]) {
            yield $name => [[...$valid, 'options' => [$option, $valid['options'][1]]], 'content_invalid:extension_payload_invalid:chatom.poll:options.0.'.$field];
        }
    }
}
