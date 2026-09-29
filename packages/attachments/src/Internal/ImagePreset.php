<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal;

use Chatom\Attachments\Data\ImageData;
use Chatom\Documents\Data\ExtensionTypeDefinition;

final class ImagePreset
{
    /** @return array<string,mixed> */
    public static function definition(): array
    {
        return ['version' => 1, 'payload' => ImageData::class, 'interactive' => false, 'storage' => ExtensionTypeDefinition::STORAGE_ATTACHMENT, 'reference_policy' => ExtensionTypeDefinition::POLICY_SNAPSHOT, 'node_kind' => ExtensionTypeDefinition::NODE_BLOCK];
    }
}
