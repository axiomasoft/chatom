<?php

declare(strict_types=1);

use Chatom\Configuration\Internal\Settings\MessageLimits;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Documents\Internal\Services\DocumentValidator;
use Chatom\Documents\Internal\Services\PlainTextRenderer;
use Chatom\Documents\NodeDefinition;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Tests\Support\Fuzz\Gen;
use Chatom\Tests\Support\Fuzz\Seed;

pest()->group('database-free');

/**
 * Boundaries of the document write limits. Depth, node count and serialized bytes
 * are DocumentValidator ceilings. Plain-text length is the ValidateLength ceiling
 * (`message_too_long`) measured on the same derived body; the validator must not
 * replace that code with another exception.
 */
it('DocumentLimitsFuzz accepts the limit and rejects one past it with a stable code', function (array $example): void {
    $limits = new MessageLimits(
        maxLength: $example['maxLength'],
        maxNodes: $example['maxNodes'],
        maxContentBytes: $example['maxContentBytes'],
        maxDepth: $example['maxDepth'],
    );
    $registry = new NodeRegistry([
        'acme.badge' => NodeDefinition::make('acme.badge')->version(2),
    ]);
    $validator = new DocumentValidator(limits: $limits, nodes: $registry);

    try {
        $document = MessageDocument::fromArray($example['payload']);
        $validator->validate($document);
        $reason = null;
    } catch (MessageRejectedException $exception) {
        $document = null;
        $reason = $exception->reason()->code();
    } catch (Throwable $exception) {
        documentFuzzReport($example);

        throw $exception;
    }

    $expected = $example['expected'];

    if ($expected === 'message_too_long') {
        if ($reason !== null || ! $document instanceof MessageDocument) {
            documentFuzzReport($example);
            expect($reason)->toBeNull();
        }

        $plain = (new PlainTextRenderer)->render($document);
        $tooLong = $limits->exceedsLength(mb_strlen($plain));

        if (! $tooLong) {
            documentFuzzReport($example);
        }

        expect($tooLong)->toBeTrue();

        return;
    }

    if ($reason !== $expected) {
        documentFuzzReport($example);
    }

    expect($reason)->toBe($expected);
})->with(fn (): array => Gen::cases(Seed::value(), Seed::cases(), static function (Gen $gen): array {
    $axis = $gen->oneOf(['depth', 'nodes', 'bytes', 'text', 'unknown', 'version']);
    $offset = $gen->oneOf([-1, 0, 1]);
    $loose = ['maxLength' => 100_000, 'maxNodes' => 10_000, 'maxContentBytes' => 1_000_000, 'maxDepth' => 64];

    if ($axis === 'unknown') {
        return $loose + [
            'seed' => Seed::value(),
            'expected' => 'content_invalid:extension_not_registered:no.such',
            'payload' => extensionDocument('no.such', 1),
        ];
    }

    if ($axis === 'version') {
        $version = $gen->oneOf([1, 2, 3]);
        $expected = match ($version) {
            1 => 'content_invalid:extension_version_outdated:acme.badge:1',
            3 => 'content_invalid:extension_version_unsupported:acme.badge:3',
            default => null,
        };

        return $loose + [
            'seed' => Seed::value(),
            'expected' => $expected,
            'payload' => extensionDocument('acme.badge', $version),
        ];
    }

    if ($axis === 'depth') {
        $limit = $gen->int(2, 6);
        $target = $limit + $offset;

        return [
            'seed' => Seed::value(),
            'maxLength' => 100_000,
            'maxNodes' => 10_000,
            'maxContentBytes' => 1_000_000,
            'maxDepth' => $limit,
            'expected' => $offset > 0 ? 'content_invalid:max_depth_exceeded' : null,
            'payload' => depthDocument($target),
        ];
    }

    if ($axis === 'nodes') {
        $limit = $gen->int(2, 12);
        $target = $limit + $offset;

        return [
            'seed' => Seed::value(),
            'maxLength' => 100_000,
            'maxNodes' => $limit,
            'maxContentBytes' => 1_000_000,
            'maxDepth' => 64,
            'expected' => $offset > 0 ? 'content_invalid:too_many_nodes' : null,
            'payload' => nodeDocument($target),
        ];
    }

    if ($axis === 'text') {
        $limit = $gen->int(1, 24);
        $length = max(0, $limit + $offset);

        return [
            'seed' => Seed::value(),
            'maxLength' => $limit,
            'maxNodes' => 10_000,
            'maxContentBytes' => 1_000_000,
            'maxDepth' => 64,
            'expected' => $offset > 0 ? 'message_too_long' : null,
            'payload' => textDocument(str_repeat('a', $length)),
        ];
    }

    $overhead = strlen((string) json_encode(textDocument('')));
    $limit = $overhead + $gen->int(1, 24);
    $length = max(0, ($limit + $offset) - $overhead);

    return [
        'seed' => Seed::value(),
        'maxLength' => 100_000,
        'maxNodes' => 10_000,
        'maxContentBytes' => $limit,
        'maxDepth' => 64,
        'expected' => $offset > 0 ? 'content_invalid:content_too_large' : null,
        'payload' => textDocument(str_repeat('a', $length)),
    ];
}));

it('rejects non-positive schemaVersion and malformed link hrefs consistently', function (array $payload, string $expectedCode): void {
    $validator = new DocumentValidator(limits: new MessageLimits(
        maxLength: 100_000,
        maxNodes: 10_000,
        maxContentBytes: 1_000_000,
        maxDepth: 64,
    ));

    expect(fn () => $validator->validate(MessageDocument::fromArray($payload)))
        ->toThrow(MessageRejectedException::class);

    try {
        $validator->validate(MessageDocument::fromArray($payload));
    } catch (MessageRejectedException $exception) {
        expect($exception->reason()->code())->toBe($expectedCode);
    }
})->with([
    'schemaVersion 0' => [['schemaVersion' => 0, 'type' => 'doc', 'content' => []], 'content_invalid:unsupported_schema_version'],
    'schemaVersion -1' => [['schemaVersion' => -1, 'type' => 'doc', 'content' => []], 'content_invalid:unsupported_schema_version'],
    'relative http scheme' => [['schemaVersion' => 1, 'type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'link', 'attrs' => ['href' => 'http:foo']]]]]], 'content_invalid:link_invalid_href'],
    'authority backslash' => [['schemaVersion' => 1, 'type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'link', 'attrs' => ['href' => 'https://good.test\\@evil.test']]]]]], 'content_invalid:link_invalid_href'],
    'empty mailto' => [['schemaVersion' => 1, 'type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'link', 'attrs' => ['href' => 'mailto:']]]]]], 'content_invalid:link_invalid_href'],
]);

/**
 * @return array<string, mixed>
 */
function textDocument(string $text): array
{
    return [
        'schemaVersion' => 1,
        'type' => 'doc',
        'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]],
        ],
    ];
}

/**
 * @return array<string, mixed>
 */
function depthDocument(int $depth): array
{
    if ($depth <= 1) {
        return [
            'schemaVersion' => 1,
            'type' => 'doc',
            'content' => [['type' => 'paragraph']],
        ];
    }

    $node = ['type' => 'text', 'text' => 'a'];

    for ($i = 0; $i < $depth - 2; $i++) {
        $node = ['type' => 'link', 'attrs' => ['href' => 'https://example.com/a'], 'content' => [$node]];
    }

    return [
        'schemaVersion' => 1,
        'type' => 'doc',
        'content' => [['type' => 'paragraph', 'content' => [$node]]],
    ];
}

/**
 * @return array<string, mixed>
 */
function nodeDocument(int $count): array
{
    $children = [];

    for ($i = 1; $i < $count; $i++) {
        $children[] = ['type' => 'text', 'text' => 'a'];
    }

    $paragraph = ['type' => 'paragraph'];

    if ($children !== []) {
        $paragraph['content'] = $children;
    }

    return [
        'schemaVersion' => 1,
        'type' => 'doc',
        'content' => [$paragraph],
    ];
}

/**
 * @return array<string, mixed>
 */
function extensionDocument(string $slug, int $version): array
{
    return [
        'schemaVersion' => 1,
        'type' => 'doc',
        'content' => [[
            'type' => 'extension',
            'attrs' => [
                'ext' => $slug,
                'instanceId' => 'id1',
                'version' => $version,
                'fallbackText' => 'badge',
            ],
        ]],
    ];
}

/**
 * @param  array<string, mixed>  $example
 */
function documentFuzzReport(array $example): void
{
    $copy = $example;
    unset($copy['payload']);
    fwrite(STDERR, 'FUZZ seed='.$example['seed'].' example='.json_encode($copy, JSON_UNESCAPED_SLASHES)."\n");
}
