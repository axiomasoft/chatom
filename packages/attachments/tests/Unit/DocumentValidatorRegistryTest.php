<?php

declare(strict_types=1);

use Chatom\Attachments\Internal\ImagePreset;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\ExtensionRegistry;
use Chatom\Documents\Internal\Services\DocumentValidator;
use Chatom\Messages\Exceptions\MessageRejectedException;

/*
|--------------------------------------------------------------------------
| DocumentValidator — registry-aware extension gate + depth bound (A2)
|--------------------------------------------------------------------------
|
| Slice 1's DocumentValidatorTest pins the shape-only seam (an arbitrary slug
| passes when NO registry is injected). Here we pin slice 3's tightening: a
| validator constructed WITH a registry rejects an unregistered slug and runs
| each registered payload's rules(), while the unbound path stays shape-only by
| design. Also pins the new nesting-depth bound folded into the single walk.
|
| Stateless, dependency-free — the registry is built directly from the typed
| presets (ExtensionRegistry::fromConfig(['chatom.image' => \Chatom\Attachments\Internal\ImagePreset::definition()])); no DB. A Unit test.
*/

/**
 * A validator wired with the two-preset registry — the same allowlist the app
 * singleton carries, built without the container.
 */
function registryValidator(): DocumentValidator
{
    return new DocumentValidator(nodes: ExtensionRegistry::fromConfig(['chatom.image' => ImagePreset::definition()]));
}

/**
 * @param  array<int, array<string, mixed>>  $content
 */
function registryDocOf(array $content): MessageDocument
{
    return MessageDocument::fromArray([
        'schemaVersion' => MessageDocument::SCHEMA_VERSION,
        'type' => 'doc',
        'content' => $content,
    ]);
}

// ===========================================================================
// registry-aware — an UNREGISTERED slug is rejected
// ===========================================================================

it('rejects an extension node whose slug is not registered', function (): void {
    try {
        registryValidator()->validate(registryDocOf([
            [
                'type' => 'extension',
                'attrs' => [
                    'ext' => 'totally.unregistered-slug',
                    'instanceId' => 'inst-1',
                    'version' => 1,
                    'fallbackText' => '[custom]',
                ],
            ],
        ]));

        throw new RuntimeException('Expected a rejection for an unregistered extension slug.');
    } catch (MessageRejectedException $e) {
        expect($e->reason())->toBe('content_invalid:extension_not_registered:totally.unregistered-slug');
    }
});

// ===========================================================================
// registry-aware — a registered slug with an INVALID payload is rejected
// ===========================================================================

it('rejects a registered chatom.link-card whose data is missing the required url', function (): void {
    try {
        registryValidator()->validate(registryDocOf([
            [
                'type' => 'extension',
                'attrs' => [
                    'ext' => 'chatom.link-card',
                    'instanceId' => 'lc-1',
                    'version' => 1,
                    'fallbackText' => '[card]',
                    'data' => ['title' => 'no url here'],
                ],
            ],
        ]));

        throw new RuntimeException('Expected a payload rejection for a url-less link card.');
    } catch (MessageRejectedException $e) {
        expect($e->reason())->toBe('content_invalid:extension_payload_invalid:chatom.link-card:url');
    }
});

it('rejects a registered chatom.link-card whose imageUrl is a javascript: uri', function (): void {
    try {
        registryValidator()->validate(registryDocOf([
            [
                'type' => 'extension',
                'attrs' => [
                    'ext' => 'chatom.link-card',
                    'instanceId' => 'lc-1',
                    'version' => 1,
                    'fallbackText' => '[card]',
                    'data' => [
                        'url' => 'https://chatom.dev',
                        'imageUrl' => 'javascript:alert(1)',
                    ],
                ],
            ],
        ]));

        throw new RuntimeException('Expected a payload rejection for a javascript: imageUrl.');
    } catch (MessageRejectedException $e) {
        expect($e->reason())->toBe('content_invalid:extension_payload_invalid:chatom.link-card:imageUrl');
    }
});

// ===========================================================================
// registry-aware — a registered slug with a VALID payload is accepted
// ===========================================================================

it('accepts a registered chatom.link-card with a well-formed payload', function (): void {
    registryValidator()->validate(registryDocOf([
        [
            'type' => 'extension',
            'attrs' => [
                'ext' => 'chatom.link-card',
                'instanceId' => 'lc-1',
                'version' => 1,
                'fallbackText' => '[card] chatom.dev',
                'data' => [
                    'url' => 'https://chatom.dev',
                    'title' => 'Chatom',
                    'imageUrl' => 'https://chatom.dev/cover.png',
                ],
            ],
        ],
    ]));
})->throwsNoExceptions();

it('accepts a registered chatom.image with a well-formed payload', function (): void {
    registryValidator()->validate(registryDocOf([
        [
            'type' => 'extension',
            'attrs' => [
                'ext' => 'chatom.image',
                'instanceId' => 'img-1',
                'version' => 1,
                'fallbackText' => '[image]',
                'data' => ['attachmentIndex' => 0, 'alt' => 'a kitten'],
            ],
        ],
    ]));
})->throwsNoExceptions();

// ===========================================================================
// graceful degrade — a validator WITHOUT a registry stays shape-only (slice 1)
// ===========================================================================

it('degrades to shape-only when constructed without a registry (unbound path)', function (): void {
    // Intentional: a minimal/unit-context validator (no registry) keeps the
    // slice-1 behaviour — an unregistered-but-well-shaped slug is allowed-but-
    // opaque, NOT rejected. Pinned here so the unbound path stays deliberate.
    (new DocumentValidator)->validate(registryDocOf([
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

it('degrades to shape-only when handed an EMPTY registry', function (): void {
    // An empty registry is also treated as "no registry context" (isEmpty) — the
    // slug allowlist is skipped, shape-only check stands.
    (new DocumentValidator(nodes: new ExtensionRegistry))->validate(registryDocOf([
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

it('does not run payload rules() on the unbound path even for a known slug', function (): void {
    // Without a registry there is no definition to read a payload contract from,
    // so a url-less chatom.link-card that the bound path WOULD reject passes the
    // shape-only unbound path — proving the registry is what gates the payload.
    (new DocumentValidator)->validate(registryDocOf([
        [
            'type' => 'extension',
            'attrs' => [
                'ext' => 'chatom.link-card',
                'instanceId' => 'lc-1',
                'version' => 1,
                'fallbackText' => '[card]',
                'data' => ['title' => 'no url here'],
            ],
        ],
    ]));
})->throwsNoExceptions();

// ===========================================================================
// depth bound — a doc nested past max_depth is rejected; 0 disables the check
// ===========================================================================

it('rejects a document nested beyond messages.max_depth', function (): void {
    // A tiny depth ceiling crossed by nesting links; the byte/node bounds are
    // left non-limiting so the rejection is unambiguously on depth.
    ChatomConfig::set('chatom.messages.max_depth', 3);
    ChatomConfig::set('chatom.messages.max_nodes', 0);
    ChatomConfig::set('chatom.messages.max_content_bytes', 0);

    // depth: paragraph(1) -> link(2) -> link(3) -> text(4) crosses the ceiling of 3.
    try {
        registryValidator()->validate(registryDocOf([
            ['type' => 'paragraph', 'content' => [
                ['type' => 'link', 'attrs' => ['href' => 'https://example.test'], 'content' => [
                    ['type' => 'link', 'attrs' => ['href' => 'https://example.test'], 'content' => [
                        ['type' => 'text', 'text' => 'too deep'],
                    ]],
                ]],
            ]],
        ]));

        throw new RuntimeException('Expected a rejection for an over-depth document.');
    } catch (MessageRejectedException $e) {
        expect($e->reason())->toBe('content_invalid:max_depth_exceeded');
    }
});

it('accepts a deeply nested document when max_depth is disabled with 0', function (): void {
    ChatomConfig::set('chatom.messages.max_depth', 0);
    ChatomConfig::set('chatom.messages.max_nodes', 0);
    ChatomConfig::set('chatom.messages.max_content_bytes', 0);

    registryValidator()->validate(registryDocOf([
        ['type' => 'paragraph', 'content' => [
            ['type' => 'link', 'attrs' => ['href' => 'https://example.test'], 'content' => [
                ['type' => 'link', 'attrs' => ['href' => 'https://example.test'], 'content' => [
                    ['type' => 'link', 'attrs' => ['href' => 'https://example.test'], 'content' => [
                        ['type' => 'text', 'text' => 'arbitrarily deep'],
                    ]],
                ]],
            ]],
        ]],
    ]));
})->throwsNoExceptions();

it('accepts a shallow document within the default depth ceiling', function (): void {
    // The shipped default max_depth (64) comfortably admits a normal nesting.
    registryValidator()->validate(registryDocOf([
        ['type' => 'paragraph', 'content' => [
            ['type' => 'link', 'attrs' => ['href' => 'https://example.test'], 'content' => [
                ['type' => 'text', 'text' => 'fine'],
            ]],
        ]],
    ]));
})->throwsNoExceptions();

// ===========================================================================
// FIX 1 — duplicate instanceId within one document is rejected (any depth)
// ===========================================================================

it('rejects a document carrying two extension nodes that share one instanceId at root', function (): void {
    // Two block-level extension nodes share instanceId `dup-1`. A collision would
    // collapse on write (updateOrCreate is last-write-win on
    // (space, message_id, instance_id)) and desync the resolved read surface, so
    // it is turned away at the write boundary on the SECOND node.
    try {
        registryValidator()->validate(registryDocOf([
            [
                'type' => 'extension',
                'attrs' => [
                    'ext' => 'chatom.link-card',
                    'instanceId' => 'dup-1',
                    'version' => 1,
                    'fallbackText' => '[card a]',
                    'data' => ['url' => 'https://chatom.dev'],
                ],
            ],
            [
                'type' => 'extension',
                'attrs' => [
                    'ext' => 'chatom.link-card',
                    'instanceId' => 'dup-1',
                    'version' => 1,
                    'fallbackText' => '[card b]',
                    'data' => ['url' => 'https://chatom.dev/b'],
                ],
            ],
        ]));

        throw new RuntimeException('Expected a rejection for a duplicate instanceId at root level.');
    } catch (MessageRejectedException $e) {
        expect($e->reason())->toBe('content_invalid:extension_duplicate_instance_id');
    }
});

it('rejects a duplicate instanceId when the second node is nested inside a link (any-depth walk)', function (): void {
    // The set of seen instanceIds is built from the SHARED validateExtensionNode
    // both the block and inline paths reach, so a collision is caught even when the
    // duplicate is buried under a paragraph -> link inline subtree — proving the
    // any-depth coverage of FIX 1.
    try {
        registryValidator()->validate(registryDocOf([
            [
                'type' => 'extension',
                'attrs' => [
                    'ext' => 'chatom.link-card',
                    'instanceId' => 'dup-1',
                    'version' => 1,
                    'fallbackText' => '[card]',
                    'data' => ['url' => 'https://chatom.dev'],
                ],
            ],
            [
                'type' => 'paragraph',
                'content' => [
                    ['type' => 'text', 'text' => 'see '],
                    [
                        'type' => 'link',
                        'attrs' => ['href' => 'https://example.test'],
                        'content' => [
                            [
                                'type' => 'extension',
                                'attrs' => [
                                    'ext' => 'chatom.link-card',
                                    'instanceId' => 'dup-1',
                                    'version' => 1,
                                    'fallbackText' => '[nested card]',
                                    'data' => ['url' => 'https://chatom.dev/nested'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]));

        throw new RuntimeException('Expected a rejection for a duplicate instanceId nested under a link.');
    } catch (MessageRejectedException $e) {
        expect($e->reason())->toBe('content_invalid:extension_duplicate_instance_id');
    }
});

it('accepts two extension nodes that carry DISTINCT instanceIds (positive control)', function (): void {
    // The seen-set only rejects a COLLISION; two well-shaped nodes with distinct
    // instanceIds validate, so the duplicate guard does not over-reject.
    registryValidator()->validate(registryDocOf([
        [
            'type' => 'extension',
            'attrs' => [
                'ext' => 'chatom.link-card',
                'instanceId' => 'inst-a',
                'version' => 1,
                'fallbackText' => '[card a]',
                'data' => ['url' => 'https://chatom.dev/a'],
            ],
        ],
        [
            'type' => 'extension',
            'attrs' => [
                'ext' => 'chatom.link-card',
                'instanceId' => 'inst-b',
                'version' => 1,
                'fallbackText' => '[card b]',
                'data' => ['url' => 'https://chatom.dev/b'],
            ],
        ],
    ]));
})->throwsNoExceptions();

// ===========================================================================
// FIX 2 — instanceId format / length bound
// ===========================================================================

it('rejects an extension node whose instanceId exceeds 128 chars', function (): void {
    // Over-long ids are turned away at the write boundary (kept under the
    // instance_id VARCHAR ceiling) rather than silently truncated — distinct from
    // the missing-id reason.
    try {
        registryValidator()->validate(registryDocOf([
            [
                'type' => 'extension',
                'attrs' => [
                    'ext' => 'chatom.link-card',
                    'instanceId' => str_repeat('a', 129),
                    'version' => 1,
                    'fallbackText' => '[card]',
                    'data' => ['url' => 'https://chatom.dev'],
                ],
            ],
        ]));

        throw new RuntimeException('Expected a rejection for an over-long instanceId.');
    } catch (MessageRejectedException $e) {
        expect($e->reason())->toBe('content_invalid:extension_invalid_instance_id');
    }
});

it('rejects an extension node whose instanceId carries an out-of-charset character', function (string $instanceId): void {
    // The id must be a slug-like token of [A-Za-z0-9._-]; a space, slash, colon or
    // emoji is rejected so the id is safe as a composite-key segment / resolver
    // lookup — the distinct invalid-id reason, not missing-id.
    try {
        registryValidator()->validate(registryDocOf([
            [
                'type' => 'extension',
                'attrs' => [
                    'ext' => 'chatom.link-card',
                    'instanceId' => $instanceId,
                    'version' => 1,
                    'fallbackText' => '[card]',
                    'data' => ['url' => 'https://chatom.dev'],
                ],
            ],
        ]));

        throw new RuntimeException("Expected a rejection for an out-of-charset instanceId [{$instanceId}].");
    } catch (MessageRejectedException $e) {
        expect($e->reason())->toBe('content_invalid:extension_invalid_instance_id');
    }
})->with([
    'space' => ['inst 1'],
    'slash' => ['inst/1'],
    'colon' => ['inst:1'],
    'emoji' => ['inst-😀'],
]);

it('accepts a slug-like instanceId of the allowed charset (positive control)', function (string $instanceId): void {
    // Alphanumerics plus dot, underscore and hyphen — the exact charset a real
    // consumer id uses — pass the bound, proving it does not over-reject.
    registryValidator()->validate(registryDocOf([
        [
            'type' => 'extension',
            'attrs' => [
                'ext' => 'chatom.link-card',
                'instanceId' => $instanceId,
                'version' => 1,
                'fallbackText' => '[card]',
                'data' => ['url' => 'https://chatom.dev'],
            ],
        ],
    ]));
})->with([
    'lc-1' => ['lc-1'],
    'crm.42_x' => ['crm.42_x'],
])->throwsNoExceptions();

it('still yields the distinct missing-instance-id reason for an empty or absent instanceId', function (array $attrs): void {
    // An empty/missing id must surface extension_missing_instance_id (the shape
    // check that runs FIRST), NOT the new extension_invalid_instance_id reason —
    // the two reasons stay distinct.
    try {
        registryValidator()->validate(registryDocOf([
            ['type' => 'extension', 'attrs' => [...$attrs, 'ext' => 'chatom.link-card', 'version' => 1, 'fallbackText' => '[card]', 'data' => ['url' => 'https://chatom.dev']]],
        ]));

        throw new RuntimeException('Expected the missing-instance-id rejection.');
    } catch (MessageRejectedException $e) {
        expect($e->reason())->toBe('content_invalid:extension_missing_instance_id');
    }
})->with([
    'empty string' => [['instanceId' => '']],
    'absent' => [[]],
]);
