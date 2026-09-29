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
        $defaults = ['attachments' => 'chatom_attachments'];
        $modelDefaults = ['attachment' => DefaultAttachment::class];
        $tables = $config->stringMap('table_names', $defaults);
        $models = $config->stringMap('models', $modelDefaults);
        foreach ($defaults as $key => $value) {
            if (! isset($tables[$key])) {
                $config->fail("table_names.{$key}", 'is required');
            }
        }
        foreach ($tables as $key => $value) {
            if (strlen($value) > 63 || preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $value) !== 1) {
                $config->fail("table_names.{$key}", 'must be a SQL identifier of at most 63 characters');
            }
        }
        foreach ($modelDefaults as $key => $value) {
            if (! isset($models[$key])) {
                $config->fail("models.{$key}", 'is required');
            }
        }
        foreach ($models as $key => $class) {
            if (! is_a($class, Model::class, true)) {
                $config->fail("models.{$key}", 'must name an Eloquent model');
            }
        }

        /** @var array<string, class-string<Model>> $models */
        return new AttachmentStorage($tables, $models);
    }
}
