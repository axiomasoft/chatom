<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Sections;

use Chatom\Attachments\Enums\AttachmentType;
use Chatom\Attachments\Internal\Settings\AttachmentSettings;
use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;

final class AttachmentsSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom-attachments';
    }

    public function settingsClass(): string
    {
        return AttachmentSettings::class;
    }

    public function compile(ConfigReader $config): AttachmentSettings
    {
        $types = array_column(AttachmentType::cases(), 'value');
        $sizes = $config->intMap('max_size', ['default' => 26_214_400], 1, 10_737_418_240, allowedKeys: ['default', ...$types]);

        if (! isset($sizes['default'])) {
            $config->fail('max_size.default', 'is required');
        }

        return new AttachmentSettings(
            disk: $config->nullableString('disk'),
            allowedTypes: $config->stringList('allowed_types', [], $types),
            maxSize: $sizes,
            unbounded: $config->unsafeBool('unsafe_unbounded'),
        );
    }
}
