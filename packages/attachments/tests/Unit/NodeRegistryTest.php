<?php

declare(strict_types=1);

use Chatom\Attachments\Data\ImageData;
use Chatom\Attachments\Internal\ImagePreset;
use Chatom\Documents\Data\LinkCardData;
use Chatom\Documents\Enums\NodeKind;
use Chatom\Documents\Enums\NodeStorage;
use Chatom\Documents\Enums\ReferencePolicy;
use Chatom\Documents\Exceptions\UnknownExtensionException;
use Chatom\Documents\Internal\LinkCardCodec;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Documents\NodeDefinition;

/*
|--------------------------------------------------------------------------
| NodeRegistry — the immutable node allowlist built from the plugin graph
|--------------------------------------------------------------------------
|
| Stateless, dependency-free — constructed directly, no DB. A Unit test.
*/

it('round-trips a registered definition through get()', function (): void {
    $definition = NodeDefinition::make('acme.widget');
    $registry = new NodeRegistry(['acme.widget' => $definition]);

    expect($registry->get('acme.widget'))->toBe($definition);
});

it('reports membership via has()', function (): void {
    $registry = new NodeRegistry(['acme.widget' => NodeDefinition::make('acme.widget')]);

    expect($registry->has('acme.widget'))->toBeTrue()
        ->and($registry->has('acme.absent'))->toBeFalse();
});

it('lists every registered definition via all()', function (): void {
    $first = NodeDefinition::make('acme.first');
    $second = NodeDefinition::make('acme.second');

    expect((new NodeRegistry(['acme.first' => $first, 'acme.second' => $second]))->all())->toBe(['acme.first' => $first, 'acme.second' => $second]);
});

it('reports emptiness via isEmpty()', function (): void {
    expect((new NodeRegistry)->isEmpty())->toBeTrue()
        ->and((new NodeRegistry(['acme.widget' => NodeDefinition::make('acme.widget')]))->isEmpty())->toBeFalse();
});

it('throws UnknownExtensionException for an unknown slug', function (): void {
    (new NodeRegistry)->get('unknown.slug');
})->throws(UnknownExtensionException::class, 'Unknown extension [unknown.slug].');

it('builds a replacement snapshot with with() and leaves the original untouched', function (): void {
    $original = NodeDefinition::make('acme.widget');
    $registry = new NodeRegistry(['acme.widget' => $original]);
    $replacement = $registry->with(NodeDefinition::make('acme.widget')->version(9), NodeDefinition::make('acme.other'));

    expect(method_exists(NodeRegistry::class, 'register'))->toBeFalse()
        ->and($registry->get('acme.widget'))->toBe($original)
        ->and($registry->has('acme.other'))->toBeFalse()
        ->and($replacement->get('acme.widget')->version)->toBe(9)
        ->and($replacement->has('acme.other'))->toBeTrue();
});

// ===========================================================================
// The built-in nodes: core's link card and the attachments image
// ===========================================================================

it('yields the core link card and the attachments image in the app registry', function (): void {
    $registry = app(NodeRegistry::class);

    expect($registry->has('chatom.link-card'))->toBeTrue()
        ->and($registry->has('chatom.image'))->toBeTrue();
});

it('shapes chatom.link-card as a render-only inline-payload block node with its own codec', function (): void {
    $card = app(NodeRegistry::class)->get('chatom.link-card');

    expect($card->version)->toBe(1)
        ->and($card->codec)->toBe(LinkCardCodec::class)
        ->and($card->isInteractive())->toBeFalse()
        ->and($card->storage)->toBe(NodeStorage::Inline)
        ->and($card->reference)->toBe(ReferencePolicy::Snapshot)
        ->and($card->kind)->toBe(NodeKind::Block)
        ->and(app(NodeRegistry::class)->decode($card, ['url' => 'https://example.com']))->toBeInstanceOf(LinkCardData::class);
});

it('shapes chatom.image as a render-only attachment-backed block node', function (): void {
    $registry = extensionsFixture(['chatom.image' => ImagePreset::definition()]);
    $image = $registry->get('chatom.image');

    expect($image->version)->toBe(1)
        ->and($registry->hasPayload($image))->toBeTrue()
        ->and($image->isInteractive())->toBeFalse()
        ->and($image->handler)->toBeNull()
        ->and($image->storage)->toBe(NodeStorage::External)
        ->and($image->reference)->toBe(ReferencePolicy::Snapshot)
        ->and($image->kind)->toBe(NodeKind::Block)
        ->and($registry->decode($image, ['attachmentIndex' => 0]))->toBeInstanceOf(ImageData::class);
});

it('ships only render-only built-ins (none interactive, none child state)', function (string $slug): void {
    $definition = extensionsFixture(['chatom.image' => ImagePreset::definition()])->get($slug);

    expect($definition->isInteractive())->toBeFalse()
        ->and($definition->usesChildState())->toBeFalse();
})->with(['chatom.image', 'chatom.link-card']);
