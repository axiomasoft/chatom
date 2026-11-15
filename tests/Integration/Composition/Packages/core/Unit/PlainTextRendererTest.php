<?php

declare(strict_types=1);

use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\Services\PlainTextRenderer;

/**
 * Unit-level proof of the plaintext projection (never index or
 * notify on markup — derive plaintext from the doc tree). PlainTextRenderer
 * walks the document and produces the `body` value:
 *   - text nodes contribute their text VERBATIM (whitespace preserved);
 *   - mention nodes render attrs.label, else @userId;
 *   - emoji nodes render the unicode emoji, else :shortcode:;
 *   - link nodes render their inline text content;
 *   - extension nodes render attrs.fallbackText;
 *   - blocks are joined with a blank line ("\n\n").
 * Stateless, dependency-free — a Unit test.
 */
function renderer(): PlainTextRenderer
{
    return new PlainTextRenderer;
}

/**
 * @param  array<int, array<string, mixed>>  $content
 */
function renderDoc(array $content): string
{
    return renderer()->render(MessageDocument::fromArray([
        'type' => 'doc',
        'content' => $content,
    ]));
}

it('concatenates text nodes within a block', function (): void {
    expect(renderDoc([
        ['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'hello '],
            ['type' => 'text', 'text' => 'world'],
        ]],
    ]))->toBe('hello world');
});

it('PRESERVES inner whitespace verbatim (does not collapse runs)', function (): void {
    // Pins the builder's intended contract: text whitespace is preserved.
    expect(renderDoc([
        ['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'hello   world'],
        ]],
    ]))->toBe('hello   world');
});

it('renders a mention as attrs.label when present', function (): void {
    expect(renderDoc([
        ['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'hi '],
            ['type' => 'mention', 'attrs' => ['actorType' => 'user', 'actorId' => '6384e2b2-184b-cbf5-8ecc-f10ca7a6563c', 'label' => '@Alice']],
        ]],
    ]))->toBe('hi @Alice');
});

it('renders a mention as @userId when no label is present', function (): void {
    expect(renderDoc([
        ['type' => 'paragraph', 'content' => [
            ['type' => 'mention', 'attrs' => ['actorType' => 'user', 'actorId' => '9f9d51bc-70ef-21ca-5c14-f307980a29d8']],
        ]],
    ]))->toBe('@9f9d51bc-70ef-21ca-5c14-f307980a29d8');
});

it('renders an emoji as its unicode value', function (): void {
    expect(renderDoc([
        ['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'nice '],
            ['type' => 'emoji', 'attrs' => ['emoji' => '🎉']],
        ]],
    ]))->toBe('nice 🎉');
});

it('renders an emoji as :shortcode: when only a shortcode is present', function (): void {
    expect(renderDoc([
        ['type' => 'paragraph', 'content' => [
            ['type' => 'emoji', 'attrs' => ['shortcode' => 'tada']],
        ]],
    ]))->toBe(':tada:');
});

it('renders a link as its inline text content', function (): void {
    expect(renderDoc([
        ['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'see '],
            ['type' => 'link', 'attrs' => ['href' => 'https://example.test'], 'content' => [
                ['type' => 'text', 'text' => 'the site'],
            ]],
        ]],
    ]))->toBe('see the site');
});

it('renders an extension node as its fallbackText', function (): void {
    expect(renderDoc([
        [
            'type' => 'extension',
            'attrs' => [
                'ext' => 'chatom.poll',
                'instanceId' => 'p-1',
                'version' => 1,
                'fallbackText' => 'Poll: lunch?',
            ],
        ],
    ]))->toBe('Poll: lunch?');
});

it('joins blocks with a blank line', function (): void {
    expect(renderDoc([
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'first']]],
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'second']]],
    ]))->toBe("first\n\nsecond");
});

it('renders a rich multi-block document end-to-end', function (): void {
    expect(renderDoc([
        ['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'hey '],
            ['type' => 'mention', 'attrs' => ['actorType' => 'user', 'actorId' => '6384e2b2-184b-cbf5-8ecc-f10ca7a6563c', 'label' => '@Alice']],
            ['type' => 'text', 'text' => ' '],
            ['type' => 'emoji', 'attrs' => ['emoji' => '👋']],
        ]],
        [
            'type' => 'extension',
            'attrs' => ['ext' => 'chatom.image', 'instanceId' => 'i', 'version' => 1, 'fallbackText' => '[image]'],
        ],
    ]))->toBe("hey @Alice 👋\n\n[image]");
});

it('trims the final projection and drops empty blocks', function (): void {
    expect(renderDoc([
        ['type' => 'paragraph', 'content' => []],
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'only']]],
        ['type' => 'paragraph', 'content' => []],
    ]))->toBe('only');
});

it('renders an empty document as an empty string', function (): void {
    expect(renderDoc([]))->toBe('');
});
