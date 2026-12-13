<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Exceptions\MessageRejectedException;

/**
 * Unit-level proof of the canonical message document VO.
 * MessageDocument is the lossless wrapper over the already-decoded node tree:
 *   - fromArray round-trips a doc and PRESERVES unknown node types verbatim
 *     (the TipTap/Slack anti-pattern of silently dropping is rejected);
 *   - fromPlainText wraps a string into a single-paragraph doc (back-compat);
 *   - mentions() types every mention node as an ActorRef, in order, deduped;
 *   - isEmpty reports a content-less document.
 * Pure logic, no DB — a Unit test, matching DataTest's style.
 */

// ---------------------------------------------------------------------------
// fromArray — envelope + lossless round-trip
// ---------------------------------------------------------------------------

it('hydrates a doc envelope and defaults the schema version', function (): void {
    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'hi']]],
        ],
    ]);

    expect($document->schemaVersion)->toBe(MessageDocument::SCHEMA_VERSION)
        ->and($document->content)->toHaveCount(1)
        ->and($document->content[0]['type'])->toBe('paragraph');
});

it('keeps an explicit schemaVersion from the envelope', function (): void {
    $document = MessageDocument::fromArray([
        'schemaVersion' => 1,
        'type' => 'doc',
        'content' => [],
    ]);

    expect($document->schemaVersion)->toBe(1);
});

it('round-trips a document through toArray losslessly', function (): void {
    $tree = [
        'type' => 'doc',
        'content' => [
            [
                'type' => 'paragraph',
                'content' => [
                    ['type' => 'text', 'text' => 'bold ', 'marks' => [['type' => 'bold']]],
                    ['type' => 'mention', 'attrs' => ['actorType' => 'user', 'actorId' => '6384e2b2-184b-cbf5-8ecc-f10ca7a6563c', 'label' => '@Alice']],
                ],
            ],
        ],
    ];

    $document = MessageDocument::fromArray($tree);

    expect($document->toArray())->toBe([
        'schemaVersion' => MessageDocument::SCHEMA_VERSION,
        'type' => 'doc',
        'content' => $tree['content'],
    ]);
});

it('PRESERVES unknown node types losslessly (never drops them)', function (): void {
    $tree = [
        'type' => 'doc',
        'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'before']]],
            // A node type the schema does not know — kept verbatim by the VO.
            ['type' => 'mysteryWidget', 'attrs' => ['x' => 1], 'content' => [['type' => 'text', 'text' => 'inner']]],
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'after']]],
        ],
    ];

    $document = MessageDocument::fromArray($tree);

    expect($document->content)->toBe($tree['content'])
        ->and($document->content[1]['type'])->toBe('mysteryWidget')
        ->and($document->content[1]['attrs'])->toBe(['x' => 1])
        // the unknown node survives a full round-trip
        ->and($document->toArray()['content'][1])->toBe($tree['content'][1]);
});

it('re-indexes the content list with array_values (string keys dropped to ints)', function (): void {
    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            'a' => ['type' => 'paragraph', 'content' => []],
            'b' => ['type' => 'paragraph', 'content' => []],
        ],
    ]);

    expect(array_keys($document->content))->toBe([0, 1]);
});

it('treats a missing or non-list content as an empty doc', function (): void {
    expect(MessageDocument::fromArray(['type' => 'doc'])->content)->toBe([])
        ->and(MessageDocument::fromArray(['type' => 'doc', 'content' => 'nope'])->content)->toBe([]);
});

it('rejects an envelope whose top-level type is not "doc"', function (): void {
    expect(fn (): MessageDocument => MessageDocument::fromArray(['type' => 'paragraph', 'content' => []]))
        ->toThrow(MessageRejectedException::class);
});

it('rejects non-object blocks with the same reason as an invalid envelope', function (mixed $block): void {
    try {
        MessageDocument::fromArray(['type' => 'doc', 'content' => [['type' => 'paragraph'], $block]]);

        throw new RuntimeException('Expected fromArray to reject a non-object block.');
    } catch (MessageRejectedException $e) {
        expect($e->reason()->code())->toBe('content_invalid');
    }
})->with([[null], [false], ['text'], [42], [['list']]]);

it('rejects a missing top-level type with a content_invalid reason', function (): void {
    try {
        MessageDocument::fromArray(['content' => []]);

        throw new RuntimeException('Expected fromArray to reject a typeless envelope.');
    } catch (MessageRejectedException $e) {
        expect($e->reason()->code())->toBe('content_invalid');
    }
});

// ---------------------------------------------------------------------------
// fromPlainText — single-paragraph wrap (back-compat)
// ---------------------------------------------------------------------------

it('wraps a plain string into a single-paragraph document', function (): void {
    $document = MessageDocument::fromPlainText('hello world');

    expect($document->schemaVersion)->toBe(MessageDocument::SCHEMA_VERSION)
        ->and($document->content)->toBe([
            [
                'type' => 'paragraph',
                'content' => [
                    ['type' => 'text', 'text' => 'hello world'],
                ],
            ],
        ]);
});

it('trims the wrapped text but does not collapse inner whitespace', function (): void {
    $document = MessageDocument::fromPlainText('   hello   world   ');

    expect($document->content[0]['content'][0]['text'])->toBe('hello   world');
});

it('wraps an empty/blank string into an empty doc', function (): void {
    expect(MessageDocument::fromPlainText('')->content)->toBe([])
        ->and(MessageDocument::fromPlainText('   ')->content)->toBe([]);
});

// ---------------------------------------------------------------------------
// isEmpty
// ---------------------------------------------------------------------------

it('reports an empty document as empty and a content-bearing one as non-empty', function (): void {
    expect(MessageDocument::fromArray(['type' => 'doc', 'content' => []])->isEmpty())->toBeTrue()
        ->and(MessageDocument::fromPlainText('')->isEmpty())->toBeTrue()
        ->and(MessageDocument::fromPlainText('hi')->isEmpty())->toBeFalse();
});

// ---------------------------------------------------------------------------
// mentions() — typed actor references from mention nodes, in order, deduped
// ---------------------------------------------------------------------------

it('extracts the actor of every mention node in document order, deduped', function (): void {
    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            [
                'type' => 'paragraph',
                'content' => [
                    ['type' => 'text', 'text' => 'hey '],
                    ['type' => 'mention', 'attrs' => ['actorType' => 'user', 'actorId' => '6384e2b2-184b-cbf5-8ecc-f10ca7a6563c']],
                    ['type' => 'text', 'text' => ' and '],
                    ['type' => 'mention', 'attrs' => ['actorType' => 'user', 'actorId' => '9f9d51bc-70ef-21ca-5c14-f307980a29d8']],
                ],
            ],
            [
                'type' => 'paragraph',
                'content' => [
                    // duplicate alice — deduped, original order kept
                    ['type' => 'mention', 'attrs' => ['actorType' => 'user', 'actorId' => '6384e2b2-184b-cbf5-8ecc-f10ca7a6563c']],
                ],
            ],
        ],
    ]);

    expect($document->mentions())->toEqual([ActorRef::of('user', '6384e2b2-184b-cbf5-8ecc-f10ca7a6563c'), ActorRef::of('user', '9f9d51bc-70ef-21ca-5c14-f307980a29d8')]);
});

it('coerces an integer mention actorId to a string', function (): void {
    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'paragraph', 'content' => [
                ['type' => 'mention', 'attrs' => ['actorType' => 'user', 'actorId' => 42]],
            ]],
        ],
    ]);

    expect($document->mentions())->toEqual([ActorRef::of('user', '42')]);
});

it('returns no mention ids for a document with no mention nodes', function (): void {
    expect(MessageDocument::fromPlainText('just text @notamention @user:42')->mentions())->toBe([]);
});

it('types a mention node by attrs.actorType and keeps the same id under two types apart', function (): void {
    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'paragraph', 'content' => [
                ['type' => 'mention', 'attrs' => ['actorId' => '7', 'actorType' => 'bot']],
                ['type' => 'mention', 'attrs' => ['actorType' => 'user', 'actorId' => '7']],
                ['type' => 'mention', 'attrs' => ['actorId' => '7', 'actorType' => 'bot']],
            ]],
        ],
    ]);

    expect($document->mentions())->toEqual([ActorRef::of('bot', '7'), ActorRef::of('user', '7')]);
});

it('ignores a mention node missing a usable actorId', function (): void {
    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'paragraph', 'content' => [
                ['type' => 'mention', 'attrs' => []],
                ['type' => 'mention', 'attrs' => ['actorType' => 'user', 'actorId' => 'a9a01980-10a6-073d-b964-34f6cc5f22a8']],
            ]],
        ],
    ]);

    expect($document->mentions())->toEqual([ActorRef::of('user', 'a9a01980-10a6-073d-b964-34f6cc5f22a8')]);
});
