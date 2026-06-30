<?php

declare(strict_types=1);

use Chatom\Content\ChatomDocument;
use Chatom\Content\DocumentValidator;
use Chatom\Exceptions\Messages\MessageRejectedException;

/**
 * Unit-level proof of the write-boundary node-schema gate (slice 1, Q6a +
 * security canon). DocumentValidator ACCEPTS only the v1 allowlist
 * (doc/paragraph + text with bold|italic|code marks + mention/link/emoji +
 * extension-by-shape) and REJECTS anything else with a precise
 * `content_invalid:<detail>` reason via MessageRejectedException — never
 * weakened, since the same exception rolls back the whole send.
 *
 * Stateless, dependency-free — constructed directly, no DB. A Unit test.
 */
function documentValidator(): DocumentValidator
{
    return new DocumentValidator;
}

/**
 * @param  array<int, array<string, mixed>>  $content
 */
function validatorDocOf(array $content, ?int $schemaVersion = null): ChatomDocument
{
    return ChatomDocument::fromArray([
        'schemaVersion' => $schemaVersion ?? ChatomDocument::SCHEMA_VERSION,
        'type' => 'doc',
        'content' => $content,
    ]);
}

// ===========================================================================
// ACCEPTS — the full v1 node set passes silently
// ===========================================================================

it('accepts an empty document', function (): void {
    documentValidator()->validate(validatorDocOf([]));
})->throwsNoExceptions();

it('accepts a paragraph of text with the allowed marks', function (): void {
    documentValidator()->validate(validatorDocOf([
        [
            'type' => 'paragraph',
            'content' => [
                ['type' => 'text', 'text' => 'plain'],
                ['type' => 'text', 'text' => 'bold', 'marks' => [['type' => 'bold']]],
                ['type' => 'text', 'text' => 'italic', 'marks' => [['type' => 'italic']]],
                ['type' => 'text', 'text' => 'code', 'marks' => [['type' => 'code']]],
                ['type' => 'text', 'text' => 'both', 'marks' => [['type' => 'bold'], ['type' => 'italic']]],
            ],
        ],
    ]));
})->throwsNoExceptions();

it('accepts mention, link and emoji inline nodes', function (): void {
    documentValidator()->validate(validatorDocOf([
        [
            'type' => 'paragraph',
            'content' => [
                ['type' => 'mention', 'attrs' => ['userId' => 'alice']],
                ['type' => 'mention', 'attrs' => ['userId' => 7]],
                ['type' => 'link', 'attrs' => ['href' => 'https://example.test'], 'content' => [['type' => 'text', 'text' => 'site']]],
                ['type' => 'link', 'attrs' => ['href' => 'http://example.test']],
                ['type' => 'link', 'attrs' => ['href' => 'mailto:a@example.test']],
                ['type' => 'emoji', 'attrs' => ['emoji' => '😀']],
                ['type' => 'emoji', 'attrs' => ['shortcode' => 'smile']],
            ],
        ],
    ]));
})->throwsNoExceptions();

it('accepts an emoji node carrying a unicode value OR a shortcode', function (): void {
    // Pins the builder's intended contract: attrs.emoji (unicode) OR attrs.shortcode.
    documentValidator()->validate(validatorDocOf([
        ['type' => 'paragraph', 'content' => [['type' => 'emoji', 'attrs' => ['emoji' => '🎉']]]],
    ]));
    documentValidator()->validate(validatorDocOf([
        ['type' => 'paragraph', 'content' => [['type' => 'emoji', 'attrs' => ['shortcode' => 'tada']]]],
    ]));
})->throwsNoExceptions();

it('accepts a well-shaped block extension node', function (): void {
    documentValidator()->validate(validatorDocOf([
        [
            'type' => 'extension',
            'attrs' => [
                'ext' => 'chatom.image',
                'instanceId' => 'inst-1',
                'version' => 1,
                'data' => ['url' => 'https://example.test/a.png'],
                'fallbackText' => '[image]',
            ],
        ],
    ]));
})->throwsNoExceptions();

it('accepts an extension node with an optional source object', function (): void {
    documentValidator()->validate(validatorDocOf([
        [
            'type' => 'extension',
            'attrs' => [
                'ext' => 'chatom.image',
                'instanceId' => 'inst-2',
                'version' => 1,
                'fallbackText' => '[image]',
                'source' => ['type' => 'App\\Models\\Photo', 'id' => '99'],
            ],
        ],
    ]));
})->throwsNoExceptions();

it('accepts an inline extension node inside a paragraph', function (): void {
    documentValidator()->validate(validatorDocOf([
        [
            'type' => 'paragraph',
            'content' => [
                ['type' => 'text', 'text' => 'see '],
                [
                    'type' => 'extension',
                    'attrs' => [
                        'ext' => 'chatom.link-card',
                        'instanceId' => 'lc-1',
                        'version' => 1,
                        'fallbackText' => 'https://example.test',
                    ],
                ],
            ],
        ],
    ]));
})->throwsNoExceptions();

// ===========================================================================
// extension slug — SHAPE-ONLY seam (TODO slice-3): an arbitrary ext PASSES
// ===========================================================================

it('currently accepts an arbitrary extension slug (shape-only; slug allowlist is a slice-3 seam)', function (): void {
    // Pins the deliberate current behavior so slice-3 can tighten it: the slug
    // allowlist is NOT yet wired into the validator, so an unregistered slug is
    // allowed-but-opaque as long as the node SHAPE is valid.
    documentValidator()->validate(validatorDocOf([
        [
            'type' => 'extension',
            'attrs' => [
                'ext' => 'totally.unregistered-slug',
                'instanceId' => 'x-1',
                'version' => 1,
                'fallbackText' => '[unknown]',
            ],
        ],
    ]));
})->throwsNoExceptions();

// ===========================================================================
// REJECTS — each with its content_invalid:<detail> reason
// ===========================================================================

it('rejects an unknown block node type', function (): void {
    try {
        documentValidator()->validate(validatorDocOf([['type' => 'heading', 'content' => []]]));

        throw new RuntimeException('Expected a rejection for an unknown block node.');
    } catch (MessageRejectedException $e) {
        expect($e->reason())->toBe('content_invalid:block_node_not_allowed:heading');
    }
});

it('rejects an unknown inline node type', function (): void {
    try {
        documentValidator()->validate(validatorDocOf([
            ['type' => 'paragraph', 'content' => [['type' => 'image', 'attrs' => []]]],
        ]));

        throw new RuntimeException('Expected a rejection for an unknown inline node.');
    } catch (MessageRejectedException $e) {
        expect($e->reason())->toBe('content_invalid:inline_node_not_allowed:image');
    }
});

it('rejects a link with a disallowed protocol', function (): void {
    try {
        documentValidator()->validate(validatorDocOf([
            ['type' => 'paragraph', 'content' => [
                ['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']],
            ]],
        ]));

        throw new RuntimeException('Expected a rejection for a javascript: link.');
    } catch (MessageRejectedException $e) {
        expect($e->reason())->toBe('content_invalid:link_protocol_not_allowed:javascript');
    }
});

it('rejects a text node mark outside bold|italic|code', function (): void {
    try {
        documentValidator()->validate(validatorDocOf([
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => 'x', 'marks' => [['type' => 'strike']]],
            ]],
        ]));

        throw new RuntimeException('Expected a rejection for a disallowed mark.');
    } catch (MessageRejectedException $e) {
        expect($e->reason())->toBe('content_invalid:text_node_mark_not_allowed');
    }
});

it('rejects a text node missing its text string', function (): void {
    try {
        documentValidator()->validate(validatorDocOf([
            ['type' => 'paragraph', 'content' => [['type' => 'text']]],
        ]));

        throw new RuntimeException('Expected a rejection for a textless text node.');
    } catch (MessageRejectedException $e) {
        expect($e->reason())->toBe('content_invalid:text_node_missing_text');
    }
});

it('rejects a mention node missing its userId', function (): void {
    try {
        documentValidator()->validate(validatorDocOf([
            ['type' => 'paragraph', 'content' => [['type' => 'mention', 'attrs' => []]]],
        ]));

        throw new RuntimeException('Expected a rejection for a userId-less mention.');
    } catch (MessageRejectedException $e) {
        expect($e->reason())->toBe('content_invalid:mention_missing_user_id');
    }
});

it('rejects an emoji node carrying neither emoji nor shortcode', function (): void {
    try {
        documentValidator()->validate(validatorDocOf([
            ['type' => 'paragraph', 'content' => [['type' => 'emoji', 'attrs' => []]]],
        ]));

        throw new RuntimeException('Expected a rejection for a valueless emoji.');
    } catch (MessageRejectedException $e) {
        expect($e->reason())->toBe('content_invalid:emoji_missing_value');
    }
});

it('rejects an extension node missing its ext slug', function (): void {
    try {
        documentValidator()->validate(validatorDocOf([
            ['type' => 'extension', 'attrs' => ['instanceId' => 'i', 'version' => 1, 'fallbackText' => 'x']],
        ]));

        throw new RuntimeException('Expected a rejection for a slug-less extension.');
    } catch (MessageRejectedException $e) {
        expect($e->reason())->toBe('content_invalid:extension_missing_ext');
    }
});

it('rejects an extension node missing its instanceId', function (): void {
    try {
        documentValidator()->validate(validatorDocOf([
            ['type' => 'extension', 'attrs' => ['ext' => 'chatom.image', 'version' => 1, 'fallbackText' => 'x']],
        ]));

        throw new RuntimeException('Expected a rejection for an instanceId-less extension.');
    } catch (MessageRejectedException $e) {
        expect($e->reason())->toBe('content_invalid:extension_missing_instance_id');
    }
});

it('rejects an extension node missing an integer version', function (): void {
    try {
        documentValidator()->validate(validatorDocOf([
            ['type' => 'extension', 'attrs' => ['ext' => 'chatom.image', 'instanceId' => 'i', 'fallbackText' => 'x']],
        ]));

        throw new RuntimeException('Expected a rejection for a versionless extension.');
    } catch (MessageRejectedException $e) {
        expect($e->reason())->toBe('content_invalid:extension_missing_version');
    }
});

it('rejects an extension node missing its fallbackText', function (): void {
    try {
        documentValidator()->validate(validatorDocOf([
            ['type' => 'extension', 'attrs' => ['ext' => 'chatom.image', 'instanceId' => 'i', 'version' => 1]],
        ]));

        throw new RuntimeException('Expected a rejection for a fallbackText-less extension.');
    } catch (MessageRejectedException $e) {
        expect($e->reason())->toBe('content_invalid:extension_missing_fallback_text');
    }
});

it('rejects a malformed extension node whose data is not an object', function (): void {
    try {
        documentValidator()->validate(validatorDocOf([
            [
                'type' => 'extension',
                'attrs' => [
                    'ext' => 'chatom.image',
                    'instanceId' => 'i',
                    'version' => 1,
                    'fallbackText' => 'x',
                    'data' => 'not-an-object',
                ],
            ],
        ]));

        throw new RuntimeException('Expected a rejection for a non-object extension data.');
    } catch (MessageRejectedException $e) {
        expect($e->reason())->toBe('content_invalid:extension_invalid_data');
    }
});

it('rejects a document whose schemaVersion is from the future', function (): void {
    try {
        documentValidator()->validate(validatorDocOf([], schemaVersion: ChatomDocument::SCHEMA_VERSION + 1));

        throw new RuntimeException('Expected a rejection for an unsupported schemaVersion.');
    } catch (MessageRejectedException $e) {
        expect($e->reason())->toBe('content_invalid:unsupported_schema_version');
    }
});

it('rejects a node whose content is not a list', function (): void {
    try {
        documentValidator()->validate(validatorDocOf([['type' => 'paragraph', 'content' => 'oops']]));

        throw new RuntimeException('Expected a rejection for a non-list content.');
    } catch (MessageRejectedException $e) {
        expect($e->reason())->toBe('content_invalid:node_invalid_content');
    }
});
