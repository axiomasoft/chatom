<?php

declare(strict_types=1);

namespace Chatom\Support;

use Chatom\Data\Extensions\ImageData;
use Chatom\Data\Extensions\LinkCardData;

/**
 * Typed source of truth for the in-core extension built-ins (Part A8), mirroring
 * ChannelTypePresets. Core ships ONLY trivial render-only proofs that exercise
 * the registry end-to-end without needing child tables, handlers or the poll
 * package: `chatom.image` (reuses the message's attachments[]) and
 * `chatom.link-card` (a self-contained inline preview card).
 *
 * As with channel-type presets the config remains the OVERRIDE/EXTEND surface:
 * the `extensions` config block redefines a built-in or adds a custom kind, while
 * these two defaults live in typed PHP. Stateful/interactive kinds (chatom.poll,
 * chatom.map) are deliberately ABSENT — they arrive in later slices / companion
 * packages, registered through config exactly like any consumer extension.
 */
final class ExtensionPresets
{
    /**
     * The built-in extension definitions keyed by slug. The registry registers
     * these FIRST, then lays the config map on top.
     *
     * @return array<string, ExtensionTypeDefinition>
     */
    public static function definitions(): array
    {
        return [
            'chatom.image' => self::image(),
            'chatom.link-card' => self::linkCard(),
        ];
    }

    /**
     * Render-only image node: points at an attachment already on the message
     * (storage:attachment), so it persists nothing of its own. Snapshot policy —
     * the attachment reference is frozen into the document.
     */
    private static function image(): ExtensionTypeDefinition
    {
        return new ExtensionTypeDefinition(
            slug: 'chatom.image',
            version: 1,
            payload: ImageData::class,
            interactive: false,
            storage: ExtensionTypeDefinition::STORAGE_ATTACHMENT,
            referencePolicy: ExtensionTypeDefinition::POLICY_SNAPSHOT,
            handler: null,
            nodeKind: ExtensionTypeDefinition::NODE_BLOCK,
        );
    }

    /**
     * Render-only link card: the whole preview lives inline in the node attrs
     * (storage:inline), a frozen snapshot of the URL preview.
     */
    private static function linkCard(): ExtensionTypeDefinition
    {
        return new ExtensionTypeDefinition(
            slug: 'chatom.link-card',
            version: 1,
            payload: LinkCardData::class,
            interactive: false,
            storage: ExtensionTypeDefinition::STORAGE_INLINE,
            referencePolicy: ExtensionTypeDefinition::POLICY_SNAPSHOT,
            handler: null,
            nodeKind: ExtensionTypeDefinition::NODE_BLOCK,
        );
    }
}
