<?php

declare(strict_types=1);

use Chatom\Attachments\Data\ImageData;
use Chatom\Attachments\Internal\ImagePreset;
use Chatom\Documents\Contracts\MessageNodePayload;
use Chatom\Documents\Data\ExtensionTypeDefinition;
use Chatom\Documents\Data\LinkCardData;
use Chatom\Documents\Internal\ExtensionPresets;

/*
|--------------------------------------------------------------------------
| ExtensionPresets::definitions() — typed source of truth for the built-ins
|--------------------------------------------------------------------------
|
| Mirrors ChannelTypePresetsTest. Core ships ONLY the two trivial render-only
| proofs (A8): chatom.image (storage:attachment, ImageData) and chatom.link-card
| (storage:inline, LinkCardData). Pins their storage / nodeKind / payload fields
| so the registry layering (covered in ExtensionRegistryTest) builds on a fixed
| typed baseline.
|
| Stateless, dependency-free. A Unit test.
*/

it('exposes exactly the two built-in nodes as ExtensionTypeDefinition instances', function (): void {
    $definitions = ['chatom.image' => ExtensionTypeDefinition::fromArray(['slug' => 'chatom.image', ...ImagePreset::definition()]), ...ExtensionPresets::definitions()];

    expect(array_keys($definitions))->toBe(['chatom.image', 'chatom.link-card'])
        ->and($definitions['chatom.image'])->toBeInstanceOf(ExtensionTypeDefinition::class)
        ->and($definitions['chatom.link-card'])->toBeInstanceOf(ExtensionTypeDefinition::class);
});

it('shapes chatom.image as a render-only attachment-backed block node', function (): void {
    $image = ExtensionTypeDefinition::fromArray(['slug' => 'chatom.image', ...ImagePreset::definition()]);

    expect($image->slug)->toBe('chatom.image')
        ->and($image->version)->toBe(1)
        ->and($image->payload)->toBe(ImageData::class)
        ->and($image->interactive)->toBeFalse()
        ->and($image->handler)->toBeNull()
        ->and($image->storage)->toBe(ExtensionTypeDefinition::STORAGE_ATTACHMENT)
        ->and($image->referencePolicy)->toBe(ExtensionTypeDefinition::POLICY_SNAPSHOT)
        ->and($image->nodeKind)->toBe(ExtensionTypeDefinition::NODE_BLOCK);
});

it('shapes chatom.link-card as a render-only inline-storage card', function (): void {
    $card = ExtensionPresets::definitions()['chatom.link-card'];

    expect($card->slug)->toBe('chatom.link-card')
        ->and($card->version)->toBe(1)
        ->and($card->payload)->toBe(LinkCardData::class)
        ->and($card->interactive)->toBeFalse()
        ->and($card->handler)->toBeNull()
        ->and($card->storage)->toBe(ExtensionTypeDefinition::STORAGE_INLINE)
        ->and($card->referencePolicy)->toBe(ExtensionTypeDefinition::POLICY_SNAPSHOT)
        ->and($card->nodeKind)->toBe(ExtensionTypeDefinition::NODE_BLOCK);
});

it('ships only render-only built-ins (none interactive, none child_table)', function (string $slug): void {
    $definition = ($slug === 'chatom.image' ? ExtensionTypeDefinition::fromArray(['slug' => 'chatom.image', ...ImagePreset::definition()]) : ExtensionPresets::definitions()[$slug]);

    expect($definition->interactive)->toBeFalse()
        ->and($definition->handler)->toBeNull()
        ->and($definition->storage)->not->toBe(ExtensionTypeDefinition::STORAGE_CHILD_TABLE);
})->with([
    'chatom.image' => 'chatom.image',
    'chatom.link-card' => 'chatom.link-card',
]);

it('declares every built-in payload as an MessageNodePayload implementation', function (string $slug): void {
    $payload = ($slug === 'chatom.image' ? ExtensionTypeDefinition::fromArray(['slug' => 'chatom.image', ...ImagePreset::definition()]) : ExtensionPresets::definitions()[$slug])->payload;

    expect($payload)->not->toBeNull()
        ->and(class_implements($payload))->toHaveKey(MessageNodePayload::class);
})->with([
    'chatom.image' => 'chatom.image',
    'chatom.link-card' => 'chatom.link-card',
]);
