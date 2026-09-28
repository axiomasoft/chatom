<?php

declare(strict_types=1);

namespace Chatom\Attachments;

use Chatom\Spaces\Panel;

final class AttachmentsConfig
{
    public static function disk(): ?string
    {
        $disk = config('chatom-attachments.disk');

        return is_string($disk) && $disk !== '' ? $disk : null;
    }

    public static function setting(Panel $panel, string $key, mixed $default = null): mixed
    {
        return $panel->settingValue('attachments.'.$key, config('chatom-attachments.'.$key, $default));
    }
}
