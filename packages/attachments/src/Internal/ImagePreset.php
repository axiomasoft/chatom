<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal;

use Chatom\Attachments\Data\ImageData;

final class ImagePreset
{
    /** @return array<string,mixed> */
    public static function definition(): array
    {
        return ['version' => 1, 'payload' => ImageData::class, 'interactive' => false, 'storage' => 'external', 'reference_policy' => 'snapshot', 'node_kind' => 'block'];
    }
}
