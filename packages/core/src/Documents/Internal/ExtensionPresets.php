<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal;

use Chatom\Documents\Data\ExtensionTypeDefinition;
use Chatom\Documents\Data\LinkCardData;

/** Core render-only extension defaults; config overrides each keyed definition. */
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
            'chatom.link-card' => self::linkCard(),
        ];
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
            nodeKind: ExtensionTypeDefinition::NODE_BLOCK,
        );
    }
}
