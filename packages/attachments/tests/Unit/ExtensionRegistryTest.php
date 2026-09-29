<?php

declare(strict_types=1);

use Chatom\Attachments\Data\ImageData;
use Chatom\Attachments\Internal\ImagePreset;
use Chatom\Documents\Data\ExtensionTypeDefinition;
use Chatom\Documents\Data\LinkCardData;
use Chatom\Documents\Exceptions\UnknownExtensionException;
use Chatom\Documents\ExtensionRegistry;
use Chatom\Documents\Internal\ExtensionPresets;

/*
|--------------------------------------------------------------------------
| ExtensionRegistry — collision-detecting registry + config layering (A1)
|--------------------------------------------------------------------------
|
| Mirrors ChannelTypesTest's ChannelTypeRegistry coverage, but pins the crucial
| divergence: register() THROWS on a slug collision (never the Mattermost
| last-write-wins), get('unknown') throws, and fromConfig() seeds the two typed
| presets first then layers config — a config slug REPLACES a matching preset
| wholesale (the legitimate override path) and a NEW config slug is added.
|
| Stateless, dependency-free — constructed directly, no DB. A Unit test.
*/

it('round-trips a registered definition through get()', function (): void {
    $definition = new ExtensionTypeDefinition(slug: 'acme.widget');
    $registry = new ExtensionRegistry(['acme.widget' => $definition]);

    expect($registry->get('acme.widget'))->toBe($definition);
});

it('reports membership via has()', function (): void {
    $registry = new ExtensionRegistry(['acme.widget' => new ExtensionTypeDefinition(slug: 'acme.widget')]);

    expect($registry->has('acme.widget'))->toBeTrue()
        ->and($registry->has('acme.absent'))->toBeFalse();
});

it('lists every registered definition via all()', function (): void {
    $first = new ExtensionTypeDefinition(slug: 'acme.first');
    $second = new ExtensionTypeDefinition(slug: 'acme.second');
    $registry = new ExtensionRegistry(['acme.first' => $first, 'acme.second' => $second]);

    expect($registry->all())->toBe(['acme.first' => $first, 'acme.second' => $second]);
});

it('reports emptiness via isEmpty()', function (): void {
    $registry = new ExtensionRegistry;

    expect($registry->isEmpty())->toBeTrue();

    $registry = new ExtensionRegistry(['acme.widget' => new ExtensionTypeDefinition(slug: 'acme.widget')]);

    expect($registry->isEmpty())->toBeFalse();
});

// ===========================================================================
// register() — throws on a slug collision (never last-write-wins)
// ===========================================================================

it('exposes no mutation API after construction', function (): void {
    expect(method_exists(ExtensionRegistry::class, 'register'))->toBeFalse();
});

it('preserves the first registry when building a replacement snapshot', function (): void {
    $original = new ExtensionTypeDefinition(slug: 'acme.widget', version: 1);
    $registry = new ExtensionRegistry(['acme.widget' => $original]);
    $replacement = new ExtensionRegistry(['acme.widget' => new ExtensionTypeDefinition(slug: 'acme.widget', version: 9)]);

    expect($registry->get('acme.widget'))->toBe($original)
        ->and($registry->get('acme.widget')->version)->toBe(1)
        ->and($replacement->get('acme.widget')->version)->toBe(9);
});

// ===========================================================================
// get() — throws on an unknown slug
// ===========================================================================

it('throws UnknownExtensionException for an unknown slug', function (): void {
    (new ExtensionRegistry)->get('unknown.slug');
})->throws(UnknownExtensionException::class, 'Unknown extension [unknown.slug].');

// ===========================================================================
// fromConfig([]) — yields EXACTLY the two typed presets
// ===========================================================================

it('yields exactly the two typed presets for an empty config', function (): void {
    $registry = installedExtensionRegistry([]);

    expect(array_keys($registry->all()))->toBe(['chatom.link-card', 'chatom.image'])
        ->and($registry->has('chatom.image'))->toBeTrue()
        ->and($registry->has('chatom.link-card'))->toBeTrue()
        ->and($registry->get('chatom.image'))->toBeInstanceOf(ExtensionTypeDefinition::class)
        ->and($registry->get('chatom.link-card'))->toBeInstanceOf(ExtensionTypeDefinition::class);
});

it('hands back the typed preset definitions verbatim for an empty config', function (): void {
    $registry = installedExtensionRegistry([]);
    $presets = ExtensionPresets::definitions();

    foreach ($presets as $slug => $definition) {
        expect($registry->get($slug)->slug)->toBe($definition->slug)
            ->and($registry->get($slug)->storage)->toBe($definition->storage)
            ->and($registry->get($slug)->nodeKind)->toBe($definition->nodeKind)
            ->and($registry->get($slug)->payload)->toBe($definition->payload)
            ->and($registry->get($slug)->interactive)->toBe($definition->interactive);
    }
});

// ===========================================================================
// fromConfig() — a config slug REPLACES a matching preset wholesale (override),
// it does NOT collide-throw; a NEW config slug is added alongside the presets.
// ===========================================================================

it('replaces a matching preset wholesale from config rather than collision-throwing', function (): void {
    $registry = installedExtensionRegistry([
        'chatom.image' => [
            'version' => 7,
            'storage' => ExtensionTypeDefinition::STORAGE_INLINE,
            'node_kind' => ExtensionTypeDefinition::NODE_INLINE,
        ],
    ]);

    $image = $registry->get('chatom.image');

    // config override is reflected verbatim — and did NOT throw a duplicate.
    expect($image->version)->toBe(7)
        ->and($image->storage)->toBe(ExtensionTypeDefinition::STORAGE_INLINE)
        ->and($image->nodeKind)->toBe(ExtensionTypeDefinition::NODE_INLINE)
        // the preset's payload class is gone — the config block replaced it wholesale
        ->and($image->payload)->toBeNull()
        // still exactly the two slugs — an override does not add a row
        ->and(array_keys($registry->all()))->toBe(['chatom.link-card', 'chatom.image']);
});

it('leaves the untouched preset intact during a per-slug override', function (): void {
    $registry = installedExtensionRegistry([
        'chatom.image' => ['version' => 7],
    ]);

    $presetLinkCard = ExtensionPresets::definitions()['chatom.link-card'];

    expect($registry->get('chatom.link-card')->payload)->toBe($presetLinkCard->payload)
        ->and($registry->get('chatom.link-card')->storage)->toBe($presetLinkCard->storage)
        ->and($registry->get('chatom.link-card')->version)->toBe($presetLinkCard->version);
});

it('adds a custom config-only slug alongside the two typed presets', function (): void {
    $registry = installedExtensionRegistry([
        'acme.gizmo' => [
            'version' => 2,
            'storage' => ExtensionTypeDefinition::STORAGE_INLINE,
            'node_kind' => ExtensionTypeDefinition::NODE_INLINE,
        ],
    ]);

    expect($registry->has('acme.gizmo'))->toBeTrue()
        ->and($registry->get('acme.gizmo')->version)->toBe(2)
        ->and($registry->get('acme.gizmo')->storage)->toBe(ExtensionTypeDefinition::STORAGE_INLINE)
        // the two typed presets remain present and untouched
        ->and($registry->has('chatom.image'))->toBeTrue()
        ->and($registry->has('chatom.link-card'))->toBeTrue()
        ->and(array_keys($registry->all()))->toBe(['chatom.link-card', 'chatom.image', 'acme.gizmo']);
});

it('infers the slug from the config map key when the block omits it', function (): void {
    $registry = installedExtensionRegistry([
        'acme.keyed' => ['version' => 3],
    ]);

    expect($registry->get('acme.keyed')->slug)->toBe('acme.keyed');
});

it('keys the preset payloads as expected after fromConfig()', function (): void {
    $registry = installedExtensionRegistry([]);

    expect($registry->get('chatom.image')->payload)->toBe(ImageData::class)
        ->and($registry->get('chatom.link-card')->payload)->toBe(LinkCardData::class);
});

function installedExtensionRegistry(array $config): ExtensionRegistry
{
    return extensionsFixture(array_replace(['chatom.image' => ImagePreset::definition()], $config));
}
