<?php

declare(strict_types=1);

namespace Chatom\Testkit\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\ChatomServiceProvider;
use Chatom\Configuration\Internal\Settings\MessageLimits;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Documents\Internal\Services\DocumentValidator;
use Chatom\Documents\Internal\Services\NodeVersioning;
use Chatom\Documents\NodeDefinition;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Testkit\Internal\Support\StoredValue;
use Chatom\Testkit\PackageTestCase;
use Generator;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
abstract class NodeContractTestCase extends PackageTestCase
{
    abstract protected function definition(): NodeDefinition;

    /** @return iterable<string, array{array<string, mixed>}> */
    abstract public static function validPayloads(): iterable;

    /** @return iterable<string, array{array<string, mixed>, string}> */
    abstract public static function invalidPayloads(): iterable;

    /** @return iterable<string, array{int, array<string, mixed>, array<string, mixed>}> */
    public static function upgradeCases(): iterable
    {
        return [];
    }

    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class];
    }

    public function test_round_trip(): void
    {
        $definition = $this->definition();
        self::assertNotNull($definition->codec);
        $codec = new $definition->codec;
        $cases = iterator_to_array((static function (): Generator {
            yield from static::validPayloads();
        })());
        self::assertNotEmpty($cases, 'Supply at least one valid payload.');

        foreach ($cases as [$data]) {
            // Codecs run with new, without Laravel resolution. Compare the full wire data.
            self::assertEquals($data, $codec->encode($codec->decode($data)));
        }
    }

    public function test_invalid_rejected(): void
    {
        $cases = iterator_to_array((static function (): Generator {
            yield from static::invalidPayloads();
        })());
        self::assertNotEmpty($cases, 'Supply at least one invalid payload.');
        $validator = new DocumentValidator($this->application()->make(MessageLimits::class), new NodeRegistry([$this->definition()->slug => $this->definition()]));

        foreach ($cases as [$data, $reason]) {
            try {
                $validator->validate($this->document($data));
                self::fail('Invalid payload was accepted.');
            } catch (MessageRejectedException $exception) {
                self::assertSame($reason, $exception->reason()->code());
            }
        }
    }

    public function test_upgrade_chain(): void
    {
        $definition = $this->definition();
        self::assertCount($definition->version - 1, $definition->upgraders);
        $covered = [];

        foreach (static::upgradeCases() as [$from, $data, $expected]) {
            self::assertGreaterThanOrEqual(1, $from);
            self::assertLessThan($definition->version, $from);
            self::assertEquals($expected, (new NodeRegistry)->upgrade($definition, $from, $data));
            $covered[] = $from;
        }
        $required = $definition->version > 1 ? range(1, $definition->version - 1) : [];
        self::assertEquals($required, array_values(array_unique($covered)), 'Cover every past version.');
    }

    public function test_unknown_safe(): void
    {
        $data = null;
        foreach (static::validPayloads() as [$payload]) {
            $data = $payload;

            break;
        }
        self::assertNotNull($data);
        $document = $this->document($data);
        // A non-empty registry models an installed core with this plugin disabled.
        $registry = new NodeRegistry(['test.other' => NodeDefinition::make('test.other')]);
        $validator = new DocumentValidator($this->application()->make(MessageLimits::class), $registry);
        self::assertEquals($document->toArray(), MessageDocument::fromArray($document->toArray())->toArray());
        $standing = new NodeVersioning($registry)->standing(StoredValue::map($document->content[0]['attrs']));
        self::assertSame('unknown', $standing->status);
        self::assertEquals($data, $standing->data);
        self::assertSame($document, $validator->validateEdit($document, $document));
        $changed = $document->toArray();
        self::assertIsArray($changed['content']);
        self::assertIsArray($changed['content'][0]);
        self::assertIsArray($changed['content'][0]['attrs']);
        $changed['content'][0]['attrs']['fallbackText'] = 'modified';
        $this->expectException(MessageRejectedException::class);
        $validator->validateEdit(MessageDocument::fromArray($changed), $document);
    }

    /** @param array<string, mixed> $data */
    protected function document(array $data): MessageDocument
    {
        $definition = $this->definition();

        return MessageDocument::fromArray(['type' => 'doc', 'content' => [[
            'type' => 'extension', 'attrs' => ['ext' => $definition->slug, 'instanceId' => 'contract-node', 'version' => $definition->version, 'data' => $data, 'fallbackText' => '[contract node]'],
        ]]]);
    }
}
