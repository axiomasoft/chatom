<?php

declare(strict_types=1);

use Chatom\Configuration\Internal\Settings\MessageLimits;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\Services\DocumentValidator;
use Chatom\Messages\Exceptions\MessageRejectedException;

/**
 * Unit-level proof of the write-boundary node-schema gate. DocumentValidator ACCEPTS only the v1 allowlist
 * (doc/paragraph + text with bold|italic|code marks + mention/link/emoji +
 * extension-by-shape) and REJECTS anything else with a precise
 * `content_invalid:<detail>` reason via MessageRejectedException — never
 * weakened, since the same exception rolls back the whole send.
 *
 * Stateless, dependency-free — constructed directly, no DB. A Unit test.
 */
function documentValidator(): DocumentValidator
{
    return new DocumentValidator(limits: app(MessageLimits::class));
}

/**
 * @param  array<int, array<string, mixed>>  $content
 */
function validatorDocOf(array $content, ?int $schemaVersion = null): MessageDocument
{
    return MessageDocument::fromArray([
        'schemaVersion' => $schemaVersion ?? MessageDocument::SCHEMA_VERSION,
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
                ['type' => 'mention', 'attrs' => ['actorType' => 'user', 'actorId' => '6384e2b2-184b-cbf5-8ecc-f10ca7a6563c']],
                ['type' => 'mention', 'attrs' => ['actorType' => 'user', 'actorId' => 7]],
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
        expect($e->reason()->code())->toBe('content_invalid:block_node_not_allowed:heading');
    }
});

it('rejects an unknown inline node type', function (): void {
    try {
        documentValidator()->validate(validatorDocOf([
            ['type' => 'paragraph', 'content' => [['type' => 'image', 'attrs' => []]]],
        ]));

        throw new RuntimeException('Expected a rejection for an unknown inline node.');
    } catch (MessageRejectedException $e) {
        expect($e->reason()->code())->toBe('content_invalid:inline_node_not_allowed:image');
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
        expect($e->reason()->code())->toBe('content_invalid:link_protocol_not_allowed:javascript');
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
        expect($e->reason()->code())->toBe('content_invalid:text_node_mark_not_allowed');
    }
});

it('rejects a text node missing its text string', function (): void {
    try {
        documentValidator()->validate(validatorDocOf([
            ['type' => 'paragraph', 'content' => [['type' => 'text']]],
        ]));

        throw new RuntimeException('Expected a rejection for a textless text node.');
    } catch (MessageRejectedException $e) {
        expect($e->reason()->code())->toBe('content_invalid:text_node_missing_text');
    }
});

it('rejects a mention node missing its actorId', function (): void {
    try {
        documentValidator()->validate(validatorDocOf([
            ['type' => 'paragraph', 'content' => [['type' => 'mention', 'attrs' => []]]],
        ]));

        throw new RuntimeException('Expected a rejection for an actorId-less mention.');
    } catch (MessageRejectedException $e) {
        expect($e->reason()->code())->toBe('content_invalid:mention_missing_actor_id');
    }
});

it('rejects an emoji node carrying neither emoji nor shortcode', function (): void {
    try {
        documentValidator()->validate(validatorDocOf([
            ['type' => 'paragraph', 'content' => [['type' => 'emoji', 'attrs' => []]]],
        ]));

        throw new RuntimeException('Expected a rejection for a valueless emoji.');
    } catch (MessageRejectedException $e) {
        expect($e->reason()->code())->toBe('content_invalid:emoji_missing_value');
    }
});

it('rejects an extension node missing its ext slug', function (): void {
    try {
        documentValidator()->validate(validatorDocOf([
            ['type' => 'extension', 'attrs' => ['instanceId' => 'i', 'version' => 1, 'fallbackText' => 'x']],
        ]));

        throw new RuntimeException('Expected a rejection for a slug-less extension.');
    } catch (MessageRejectedException $e) {
        expect($e->reason()->code())->toBe('content_invalid:extension_missing_ext');
    }
});

it('rejects an extension node missing its instanceId', function (): void {
    try {
        documentValidator()->validate(validatorDocOf([
            ['type' => 'extension', 'attrs' => ['ext' => 'chatom.image', 'version' => 1, 'fallbackText' => 'x']],
        ]));

        throw new RuntimeException('Expected a rejection for an instanceId-less extension.');
    } catch (MessageRejectedException $e) {
        expect($e->reason()->code())->toBe('content_invalid:extension_missing_instance_id');
    }
});

it('rejects an extension node missing an integer version', function (): void {
    try {
        documentValidator()->validate(validatorDocOf([
            ['type' => 'extension', 'attrs' => ['ext' => 'chatom.image', 'instanceId' => 'i', 'fallbackText' => 'x']],
        ]));

        throw new RuntimeException('Expected a rejection for a versionless extension.');
    } catch (MessageRejectedException $e) {
        expect($e->reason()->code())->toBe('content_invalid:extension_missing_version');
    }
});

it('rejects an extension node missing its fallbackText', function (): void {
    try {
        documentValidator()->validate(validatorDocOf([
            ['type' => 'extension', 'attrs' => ['ext' => 'chatom.image', 'instanceId' => 'i', 'version' => 1]],
        ]));

        throw new RuntimeException('Expected a rejection for a fallbackText-less extension.');
    } catch (MessageRejectedException $e) {
        expect($e->reason()->code())->toBe('content_invalid:extension_missing_fallback_text');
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
        expect($e->reason()->code())->toBe('content_invalid:extension_invalid_data');
    }
});

it('rejects a document whose schemaVersion is from the future', function (): void {
    try {
        documentValidator()->validate(validatorDocOf([], schemaVersion: MessageDocument::SCHEMA_VERSION + 1));

        throw new RuntimeException('Expected a rejection for an unsupported schemaVersion.');
    } catch (MessageRejectedException $e) {
        expect($e->reason()->code())->toBe('content_invalid:unsupported_schema_version');
    }
});

it('rejects a document whose schemaVersion is below 1', function (int $version): void {
    try {
        documentValidator()->validate(validatorDocOf([], schemaVersion: $version));

        throw new RuntimeException("Expected a rejection for schemaVersion [{$version}].");
    } catch (MessageRejectedException $e) {
        expect($e->reason()->code())->toBe('content_invalid:unsupported_schema_version');
    }
})->with([
    'zero' => [0],
    'negative' => [-1],
]);

it('rejects malformed, control-char, authority-backslash, and invalid mailto link hrefs', function (string $href, string $expectedCode): void {
    try {
        documentValidator()->validate(validatorDocOf([
            ['type' => 'paragraph', 'content' => [
                ['type' => 'link', 'attrs' => ['href' => $href]],
            ]],
        ]));

        throw new RuntimeException("Expected a rejection for link href [{$href}].");
    } catch (MessageRejectedException $e) {
        expect($e->reason()->code())->toBe($expectedCode);
    }
})->with([
    'relative http scheme' => ['http:foo', 'content_invalid:link_invalid_href'],
    'relative https scheme' => ['https:example.test', 'content_invalid:link_invalid_href'],
    'hostless https' => ['https:///no-host', 'content_invalid:link_protocol_not_allowed:'],
    'backslash in authority with userinfo' => ['https://good.test\\@evil.test', 'content_invalid:link_invalid_href'],
    'backslash in authority path' => ['https://evil.test\\path', 'content_invalid:link_invalid_href'],
    'empty mailto' => ['mailto:', 'content_invalid:link_invalid_href'],
    'whitespace in mailto' => ['mailto:a b@example.test', 'content_invalid:link_invalid_href'],
    'newline control char in https' => ["https://example.test/\nfoo", 'content_invalid:link_invalid_href'],
    'NUL control char in https' => ["https://example.test/\0foo", 'content_invalid:link_invalid_href'],
    'DEL control char in mailto' => ["mailto:a@example.test\x7f", 'content_invalid:link_invalid_href'],
    'leading whitespace before https' => [' https://example.test', 'content_invalid:link_protocol_not_allowed:'],
]);

it('rejects a node whose content is not a list', function (): void {
    try {
        documentValidator()->validate(validatorDocOf([['type' => 'paragraph', 'content' => 'oops']]));

        throw new RuntimeException('Expected a rejection for a non-list content.');
    } catch (MessageRejectedException $e) {
        expect($e->reason()->code())->toBe('content_invalid:node_invalid_content');
    }
});

// ===========================================================================
// TOTAL recursive validation: no node carries unvalidated children
// ===========================================================================

it('rejects an unknown node nested inside a link content array', function (): void {
    // The link is the one inline node that may hold children, so every child is
    // recursed into and validated as an inline node — an unknown nested node is
    // rejected, not persisted verbatim. The unknown `evilNode` is reached first.
    try {
        documentValidator()->validate(validatorDocOf([
            ['type' => 'paragraph', 'content' => [
                [
                    'type' => 'link',
                    'attrs' => ['href' => 'https://example.test'],
                    'content' => [
                        ['type' => 'evilNode'],
                        ['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']],
                    ],
                ],
            ]],
        ]));

        throw new RuntimeException('Expected a rejection for an unknown node nested under a link.');
    } catch (MessageRejectedException $e) {
        expect($e->reason()->code())->toBe('content_invalid:inline_node_not_allowed:evilNode');
    }
});

it('rejects a javascript: link nested inside a link content array', function (): void {
    // With the unknown node removed, the recursion still reaches the nested
    // javascript: link and rejects it on its protocol — the nested child is NOT
    // persisted verbatim.
    try {
        documentValidator()->validate(validatorDocOf([
            ['type' => 'paragraph', 'content' => [
                [
                    'type' => 'link',
                    'attrs' => ['href' => 'https://example.test'],
                    'content' => [
                        ['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']],
                    ],
                ],
            ]],
        ]));

        throw new RuntimeException('Expected a rejection for a nested javascript: link.');
    } catch (MessageRejectedException $e) {
        expect($e->reason()->code())->toBe('content_invalid:link_protocol_not_allowed:javascript');
    }
});

it('accepts a valid link carrying a text child (does not over-reject)', function (): void {
    // A link MAY hold inline children: a plain text child passes, proving the
    // total-validation fix does not over-reject the one legitimate nesting.
    documentValidator()->validate(validatorDocOf([
        ['type' => 'paragraph', 'content' => [
            [
                'type' => 'link',
                'attrs' => ['href' => 'https://example.test'],
                'content' => [
                    ['type' => 'text', 'text' => 'click me'],
                ],
            ],
        ]],
    ]));
})->throwsNoExceptions();

it('rejects a content array on a leaf/atom inline node', function (string $type, array $attrs): void {
    // text/mention/emoji/extension are leaf/atom inline nodes — a `content` array
    // there is a smuggling vector for a forbidden nested node, so its mere
    // presence is rejected with content_not_allowed:<type>, keeping validation
    // total (no node carries unvalidated children).
    $node = array_merge(['type' => $type, 'content' => [['type' => 'evilNode']]], $attrs);

    try {
        documentValidator()->validate(validatorDocOf([
            ['type' => 'paragraph', 'content' => [$node]],
        ]));

        throw new RuntimeException("Expected a rejection for a content array on a [{$type}] node.");
    } catch (MessageRejectedException $e) {
        expect($e->reason()->code())->toBe("content_invalid:content_not_allowed:{$type}");
    }
})->with([
    'text' => ['text', ['text' => 'hi']],
    'mention' => ['mention', ['attrs' => ['actorType' => 'user', 'actorId' => '6384e2b2-184b-cbf5-8ecc-f10ca7a6563c']]],
    'emoji' => ['emoji', ['attrs' => ['emoji' => '😀']]],
    'extension' => ['extension', ['attrs' => [
        'ext' => 'chatom.image',
        'instanceId' => 'i',
        'version' => 1,
        'fallbackText' => '[img]',
    ]]],
]);

// ===========================================================================
// document bounds: node count + serialized byte ceiling (DoS guard)
// ===========================================================================

it('rejects a document exceeding the configured node ceiling', function (): void {
    // Many small inline nodes cross max_nodes while the byte bound is set
    // effectively non-limiting, so the rejection is on node count, not size.
    ChatomConfig::set('chatom.messages.max_nodes', 10);
    ChatomConfig::set('chatom.messages.max_content_bytes', 16777216);

    $inline = [];

    for ($i = 0; $i < 50; $i++) {
        $inline[] = ['type' => 'text', 'text' => 'x'];
    }

    try {
        documentValidator()->validate(validatorDocOf([
            ['type' => 'paragraph', 'content' => $inline],
        ]));

        throw new RuntimeException('Expected a rejection for too many nodes.');
    } catch (MessageRejectedException $e) {
        expect($e->reason()->code())->toBe('content_invalid:too_many_nodes');
    }
});

it('rejects a document whose serialized size exceeds the byte ceiling', function (): void {
    // A small node ceiling that is NOT crossed (so a node-count rejection cannot
    // mask the size one), and a tiny byte bound the single big text node blows
    // past — proving the byte bound is what fires.
    ChatomConfig::set('chatom.messages.max_nodes', 1000);
    ChatomConfig::set('chatom.messages.max_content_bytes', 256);

    try {
        documentValidator()->validate(validatorDocOf([
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => str_repeat('a', 1024)],
            ]],
        ]));

        throw new RuntimeException('Expected a rejection for an oversized document.');
    } catch (MessageRejectedException $e) {
        expect($e->reason()->code())->toBe('content_invalid:content_too_large');
    }
});

it('rejects an oversized document on SIZE before walking node types', function (): void {
    // The byte bound is enforced BEFORE the deep walk: a document that is BOTH
    // oversized AND carries a forbidden block node is rejected on size, proving
    // the cheap guard short-circuits ahead of the traversal (a maliciously huge
    // body never pays the walk cost).
    ChatomConfig::set('chatom.messages.max_nodes', 1000);
    ChatomConfig::set('chatom.messages.max_content_bytes', 256);

    try {
        documentValidator()->validate(validatorDocOf([
            // a forbidden block node — would reject as block_node_not_allowed:heading
            // IF the walk ran; instead the size guard fires first.
            ['type' => 'heading', 'content' => [
                ['type' => 'text', 'text' => str_repeat('a', 1024)],
            ]],
        ]));

        throw new RuntimeException('Expected a size rejection ahead of the node-type walk.');
    } catch (MessageRejectedException $e) {
        expect($e->reason()->code())->toBe('content_invalid:content_too_large');
    }
});

it('accepts a large node count when the node bound is explicitly disabled with unsafe_unbounded', function (): void {
    // The explicit unsafe switch disables the node and byte ceilings.
    ChatomConfig::set('chatom.messages.max_nodes', 100);
    ChatomConfig::set('chatom.messages.unsafe_unbounded', true);
    ChatomConfig::set('chatom.messages.max_content_bytes', 16777216);

    $inline = [];

    for ($i = 0; $i < 200; $i++) {
        $inline[] = ['type' => 'text', 'text' => 'x'];
    }

    documentValidator()->validate(validatorDocOf([
        ['type' => 'paragraph', 'content' => $inline],
    ]));
})->throwsNoExceptions();

it('accepts an oversized document when the byte bound is explicitly disabled with unsafe_unbounded', function (): void {
    // The explicit unsafe switch disables the byte ceiling; a document larger than 65536
    // passes the size guard (node bound also disabled to isolate the byte path).
    ChatomConfig::set('chatom.messages.unsafe_unbounded', true);
    documentValidator()->validate(validatorDocOf([
        ['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => str_repeat('a', 200000)],
        ]],
    ]));
})->throwsNoExceptions();
