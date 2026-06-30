<?php

declare(strict_types=1);

use Chatom\Content\ChatomDocument;
use Chatom\Content\DocumentValidator;
use Chatom\Exceptions\Messages\MessageRejectedException;
use Chatom\Support\ExtensionRegistry;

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
| presets (ExtensionRegistry::fromConfig([])); no DB. A Unit test.
*/

/**
 * A validator wired with the two-preset registry — the same allowlist the app
 * singleton carries, built without the container.
 */
function registryValidator(): DocumentValidator
{
    return new DocumentValidator(extensions: ExtensionRegistry::fromConfig([]));
}

/**
 * @param  array<int, array<string, mixed>>  $content
 */
function registryDocOf(array $content): ChatomDocument
{
    return ChatomDocument::fromArray([
        'schemaVersion' => ChatomDocument::SCHEMA_VERSION,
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
    (new DocumentValidator(extensions: new ExtensionRegistry))->validate(registryDocOf([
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
    config()->set('chatom.messages.max_depth', 3);
    config()->set('chatom.messages.max_nodes', 0);
    config()->set('chatom.messages.max_content_bytes', 0);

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
    config()->set('chatom.messages.max_depth', 0);
    config()->set('chatom.messages.max_nodes', 0);
    config()->set('chatom.messages.max_content_bytes', 0);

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
