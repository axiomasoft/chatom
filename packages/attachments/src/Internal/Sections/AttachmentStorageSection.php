<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Sections;

use Chatom\Attachments\Internal\Models\DefaultAttachment;
use Chatom\Attachments\Internal\Settings\AttachmentStorage;
use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;
use Illuminate\Database\Eloquent\Model;

final class AttachmentStorageSection implements ConfigSection
{
    /** Built-in models; the package registers them into chatom.models before compilation. */
    public const array MODEL_DEFAULTS = ['attachment' => DefaultAttachment::class];

    public function key(): string
    {
        return 'chatom-attachments';
    }

    public function settingsClass(): string
    {
        return AttachmentStorage::class;
    }

    public function compile(ConfigReader $config): AttachmentStorage
    {
        $tables = [];
        // Partial overrides: unlisted entities keep the built-in models.
        $models = [...self::MODEL_DEFAULTS, ...$config->stringMap('models', self::MODEL_DEFAULTS, doc: 'Attachment model overrides; unlisted entities keep the built-in model.')];
        foreach ($models as $key => $class) {
            if (! is_a($class, Model::class, true)) {
                $config->fail("models.{$key}", 'must name an Eloquent model');
            }
        }

        /** @var array<string, class-string<Model>> $models */
        return new AttachmentStorage($tables, $models);
    }
}
